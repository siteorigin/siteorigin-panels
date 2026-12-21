import {
	className,
	config,
	display,
	failure,
	label,
	layoutClass,
	loopClass,
	post,
	widgetDefinition,
	type WidgetDefinition,
	type LayoutInput,
} from './config.ts';
import { CoreFields, coreWidgets } from './core-fields.tsx';
import { usePostId } from './context.ts';
import { LegacyForm, type FormBridge } from './legacy-form.tsx';
import {
	bool,
	detached,
	emptyPage,
	fields,
	newRow,
	read,
	record,
	rowInsert,
	string,
	widgetInsert,
	write,
	type Data,
	type Widget,
} from './layout.ts';
import { Preview } from './preview.tsx';
import { PostLoop } from './post-loop.tsx';
import { Styles } from './styles.tsx';
import {
	Button,
	Confirm,
	Dialog,
	Icon,
	Message,
	Search,
	Switch,
	Tool,
	type SavePreference,
} from './ui.tsx';

const { useEffect, useMemo, useRef, useState } = wp.element;
const { __, sprintf } = wp.i18n;

const icons: Record<string, string> = {
	text: 'editor-paragraph',
	block: 'block-default',
	custom_html: 'editor-code',
	media_image: 'format-image',
	media_video: 'video-alt3',
	media_audio: 'format-audio',
	media_gallery: 'format-gallery',
	'sow-button': 'button',
	'sow-editor': 'edit',
	'sow-image': 'format-image',
	'sow-hero': 'cover-image',
	'sow-google-map': 'location-alt',
	'sow-contact-form': 'email',
	'sow-slider': 'images-alt2',
	'sow-post-carousel': 'slides',
	'sow-features': 'star-filled',
	'sow-headline': 'heading',
	'sow-icon': 'admin-customizer',
	'siteorigin-panels-builder': 'layout',
	'siteorigin-panels-postloop': 'list-view',
	'siteorigin-panels-post-content': 'media-text',
	search: 'search',
};
export function WidgetIcon({ name }: { name: string }) {
	const definition = widgetDefinition(name);
	const base = definition?.id_base || '';
	const icon =
		icons[base] || (definition?.icon || '').match(/dashicons-([\w-]+)/)?.[1] || 'screenoptions';
	return <span aria-hidden="true" className={'sop-widget-icon dashicons dashicons-' + icon} />;
}
function recentWidgets(): string[] {
	try {
		const data = JSON.parse(localStorage.getItem('siteorigin_recent_widget_types') || '[]');
		return Array.isArray(data)
			? data.filter(
					(key) =>
						typeof key === 'string' &&
						Object.prototype.hasOwnProperty.call(config.widgets, key),
				)
			: [];
	} catch {
		return [];
	}
}
function remember(name: string) {
	try {
		localStorage.setItem(
			'siteorigin_recent_widget_types',
			JSON.stringify([name, ...recentWidgets().filter((id) => id !== name)].slice(0, 8)),
		);
	} catch {
		/* The editor works when browser storage is disabled. */
	}
}

