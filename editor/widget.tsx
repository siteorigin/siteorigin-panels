import {
	accountId,
	className,
	config,
	display,
	failure,
	label,
	layoutClass,
	legacy,
	loopClass,
	post,
	providerStatus,
	storageKey,
	widgetDefinition,
	widgetEditor,
	type LayoutInput,
} from './config.ts';
import {
	choiceIndex,
	groupWidgets,
	plainLabel,
	searchWords,
	widgetVisible,
} from './widget-catalog.ts';
import type { DialogView } from './extensions.ts';
import {
	advanceLabel,
	canReturn,
	ownsMovementKey,
	ownsShortcut,
	useValidationFocus,
} from './focus.ts';
import { holdSave, validateDialog, type ValidationHost } from './validation.ts';
import { useDialogChanges } from './unsaved.ts';
import type { Supports } from './supports.ts';
import { CoreFields, coreWidgets } from './core-fields.tsx';
import { AudienceContext, usePostId } from './context.ts';
import { editorFilter } from './hooks.ts';
import { editorLocale } from './locale.ts';
import { LegacyForm, type FormBridge } from './legacy-form.tsx';
import { standaloneForm } from './legacy-model.ts';
import {
	bool,
	detached,
	emptyPage,
	emptyPane,
	fields,
	newRow,
	readStored,
	record,
	rowInsert,
	string,
	widgetInsert,
	write,
	type Data,
	type Target,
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
	ItemActions,
	Message,
	Search,
	Switch,
	Tool,
	type SavePreference,
} from './ui.tsx';

const { useLayoutEffect, useMemo, useRef, useState } = wp.element;
const { sprintf } = wp.i18n;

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
		if (!accountId()) return [];
		const data = JSON.parse(localStorage.getItem(storageKey('recent')) || '[]');
		return Array.isArray(data)
			? data
					.slice(0, 8)
					.filter(
						(key) =>
							typeof key === 'string' &&
							Object.prototype.hasOwnProperty.call(config.widgets, key),
					)
			: [];
	} catch {
		return [];
	}
}
export function rememberWidget(name: string) {
	try {
		if (!accountId()) return;
		localStorage.setItem(
			storageKey('recent'),
			JSON.stringify([name, ...recentWidgets().filter((id) => id !== name)].slice(0, 8)),
		);
	} catch {
		/* The editor works when browser storage is disabled. */
	}
}

type LibraryProps = { pick: (widgetClass: string) => void; close: () => void };
/** Use the rendered grid so arrows follow the current dialog width and
 * direction. Leave Tab order and text navigation in the search box alone. */
function browseWidgets(event: React.KeyboardEvent<HTMLDivElement>, single?: () => void) {
	if (!ownsMovementKey(event)) return;
	const target = event.target as HTMLElement;
	const search = target.matches('.sop-search input');
	const { key, currentTarget: library } = event;
	if (search && key === 'Enter') {
		event.preventDefault();
		event.stopPropagation();
		single?.();
		return;
	}
	if (search ? key !== 'ArrowDown' : !target.matches('button[data-so-widget]')) return;
	if (!['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End'].includes(key)) return;
	const buttons = Array.from(
		library.querySelectorAll<HTMLElement>('button[data-so-widget]:enabled'),
	);
	if (!buttons.length) return;
	const width = buttons.findIndex((item) => item.offsetTop !== buttons[0].offsetTop);
	const index = search
		? 0
		: choiceIndex(
				key,
				buttons.indexOf(target),
				buttons.length,
				width < 0 ? buttons.length : width,
				getComputedStyle(target).direction === 'rtl',
			);
	if (index === undefined) return;
	event.preventDefault();
	event.stopPropagation();
	if (index === -1) {
		library.querySelector<HTMLInputElement>('.sop-search input')?.focus();
		return;
	}
	const next = buttons[index];
	next.focus({ preventScroll: true });
	// Browser focus scrolling does not account for the sticky search strip.
	const scroller = library.closest<HTMLElement>('.sop-dialog__body');
	const filter = library.querySelector('.sop-library__filter');
	if (!scroller || !filter) return;
	const top = filter.getBoundingClientRect().bottom + 6;
	const bottom = scroller.getBoundingClientRect().bottom - 6;
	const box = next.getBoundingClientRect();
	const shift =
		box.top < top || box.height > bottom - top
			? box.top - top
			: Math.max(0, box.bottom - bottom);
	// A preceding system shortcut may still be scrolling the list. Stop
	// that animation on ordinary navigation even if the item is visible
	// now, before the browser moves it under the sticky filter.
	scroller.scrollTo({ top: scroller.scrollTop + shift, behavior: 'instant' });
}

