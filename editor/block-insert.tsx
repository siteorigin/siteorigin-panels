import { blockName, config } from './config.ts';
import { PaletteCommand } from './block-commands.tsx';
import { composing } from './locale.ts';
import { layoutEditingMode } from './supports.ts';
import { Button, Icon } from './ui.tsx';

type Select = (name: string) => any;

/** Clicking the core prompt creates an empty Paragraph on several WordPress
 * versions. Replace only that unmodified placeholder. An empty paragraph can
 * carry a link target, spacing, a binding or another plugin's attributes. */
function placeholder(blocks: any, id: string) {
	if (blocks.getBlockName(id) !== 'core/paragraph') return false;
	const block = blocks.getBlock(id);
	return (
		block.isValid !== false &&
		!block.innerBlocks.length &&
		!block.originalContent &&
		blocks.canRemoveBlock?.(id) !== false &&
		layoutEditingMode(blocks, id) === 'default' &&
		Object.entries(block.attributes).every(
			([key, value]) =>
				value === undefined ||
				(key === 'content' && String(value) === '') ||
				(key === 'dropCap' && value === false),
		)
	);
}

/** Use the insertion point reported by the active block list. Passing no
 * location to insertBlocks silently appends at the end of the whole post,
 * even if the selected block is in a locked Group. */
function destination(select: Select) {
	const blocks = select('core/block-editor');
	const editor = select('core/editor');
	const post = Number(editor?.getCurrentPostId?.());
	if (
		!blocks ||
		!Number.isSafeInteger(post) ||
		post < 1 ||
		(config.postId && post !== config.postId) ||
		blocks.isSelectionEnabled?.() === false ||
		blocks.getSettings?.().isPreviewMode ||
		(editor.getEditorMode?.() ?? select('core/edit-post')?.getEditorMode?.()) === 'text'
	)
		return;
	// The inline + between blocks can briefly keep the pointer's insertion
	// cue after focus moves. Keyboard and menu actions must follow the
	// selection, including the selected Group's lock, even during that gap.
	const end = blocks.getBlockSelectionEnd();
	const point = end
		? { rootClientId: blocks.getBlockRootClientId(end), index: blocks.getBlockIndex(end) + 1 }
		: blocks.getBlockInsertionPoint();
	// Do not append elsewhere while core reconciles a deleted selection.
	if (end && !point.index && blocks.getBlockCount()) return;
	const root = point.rootClientId || undefined;
	if (
		blocks.getTemplateLock?.(root) ||
		!blocks.canInsertBlockType(blockName, root) ||
		(root && layoutEditingMode(blocks, root) !== 'default')
	)
		return;
	const children = blocks.getBlockOrder(root);
	const replace =
		!root && children.length === 1 && placeholder(blocks, children[0])
			? children[0]
			: undefined;
	return { root, index: point.index, replace, empty: !root && (!children.length || !!replace) };
}

/** Older post editors use an appender, newer ones a temporary Paragraph.
 * Neither belongs to the stored block list. Keep one private portal host in
 * the visible writing canvas, never in a pattern preview or nested editor. */
function EmptyPost({ insert }: { insert: () => void }) {
	const [host, setHost] = wp.element.useState<HTMLElement | null>(null);
	// Core normally takes Tab out of the writing canvas. Stop at the quick
	// action first only when WordPress identifies it as the next focusable
	// item after the empty Paragraph.
	wp.element.useLayoutEffect(() => {
		const root = host?.parentElement;
		if (!root) return;
		function tab(event: KeyboardEvent) {
			if (
				event.key !== 'Tab' ||
				event.defaultPrevented ||
				event.ctrlKey ||
				event.altKey ||
				event.metaKey ||
				composing(event)
			)
				return;
			const button = host?.querySelector<HTMLButtonElement>('button:enabled');
			const paragraph = root?.querySelector<HTMLElement>(
				':scope > [data-type="core/paragraph"][contenteditable="true"]',
			);
			if (
				!button ||
				!paragraph ||
				event.target !== (event.shiftKey ? button : paragraph) ||
				wp.dom?.focus?.tabbable?.findNext?.(paragraph) !== button
			)
				return;
			const next = event.shiftKey ? paragraph : button;
			next.focus();
			if (next.ownerDocument.activeElement === next) event.preventDefault();
		}
		root.addEventListener('keydown', tab);
		return () => root.removeEventListener('keydown', tab);
	}, [host]);
	wp.element.useLayoutEffect(() => {
		let slot: HTMLElement | undefined;
		let frame: HTMLIFrameElement | null = null;
		const observer = new MutationObserver(attach);
		const changes = { childList: true, subtree: true };
		function attach() {
			if (
				slot?.isConnected &&
				(!frame || (frame.isConnected && frame.contentDocument === slot.ownerDocument))
			) {
				// WordPress 6.6 appends the first Paragraph after our slot
				// when the author activates the blank appender. Keep the
				// shortcut below it in both reading order and tab order.
				if (slot.nextElementSibling) {
					const paragraph = slot.parentElement?.querySelector(
						':scope > [data-type="core/paragraph"]',
					);
					if (
						paragraph &&
						slot.compareDocumentPosition(paragraph) & Node.DOCUMENT_POSITION_FOLLOWING
					)
						paragraph.after(slot);
				}
				return;
			}
			observer.disconnect();
			observer.observe(document.body, changes);
			frame?.removeEventListener('load', attach);
			frame = document.querySelector<HTMLIFrameElement>('iframe[name="editor-canvas"]');
			frame?.addEventListener('load', attach);
			const canvas = frame ? frame.contentDocument : document;
			if (frame && canvas) observer.observe(canvas, changes);
			const root = canvas?.querySelector(
				'.editor-styles-wrapper > .is-root-container.block-editor-block-list__layout',
			);
			slot?.remove();
			if (!root) return;
			slot = root.ownerDocument.createElement('div');
			slot.contentEditable = 'false';
			slot.className = 'siteorigin-panels-add-layout-block sop sop-quick-add';
			root.append(slot);
			setHost(slot);
		}
		attach();
		return () => {
			observer.disconnect();
			frame?.removeEventListener('load', attach);
			slot?.remove();
		};
	}, []);
	return (
		host &&
		wp.element.createPortal(
			<Button icon="logo" tone="primary" onClick={insert}>
				{wp.i18n.__('Add SiteOrigin Layout', 'siteorigin-panels')}
			</Button>,
			host,
		)
	);
}

export function QuickAdd() {
	const Entry = wp.editor?.PluginMoreMenuItem || wp.editPost?.PluginMoreMenuItem;
	const registry = wp.data.useRegistry();
	const point = wp.data.useSelect(destination, []);
	function insert(empty: boolean) {
		// A menu can stay open while a template, selection or lock changes.
		const current = destination((name) => registry.select(name));
		if (!current || (empty && !current.empty)) return;
		const controls = registry.dispatch('core/block-editor');
		const block = wp.blocks.createBlock(blockName);
		if (current.replace) controls.replaceBlocks(current.replace, [block]);
		else controls.insertBlocks([block], current.index, current.root);
	}
	if (!point) return null;
	return (
		<>
			{point.empty && <EmptyPost insert={() => insert(true)} />}
			<PaletteCommand
				name="insert-layout"
				label={wp.i18n.__('Add SiteOrigin Layout', 'siteorigin-panels')}
				icon="logo"
				run={() => insert(false)}
			/>
			{Entry && (
				<Entry icon={<Icon name="logo" size={20} />} onClick={() => insert(false)}>
					{wp.i18n.__('Add SiteOrigin Layout', 'siteorigin-panels')}
				</Entry>
			)}
		</>
	);
}