type LibraryProps = { pick: (widgetClass: string) => void; close: () => void };
export function WidgetLibrary({ pick, close }: LibraryProps) {
	const [query, set] = useState('');
	const [group, select] = useState('all');
	const [recent] = useState(recentWidgets);
	const needle = query.toLocaleLowerCase().trim().split(/\s+/);
	const categories = new Map<string, string>([['all', __('All widgets', 'siteorigin-panels')]]);
	if (recent.length) categories.set('recent', __('Recent', 'siteorigin-panels'));
	const widgets = useMemo(
		() =>
			Object.entries(config.widgets)
				.filter(([, item]) => item?.name)
				.sort(([, a], [, b]) => a.name.localeCompare(b.name)),
		[],
	);
	function groups(spec: WidgetDefinition) {
		return Array.isArray(spec.groups) && spec.groups.length
			? spec.groups
			: [spec.isBundle ? 'siteorigin' : 'wordpress'];
	}
	for (const [, spec] of widgets)
		for (const id of groups(spec))
			categories.set(
				id,
				id === 'siteorigin'
					? 'SiteOrigin'
					: id === 'wordpress'
						? 'WordPress'
						: id.replace(/[-_]/g, ' '),
			);
	const list = widgets.filter(([id, entry]) => {
		const match =
			group === 'all' ||
			(group === 'recent' ? recent.includes(id) : groups(entry).includes(group));
		const haystack = [entry.name, entry.description, id, entry.id_base]
			.join(' ')
			.replace(/[_-]/g, ' ')
			.toLocaleLowerCase();
		return match && needle.every((token) => haystack.includes(token));
	});
	if (group === 'recent') list.sort(([a], [b]) => recent.indexOf(a) - recent.indexOf(b));
	return (
		<Dialog title={__('Add widget', 'siteorigin-panels')} size="wide" close={close}>
			<div
				className="sop-library"
				onKeyDown={(event) => {
					if (
						event.key === 'Enter' &&
						(event.target as HTMLElement).tagName === 'INPUT' &&
						list.length
					) {
						event.preventDefault();
						pick(list[0][0]);
					}
				}}
			>
				<div className="sop-library__filter">
					<Search
						placeholder={__('Search widgets', 'siteorigin-panels')}
						value={query}
						set={set}
					/>
					<div className="sop-actions">
						<Switch
							label={__('Widget group', 'siteorigin-panels')}
							value={group}
							onChange={select}
							choices={Array.from(categories, ([id, label]) => ({ id, label }))}
						/>
						<span className="sop-counter" aria-live="polite">
							{list.length}
						</span>
					</div>
				</div>
				{!list.length ? (
					<div className="sop-inset">
						<Message>
							{__(
								'No matching widgets. Try a different search or group.',
								'siteorigin-panels',
							)}
						</Message>
					</div>
				) : (
					<div className="sop-library__grid">
						{list.map(([id, spec]) => (
							<button
								type="button"
								className="sop-choice"
								key={id}
								onClick={() => pick(id)}
								data-so-widget={id}
							>
								<WidgetIcon name={id} />
								<span>
									<strong>{label(id)}</strong>
									{spec.description && <small>{display(spec.description)}</small>}
								</span>
							</button>
						))}
					</div>
				)}
			</div>
		</Dialog>
	);
}