export function WidgetLibrary({ pick, close }: LibraryProps) {
	const [query, set] = useState('');
	const [group, select] = useState('all');
	const [recent] = useState(recentWidgets);
	const [standalone] = useState(() => !!document.querySelector(standaloneForm));
	const needle = searchWords(query);
	const locale = editorLocale();
	const { entries, categories } = useMemo(() => {
		const collator = new Intl.Collator(locale);
		const entries = Object.entries(config.widgets)
			.filter(([id, item]) => widgetVisible(id, item))
			.sort(([a], [b]) => collator.compare(label(a), label(b)));
		const categories = groupWidgets(entries, legacy().widget_dialog_tabs, recent, {
			all: wp.i18n.__('All widgets', 'siteorigin-panels'),
			recent: wp.i18n.__('Recent', 'siteorigin-panels'),
			wordpress: 'WordPress',
			siteorigin: 'SiteOrigin',
			'so-widgets-bundle': wp.i18n.__('Widgets Bundle', 'siteorigin-panels'),
			panels: wp.i18n.__('Page Builder', 'siteorigin-panels'),
			recommended: wp.i18n.__('Recommended', 'siteorigin-panels'),
		});
		return {
			categories: categories.map((item) => ({
				...item,
				label: display(plainLabel(item.label)),
				message: display(plainLabel(item.message || '')),
			})),
			entries: entries.map(([id, entry]) => ({
				id,
				entry,
				text: searchWords(
					display([label(id), entry.description, id, entry.id_base].join(' ')),
				).join(' '),
			})),
		};
	}, [recent, locale]);
	const current = categories.find((item) => item.id === group) || categories[0];
	const list = entries.filter(
		({ id, text }) => current.members.has(id) && needle.every((token) => text.includes(token)),
	);
	if (group === 'recent') list.sort((a, b) => recent.indexOf(a.id) - recent.indexOf(b.id));
	const compact =
		categories.length > 6 || categories.reduce((sum, item) => sum + item.label.length, 0) > 88;
	return (
		<Dialog
			type="widgets"
			title={wp.i18n.__('Add widget', 'siteorigin-panels')}
			size="wide"
			close={close}
		>
			<div
				className="sop-library"
				onKeyDown={(event) =>
					browseWidgets(event, list.length === 1 ? () => pick(list[0].id) : undefined)
				}
			>
				<div className="sop-library__filter">
					{/* Standalone form extensions select a group by clicking its
					    original tab during open_dialog. Keep those programmatic
					    targets off the keyboard and out of the visible group list. */}
					{standalone && (
						<span className="so-sidebar-tabs" hidden>
							{categories
								.filter(({ id }) => id.startsWith('tab:'))
								.map((item) => (
									<a
										key={item.id}
										href={'#' + item.id.slice(4)}
										tabIndex={-1}
										onClick={(event) => {
											event.preventDefault();
											select(item.id);
										}}
									>
										{item.label}
									</a>
								))}
						</span>
					)}
					<Search
						placeholder={wp.i18n.__('Search widgets', 'siteorigin-panels')}
						value={query}
						set={set}
					/>
					<div className="sop-actions">
						{compact ? (
							<label className="sop-field">
								<span className="sop-sr-only">
									{wp.i18n.__('Widget group', 'siteorigin-panels')}
								</span>
								<select
									value={group}
									onChange={(event) => select(event.currentTarget.value)}
								>
									{categories.map((item) => (
										<option key={item.id} value={item.id}>
											{item.label}
										</option>
									))}
								</select>
							</label>
						) : (
							<Switch
								label={wp.i18n.__('Widget group', 'siteorigin-panels')}
								value={group}
								onChange={select}
								choices={categories}
							/>
						)}
						<span className="sop-counter" aria-live="polite" aria-atomic="true">
							<span aria-hidden="true">{list.length}</span>
							<span className="sop-sr-only">
								{sprintf(
									wp.i18n._n(
										'%d widget',
										'%d widgets',
										list.length,
										'siteorigin-panels',
									),
									list.length,
								)}
							</span>
						</span>
					</div>
				</div>
				{current.message && (
					<div className="sop-inset">
						<Message>{current.message}</Message>
					</div>
				)}
				{!list.length ? (
					<div className="sop-inset">
						<Message>
							{wp.i18n.__(
								'No matching widgets. Try a different search or group.',
								'siteorigin-panels',
							)}
						</Message>
					</div>
				) : (
					<div className="sop-library__grid">
						{list.map(({ id, entry: spec }) => (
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
									{spec.description && (
										<small>{display(plainLabel(spec.description))}</small>
									)}
								</span>
							</button>
						))}
					</div>
				)}
			</div>
		</Dialog>
	);
}

