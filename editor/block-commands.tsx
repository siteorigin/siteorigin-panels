import type { Commands } from './builder.tsx';
import { layoutEditingMode, type EditingMode, type Supports } from './supports.ts';
import { Icon, type Mark } from './ui.tsx';

type Entry = { name: string; label: string; icon: Mark; run: () => void };

/** Keep the icon stable. Core registers the command again if it changes. */
function Registration({ name, label, icon, run }: Entry) {
	const mark = wp.element.useMemo(() => <Icon name={icon} size={20} />, [icon]);
	const pending = wp.element.useRef(0);
	wp.element.useLayoutEffect(() => () => cancelAnimationFrame(pending.current), [name]);
	wp.commands!.useCommand({
		name: 'siteorigin-panels/' + name,
		label,
		icon: mark,
		callback: ({ close }) => {
			// Core restores the previous focus as its modal unmounts. Inserting
			// before then reselects the old block instead of the new Layout.
			close();
			cancelAnimationFrame(pending.current);
			pending.current = requestAnimationFrame(run);
		},
	});
	return null;
}

export function PaletteCommand(props: Entry) {
	return wp.commands?.useCommand ? <Registration {...props} /> : null;
}

type Selection = {
	clientId: string;
	mode: EditingMode;
	supports: Supports;
	filled: boolean;
	editing: boolean;
	toggle: () => void;
	api: React.RefObject<Commands | null>;
};

function active(blocks: any, id: string) {
	return (
		blocks.getSelectedBlockClientId() === id &&
		blocks.isSelectionEnabled?.() !== false &&
		!blocks.getSettings?.().isPreviewMode
	);
}

/** Scope actions to the one selected block. Recheck before issuing a
 * command since list selection and edit locks can change with a menu open. */
export function LayoutCommands({
	clientId,
	mode,
	supports,
	filled,
	editing,
	toggle,
	api,
}: Selection) {
	const registry = wp.data.useRegistry();
	const available = wp.data.useSelect(
		(select: (name: string) => any) => active(select('core/block-editor'), clientId),
		[clientId],
	);
	if (!available) return null;
	function check(action: () => void) {
		return () => {
			const blocks = registry.select('core/block-editor');
			if (
				active(blocks, clientId) &&
				layoutEditingMode(blocks, clientId) === mode &&
				api.current
			)
				action();
		};
	}
	return (
		<>
			{filled && (
				<PaletteCommand
					name={editing ? 'preview' : 'edit'}
					icon={editing ? 'preview' : 'edit'}
					label={
						editing
							? wp.i18n.__('Preview SiteOrigin Layout', 'siteorigin-panels')
							: wp.i18n.__('Edit SiteOrigin Layout', 'siteorigin-panels')
					}
					run={check(toggle)}
				/>
			)}
			{supports.addWidget && (
				<PaletteCommand
					name="add-widget"
					icon="add"
					label={wp.i18n.__('Add widget to SiteOrigin Layout', 'siteorigin-panels')}
					run={check(() => api.current?.addWidget())}
				/>
			)}
			{supports.addRow && (
				<PaletteCommand
					name="add-row"
					icon="row"
					label={wp.i18n.__('Add row to SiteOrigin Layout', 'siteorigin-panels')}
					run={check(() => api.current?.addRow())}
				/>
			)}
			{filled && supports.liveEditor && (
				<PaletteCommand
					name="live-editor"
					icon="expand"
					label={wp.i18n.__('Open SiteOrigin Live Editor', 'siteorigin-panels')}
					run={check(() => api.current?.openLive())}
				/>
			)}
		</>
	);
}