type WidgetInput = {
	widget: Widget;
	create: boolean;
	apply: (item: Widget) => void;
	close: () => void;
	Nested: React.ComponentType<LayoutInput>;
	initialStyles?: boolean;
	contentOnly?: boolean;
	savePreference?: SavePreference;
	back?: () => void;
};
export function WidgetDialog({
	widget,
	create,
	apply,
	close,
	Nested,
	initialStyles = false,
	contentOnly = false,
	savePreference,
	back,
}: WidgetInput) {
	const name = className(widget.info.class);
	const [tab, select] = useState<'content' | 'styles' | 'preview'>(
		initialStyles ? 'styles' : 'content',
	);
	const isLoop = name === loopClass && !!config.postLoop;
	const [draft, setDraft] = useState(() => {
		const copy = detached(widget);
		if (create && isLoop && copy.instance.template === undefined)
			copy.instance.template = config.postLoop?.defaultTemplate || '';
		return copy;
	});
	const [error, failed] = useState('');
	const [waiting, busy] = useState(false);
	const [dirty, touched] = useState(false);
	const [confirmExit, confirm] = useState(false);
	const bridge = useRef<FormBridge | null>(null);
	const request = useRef<AbortController | null>(null);
	const isBundle = !!window.SiteOriginWidgets?.hasWidget(name);
	const postId = usePostId();
	const Bundle = window.SiteOriginWidgets?.Fields;
	const isLayout = name === layoutClass;
	const isCore = coreWidgets.has(name);
	const isCustom = !isBundle && !isLayout && !isCore && !isLoop;
	const definition = widgetDefinition(name);
	const hasFields = !!(definition?.acf || definition?.formExtensions);
	const [ready, status] = useState(!isCustom && !hasFields);
	const [preview, setPreview] = useState<Widget | null>(null);
	const lockedLayout = useMemo(() => {
		const nested = widget.instance.panels_data;
		if (!isLayout || nested === undefined || nested === '') return false;
		try {
			read(nested);
			return false;
		} catch {
			return true;
		}
	}, [isLayout, widget]);
	const readOnly = bool(widget.info.read_only) || lockedLayout;
	const [showLabel, reveal] = useState(!!widget.info.label);
	const wpName = label(name);

	useEffect(() => () => request.current?.abort(), []);

	function instance(value: Data) {
		touched(true);
		setDraft((old) => ({ ...old, instance: value, info: { ...old.info, raw: true } }));
	}
	function metadata(change: Data) {
		touched(true);
		setDraft((old) => ({ ...old, info: { ...old.info, ...change } }));
	}
	function snapshot() {
		if (!bridge.current || (!create && !bridge.current.touched)) return draft;
		return {
			...draft,
			instance: bridge.current.snapshot(draft.instance),
			info: { ...draft.info, raw: true },
		};
	}
	function softClose() {
		if (!dirty) close();
		else confirm(true);
	}
	async function submit() {
		if (waiting || !ready || readOnly || savePreference?.busy) return;
		busy(true);
		failed('');
		const controller = new AbortController();
		request.current = controller;
		try {
			let next = snapshot();
			if (isLayout) {
				const inner = next.instance.panels_data;
				if (inner === undefined || inner === '')
					next = {
						...next,
						instance: { ...next.instance, panels_data: write(emptyPage()) },
					};
				else read(inner);
			}
			if (isCustom && (create || bridge.current?.touched)) {
				const response = await post<{ instance: Data }>(
					'widget',
					{ postId, widgetClass: name, instance: next.instance },
					controller.signal,
				);
				if (
					!response?.instance ||
					(!record(response.instance) && !Array.isArray(response.instance))
				)
					throw Error(__('Could not validate this widget.', 'siteorigin-panels'));
				const normalized = fields(response.instance);
				// Polylang removes its field for “All languages”. Keep the
				// deliberate clear until the page save can compare it with the
				// original widget. A missing picker preserves that old setting.
				if (next.instance.pll_lang === '0' && normalized.pll_lang === undefined)
					normalized.pll_lang = '0';
				next = {
					...next,
					instance: normalized,
					info: { ...next.info, raw: false },
				};
			}
			if (controller.signal.aborted) return;
			const accepted =
				wp.hooks?.applyFilters(
					'siteorigin.panels.beforeApplyWidget',
					next,
					detached(widget),
					create,
				) ?? next;
			if (!accepted?.info?.class || !record(accepted.instance))
				throw Error(
					__('The widget could not be saved. Check its settings.', 'siteorigin-panels'),
				);
			if (create) remember(name);
			apply(
				contentOnly
					? {
							...widget,
							instance: accepted.instance,
							info: { ...widget.info, raw: accepted.info.raw },
						}
					: accepted,
			);
		} catch (reason) {
			if (!controller.signal.aborted) failed(failure(reason));
		} finally {
			if (!controller.signal.aborted) busy(false);
		}
	}
	const view = useMemo(
		() =>
			preview
				? widgetInsert(
						rowInsert(emptyPage(), 0, newRow()),
						{ row: 0, column: 0, position: 0 },
						preview,
					)
				: null,
		[preview],
	);

	function form() {
		if (isLoop && config.postLoop)
			return (
				<PostLoop value={draft.instance} onChange={instance} settings={config.postLoop} />
			);
		if (isLayout)
			return (
				<Nested
					value={
						draft.instance.panels_data === undefined
							? write(emptyPage())
							: draft.instance.panels_data
					}
					onChange={(value) => instance({ ...draft.instance, panels_data: value })}
				/>
			);
		if (isBundle && Bundle)
			return <Bundle widgetClass={name} value={draft.instance} onChange={instance} />;
		if (isCore)
			return <CoreFields widgetClass={name} value={draft.instance} onChange={instance} />;
		return (
			<LegacyForm
				widgetClass={name}
				value={widget.instance}
				bridge={bridge}
				status={status}
				dirty={() => touched(true)}
			/>
		);
	}
	return (
		<Dialog
			savePreference={readOnly ? undefined : savePreference}
			size={isLayout ? 'wide' : 'large'}
			title={
				create
					? sprintf(__('Add %s', 'siteorigin-panels'), wpName)
					: sprintf(__('Edit %s', 'siteorigin-panels'), wpName)
			}
			actions={
				<>
					{readOnly ? (
						<Button onClick={close}>{__('Close', 'siteorigin-panels')}</Button>
					) : (
						<>
							<Button tone="plain" onClick={softClose} disabled={waiting}>
								{__('Cancel', 'siteorigin-panels')}
							</Button>
							<Button
								icon={create ? 'add' : 'check'}
								tone="primary"
								disabled={!ready || waiting || savePreference?.busy}
								onClick={submit}
							>
								{waiting
									? __('Applying…', 'siteorigin-panels')
									: savePreference?.checked
										? __('Apply and save', 'siteorigin-panels')
										: create
											? __('Add widget', 'siteorigin-panels')
											: __('Apply changes', 'siteorigin-panels')}
							</Button>
						</>
					)}
				</>
			}
			aside={
				back && !dirty ? (
					<Button icon="left" tone="plain" onClick={back}>
						{__('Choose another widget', 'siteorigin-panels')}
					</Button>
				) : null
			}
			close={softClose}
			busy={waiting}
		>
			<div className="sop-tabbar">
				<Switch
					label={__('Widget settings', 'siteorigin-panels')}
					value={tab}
					onChange={(next) => {
						if (next === 'preview') setPreview(snapshot());
						select(next);
					}}
					choices={[
						{
							id: 'content',
							label: __('Content', 'siteorigin-panels'),
							icon: 'widget',
						},
						...(contentOnly
							? []
							: [
									{
										id: 'styles' as const,
										label: __('Styles', 'siteorigin-panels'),
										icon: 'style' as const,
									},
								]),
						{
							id: 'preview',
							label: __('Preview', 'siteorigin-panels'),
							icon: 'preview',
							disabled: !ready,
						},
					]}
				/>
				{!contentOnly && (
					<Button
						tone="plain"
						icon="edit"
						aria-pressed={showLabel}
						onClick={() => reveal(!showLabel)}
					>
						{__('Label', 'siteorigin-panels')}
					</Button>
				)}
			</div>
			<div className="sop-inset sop-stack">
				{error && (
					<Message error onClose={() => failed('')}>
						{error}
					</Message>
				)}
				{readOnly && (
					<Message>{__('This widget is read-only.', 'siteorigin-panels')}</Message>
				)}
				{!contentOnly && showLabel && (
					<label className="sop-field">
						<span>{__('Widget label', 'siteorigin-panels')}</span>
						<input
							type="text"
							value={string(draft.info.label)}
							onChange={(event) => metadata({ label: event.target.value })}
							placeholder={wpName}
							disabled={readOnly}
						/>
					</label>
				)}
				<div
					hidden={tab !== 'content'}
					className="sop-widget-form"
					data-so-widget-form={name}
					onKeyDown={(event) => {
						if ((event.ctrlKey || event.metaKey) && event.key === 'Enter') {
							event.preventDefault();
							event.stopPropagation();
							submit();
						}
					}}
				>
					{form()}
					{hasFields && !isCustom && (
						<LegacyForm
							extensionsOnly
							widgetClass={name}
							value={widget.instance}
							bridge={bridge}
							status={status}
							dirty={() => touched(true)}
						/>
					)}
				</div>
				{!contentOnly && tab === 'styles' && (
					<Styles
						type="widget"
						style={fields(draft.info.style)}
						widgetClass={name}
						onChange={(style) => metadata({ style })}
					/>
				)}
				{tab === 'preview' && view && (
					<Preview page={view} title={__('Widget preview', 'siteorigin-panels')} />
				)}
			</div>
			{confirmExit && (
				<Confirm
					title={__('Discard widget changes?', 'siteorigin-panels')}
					accept={__('Discard changes', 'siteorigin-panels')}
					ok={close}
					cancel={() => confirm(false)}
					warning
				>
					<p>
						{__(
							'Changes made in this dialog have not been applied yet.',
							'siteorigin-panels',
						)}
					</p>
				</Confirm>
			)}
		</Dialog>
	);
}