declare global {
	interface Window {
		sowbForms?: {
			flushWidgetForm?: (
				form: HTMLElement,
				options: { signal: AbortSignal },
			) => Promise<void>;
		};
	}
}

type WidgetInput = {
	widget: Widget;
	parents: unknown[];
	create: boolean;
	apply: (item: Widget, saveRequested: boolean, destination?: Target | 'duplicate') => void;
	remove?: () => void;
	adjacent?: { previous?: Target; next?: Target };
	validationHost?: ValidationHost;
	close: () => void;
	Nested: React.ComponentType<LayoutInput>;
	initialStyles?: boolean;
	contentOnly?: boolean;
	savePreference?: SavePreference;
	back?: () => void;
};
export function WidgetDialog({
	widget,
	parents,
	create,
	apply,
	remove,
	adjacent,
	validationHost,
	close,
	Nested,
	initialStyles = false,
	contentOnly = false,
	savePreference,
	back,
}: WidgetInput) {
	const outer = wp.element.useContext(AudienceContext);
	const source = className(widget.info.class);
	const name = widgetEditor(source);
	const [tab, select] = useState<'content' | 'styles' | 'preview'>(
		initialStyles ? 'styles' : 'content',
	);
	const isLoop = name === loopClass && !!config.postLoop;
	const [draft, setDraft] = useState(() => detached(widget));
	const lastInput = useRef<Data | null>(null);
	const [error, failed] = useState<{ message: string } | null>(null);
	const [operation, setOperation] = useState<'apply' | 'preview'>();
	const waiting = !!operation;
	const focus = useValidationFocus(error, waiting);
	const dialog = useRef<DialogView | null>(null);
	const previewButton = useRef<HTMLButtonElement | null>(null);
	const [dirty, touched] = useState(false);
	useDialogChanges(dirty);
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
	const filtered = isLayout && !!config.layoutBuilderSupports;
	const [controls, setControls] = useState<Supports>();
	const required = !!(definition?.acf || definition?.formExtensions || filtered);
	const probe = !required && !isCustom && !!definition?.id_base && !!config.widgetExtensionAjax;
	const hasFields = required || probe;
	const [ready, status] = useState(!isCustom && !hasFields);
	const [preview, setPreview] = useState<Widget | null>(null);
	const lockedLayout = useMemo(() => {
		const nested = widget.instance.panels_data;
		if (!isLayout || emptyPane(nested)) return false;
		try {
			readStored(nested, widget.nestedOrder);
			return false;
		} catch {
			return true;
		}
	}, [isLayout, widget]);
	const readOnly = bool(widget.info.read_only) || lockedLayout;
	const [showLabel, reveal] = useState(!!widget.info.label);
	const wpName = label(name, widget.key);

	useLayoutEffect(() => () => request.current?.abort(), []);
	useLayoutEffect(() => {
		const tab = previewButton.current;
		if (!tab || waiting) return;
		previewButton.current = null;
		if (!error && canReturn(tab)) tab.focus({ preventScroll: true });
	}, [waiting, error]);

	function instance(value: Data) {
		lastInput.current = value;
		touched(true);
		setDraft((old) => ({ ...old, instance: value, info: { ...old.info, raw: true } }));
	}
	function metadata(change: Data) {
		touched(true);
		setDraft((old) => ({ ...old, info: { ...old.info, ...change } }));
	}
	function snapshot() {
		// An extension can send an input through onChange during Apply,
		// before React renders the new value. Only accept real edits here.
		// A Bundle form's own snapshot can also include inherited defaults.
		const values = lastInput.current;
		const current =
			!values || values === draft.instance
				? draft
				: { ...draft, instance: values, info: { ...draft.info, raw: true } };
		if (!bridge.current || (!create && !bridge.current.touched)) return current;
		return {
			...current,
			instance: bridge.current.snapshot(current.instance),
			info: { ...current.info, raw: true },
		};
	}
	function softClose() {
		if (!dirty && !bridge.current?.touched) close();
		else confirm(true);
	}
	function stopWaiting() {
		request.current?.abort();
		setOperation(undefined);
	}
	function begin(action: 'apply' | 'preview') {
		request.current?.abort();
		const controller = new AbortController();
		request.current = controller;
		setOperation(action);
		failed(null);
		return controller;
	}
	function fieldFlusher() {
		const node = dialog.current?.el;
		const forms = window.sowbForms;
		const flush = forms?.flushWidgetForm;
		if (!isBundle || !node || typeof flush !== 'function') return;
		return (signal: AbortSignal) => flush.call(forms, node, { signal });
	}
	// A media integration can update TinyMCE directly, with no input event.
	// Let fields publish the visible values to this dialog before taking the
	// preview. Only Apply may validate the widget or save the document.
	async function showPreview() {
		if (waiting || !ready) return;
		const flush = fieldFlusher();
		let controller: AbortController | undefined;
		try {
			if (flush) {
				previewButton.current =
					dialog.current?.el.querySelector<HTMLButtonElement>(
						'.sop-tabbar > .sop-switch button:focus',
					) ?? null;
				controller = begin('preview');
				await flush(controller.signal);
				if (controller.signal.aborted) return;
			}
			setPreview(snapshot());
			select('preview');
		} catch (reason) {
			if (controller?.signal.aborted) return;
			select('content');
			failed({ message: failure(reason) });
		} finally {
			if (controller && !controller.signal.aborted) setOperation(undefined);
		}
	}
	async function submit(destination?: Target | 'duplicate') {
		if (waiting || !ready || readOnly || savePreference?.busy) return;
		if (destination === 'duplicate' && (create || contentOnly)) return;
		const controller = begin('apply');
		let release: ReturnType<typeof holdSave> | undefined;
		try {
			const flush = fieldFlusher();
			if (flush) {
				release = holdSave(controller.signal, validationHost);
				await flush(controller.signal);
				if (controller.signal.aborted) return;
			}
			let next = snapshot();
			const validation = validateDialog(
				dialog.current,
				next.instance,
				name,
				bridge.current?.id || widget.key,
				controller.signal,
			);
			// Keep the same WordPress save lock across a delayed extension
			// response and the following WP_Widget update.
			if (typeof validation !== 'boolean')
				release ??= holdSave(controller.signal, validationHost);
			const valid = typeof validation === 'boolean' ? validation : await validation;
			if (controller.signal.aborted) return;
			if (!valid) {
				select('content');
				throw Error(
					wp.i18n.__(
						'The widget could not be saved. Check its settings.',
						'siteorigin-panels',
					),
				);
			}
			if (isLayout) {
				const inner = next.instance.panels_data;
				// Existing unconfigured panes can carry legacy empty strings.
				// Only initialize a new widget when no nested edit was made.
				if (!emptyPane(inner)) readStored(inner, widget.nestedOrder);
				else if (create)
					next = {
						...next,
						instance: { ...next.instance, panels_data: write(emptyPage()) },
					};
			}
			if (isCustom && (create || bridge.current?.touched)) {
				release ??= holdSave(controller.signal, validationHost);
				const response = await post<{ instance: Data }>(
					'widget',
					{ postId, widgetClass: source, instance: next.instance },
					controller.signal,
				);
				if (
					!response?.instance ||
					(!record(response.instance) && !Array.isArray(response.instance))
				)
					throw Error(wp.i18n.__('Could not validate this widget.', 'siteorigin-panels'));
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
			let accepted = next;
			if (wp.hooks?.hasFilter?.('siteorigin.panels.beforeApplyWidget') !== false) {
				const filtered = editorFilter(
					'beforeApplyWidget',
					detached(next),
					detached(widget),
					create,
				);
				if (!filtered.ok) throw filtered.error;
				accepted = detached(filtered.value);
			}
			if (!accepted?.info?.class || !record(accepted.instance))
				throw Error(
					wp.i18n.__(
						'The widget could not be saved. Check its settings.',
						'siteorigin-panels',
					),
				);
			if (create) rememberWidget(name);
			if (create || bridge.current?.touched) {
				const refresh = bridge.current?.updated();
				if (refresh) {
					release ??= holdSave(controller.signal, validationHost);
					await refresh;
					if (controller.signal.aborted) return;
				}
			}
			apply(
				contentOnly
					? {
							...widget,
							instance: accepted.instance,
							info: { ...widget.info, raw: accepted.info.raw },
						}
					: accepted,
				release?.() ?? false,
				destination,
			);
		} catch (reason) {
			if (!controller.signal.aborted) failed({ message: failure(reason) });
		} finally {
			release?.();
			if (!controller.signal.aborted) setOperation(undefined);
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

	function applyLabel() {
		if (operation === 'preview') return wp.i18n.__('Loading…', 'siteorigin-panels');
		if (operation === 'apply') return wp.i18n.__('Applying…', 'siteorigin-panels');
		if (savePreference?.checked) return wp.i18n.__('Apply and save', 'siteorigin-panels');
		return create
			? wp.i18n.__('Add widget', 'siteorigin-panels')
			: wp.i18n.__('Apply changes', 'siteorigin-panels');
	}

	function form() {
		if (isLoop && config.postLoop)
			return (
				<PostLoop value={draft.instance} onChange={instance} settings={config.postLoop} />
			);
		if (filtered && !controls) return null;
		if (isLayout)
			return (
				<Nested
					layoutWidget
					supports={controls}
					layoutOrder={widget.nestedOrder}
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
				widgetClass={source}
				provider={(title) => providerStatus(widget, title)}
				value={widget.instance}
				bridge={bridge}
				status={status}
				dirty={() => touched(true)}
			/>
		);
	}
	return (
		<Dialog
			type="widget"
			view={dialog}
			ready={ready}
			savePreference={readOnly ? undefined : savePreference}
			size={isLayout ? 'wide' : 'large'}
			title={
				create
					? sprintf(wp.i18n.__('Add %s', 'siteorigin-panels'), wpName)
					: sprintf(wp.i18n.__('Edit %s', 'siteorigin-panels'), wpName)
			}
			actions={
				<>
					{readOnly ? (
						<Button onClick={close}>{wp.i18n.__('Close', 'siteorigin-panels')}</Button>
					) : (
						<>
							<Button tone="plain" onClick={waiting ? stopWaiting : softClose}>
								{waiting
									? wp.i18n.__('Stop waiting', 'siteorigin-panels')
									: wp.i18n.__('Cancel', 'siteorigin-panels')}
							</Button>
							<Button
								icon={create ? 'add' : 'check'}
								tone="primary"
								disabled={!ready || waiting || savePreference?.busy}
								onClick={() => submit()}
							>
								{applyLabel()}
							</Button>
						</>
					)}
				</>
			}
			aside={
				back && !dirty && !waiting ? (
					<Button icon="left" tone="plain" onClick={back}>
						{wp.i18n.__('Choose another widget', 'siteorigin-panels')}
					</Button>
				) : adjacent && !readOnly ? (
					<>
						<Tool
							icon={document.documentElement.dir === 'rtl' ? 'right' : 'left'}
							label={wp.i18n.__('Previous widget', 'siteorigin-panels')}
							title={wp.i18n.__(
								'Apply changes and edit the previous widget',
								'siteorigin-panels',
							)}
							disabled={
								!adjacent.previous || !ready || waiting || savePreference?.busy
							}
							onClick={() => submit(adjacent.previous)}
						/>
						<Tool
							icon={document.documentElement.dir === 'rtl' ? 'left' : 'right'}
							label={wp.i18n.__('Next widget', 'siteorigin-panels')}
							title={wp.i18n.__(
								'Apply changes and edit the next widget',
								'siteorigin-panels',
							)}
							disabled={!adjacent.next || !ready || waiting || savePreference?.busy}
							onClick={() => submit(adjacent.next)}
						/>
					</>
				) : null
			}
			close={softClose}
			busy={waiting}
		>
			<div className="sop-tabbar">
				<Switch
					label={wp.i18n.__('Widget settings', 'siteorigin-panels')}
					value={tab}
					onChange={(next) => {
						if (next === 'preview') void showPreview();
						else select(next);
					}}
					choices={[
						{
							id: 'content',
							label: wp.i18n.__('Content', 'siteorigin-panels'),
							icon: 'widget',
						},
						...(contentOnly
							? []
							: [
									{
										id: 'styles' as const,
										label: wp.i18n.__('Styles', 'siteorigin-panels'),
										icon: 'style' as const,
									},
								]),
						{
							id: 'preview',
							label: wp.i18n.__('Preview', 'siteorigin-panels'),
							icon: 'preview',
							disabled: !ready,
						},
					]}
				/>
				<div className="sop-actions">
					{!contentOnly && (
						<Button
							tone="plain"
							icon="edit"
							aria-pressed={showLabel}
							onClick={() => reveal(!showLabel)}
						>
							{wp.i18n.__('Label', 'siteorigin-panels')}
						</Button>
					)}
					{!create && !readOnly && (
						<ItemActions
							kind="widget"
							disabled={!ready || waiting || savePreference?.busy}
							duplicate={contentOnly ? undefined : () => submit('duplicate')}
							remove={remove}
						/>
					)}
				</div>
			</div>
			<div className="sop-inset sop-stack" {...focus}>
				{error && (
					<Message error onClose={() => failed(null)}>
						{error.message}
					</Message>
				)}
				{readOnly && (
					<Message>
						{wp.i18n.__('This widget is read-only.', 'siteorigin-panels')}
					</Message>
				)}
				{!contentOnly && showLabel && (
					<label className="sop-field">
						<span>{wp.i18n.__('Widget label', 'siteorigin-panels')}</span>
						<input
							type="text"
							value={string(draft.info.label)}
							onKeyDown={advanceLabel}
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
						if (
							event.key === 'Enter' &&
							!event.shiftKey &&
							!event.repeat &&
							ownsShortcut(event)
						) {
							event.preventDefault();
							event.stopPropagation();
							submit();
						}
					}}
				>
					<AudienceContext.Provider
						value={() => [
							...outer(),
							...parents,
							draft.info.style,
							draft.instance.siteoriginPremium,
						]}
					>
						{form()}
						{hasFields && !isCustom && (
							<LegacyForm
								extensionsOnly
								probe={probe}
								controls={filtered ? setControls : undefined}
								widgetClass={source}
								value={widget.instance}
								bridge={bridge}
								status={status}
								dirty={() => touched(true)}
							/>
						)}
					</AudienceContext.Provider>
				</div>
				{!contentOnly && tab === 'styles' && (
					<Styles
						type="widget"
						style={fields(draft.info.style)}
						widgetClass={source}
						onChange={(style) => metadata({ style })}
					/>
				)}
				{tab === 'preview' && view && (
					<Preview
						page={view}
						title={wp.i18n.__('Widget preview', 'siteorigin-panels')}
					/>
				)}
			</div>
			{confirmExit && (
				<Confirm
					title={wp.i18n.__('Discard widget changes?', 'siteorigin-panels')}
					accept={wp.i18n.__('Discard changes', 'siteorigin-panels')}
					ok={close}
					cancel={() => confirm(false)}
					warning
				>
					<p>
						{wp.i18n.__(
							'Changes made in this dialog have not been applied yet.',
							'siteorigin-panels',
						)}
					</p>
				</Confirm>
			)}
		</Dialog>
	);
}
