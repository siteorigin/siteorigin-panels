import { announce, reportExtensionError } from './hooks.ts';
import { helpers, model as legacyModels, standaloneForm } from './legacy-model.ts';
import { subscriptions, hub, dialog, builderModel } from './extensions.ts';
import { analysis, installAnalysis } from './seo.ts';
import {
	panePermissions,
	permissions,
	readOnly,
	supportsFeature,
	type Feature,
	type Supports,
} from './supports.ts';
import { legacyLayoutNotice, registerBlock } from './block.tsx';
import { installListCopy } from './block-copy.ts';
import { guardPostVersion, versionNotice } from './block-save.ts';
import { installDetach } from './block-detach.ts';
import { asGroup, fromBlocks } from './blocks.ts';
import { Builder, LayoutField, type Commands } from './builder.tsx';
import { config, inEditorCanvas } from './config.ts';
import { followFormRefresh, postLockDialog, usePostSession } from './session.ts';
import { RecoveryNotice, useRecovery } from './classic-recovery.tsx';
import { LockBackup, postLockMessage } from './recovery-download.tsx';
import { guardChanges } from './unsaved.ts';
import { retainPane } from './controls.ts';
import { fieldPortal } from './field-portals.tsx';
import {
	bool,
	detached,
	emptyPane,
	read,
	readStored,
	write,
	type Layout,
	type Page,
	type Side,
} from './layout.ts';
import { BlockAdvice, ExistingContent, existingTarget } from './reconstruct.tsx';
import { classicPage, decodeTransfer, exportStem } from './transfer.ts';
import { stageTransfer } from './clipboard.ts';
import { Button, Message } from './ui.tsx';

const { useState, useLayoutEffect } = wp.element;

type Options = {
	value?: unknown;
	builderType?: string;
	onChange?: (next: Layout) => void;
	live?: boolean;
	supports?: Partial<Supports>;
};
const mounted = new WeakMap<HTMLElement, ReturnType<typeof initialize>>();
const paneFields = new WeakMap<HTMLElement, { field: Element; options: Options }>();
const standaloneHost = standaloneForm + ' .siteorigin-panels-builder-container';
const primaryHost =
	'[data-so-builder][data-so-post], [data-so-builder][data-so-home],' + standaloneHost;
const earlyForms = new Set<unknown>();

function setupEvent(name: 'before_panels_setup' | 'panels_setup', controller: unknown) {
	try {
		const args = name === 'panels_setup' ? [controller, api] : [controller];
		window.jQuery?.(document).trigger(name, args);
	} catch (error) {
		reportExtensionError(error, name);
	}
}

function notifySetup(controller: unknown) {
	// Widgets Bundle can explicitly mount its fields before the ready callback
	// that mounts the post. Let one-time listeners see the post first.
	if (!window.soPanelsBuilderView && document.querySelector(primaryHost)) {
		earlyForms.add(controller);
		return () => {
			earlyForms.delete(controller);
		};
	}
	setupEvent('panels_setup', controller);
	for (const form of earlyForms) {
		earlyForms.delete(form);
		setupEvent('panels_setup', form);
	}
}

const bundleField = '.siteorigin-page-builder-field';
const customPane = '[data-so-widget-pane]';
const legacyPane = ['.siteorigin-page-builder-widget', bundleField, customPane].join(',');
const widgetPanes = legacyPane + ',[data-so-builder][data-so-nested]';
const selector = ['[data-so-builder]', legacyPane, standaloneHost].join(',');
const templates =
	'#widgets-left,#available-widgets,.widget-template,.siteorigin-widget-field-repeater-item-html';

// An extension can wrap the field in a label or control container. Stop
// at nested builders and hidden repeater templates, which own their inputs.
function paneInput(node: Element) {
	const direct = node.querySelector<HTMLInputElement>(':scope > input.panels-data');
	if (direct) return direct;
	for (const candidate of node.querySelectorAll<HTMLInputElement>('input.panels-data')) {
		let parent = candidate.parentElement;
		while (parent && parent !== node && !parent.matches(selector + ',' + templates))
			parent = parent.parentElement;
		if (parent === node) return candidate;
	}
}

function sourceField(node: Element) {
	if (node.matches(standaloneHost)) {
		// A standalone builder's hidden input is a sibling of the canvas.
		// Ignore the nested builders and any unrelated fields in its form.
		return node
			.closest(standaloneForm)
			?.querySelector<HTMLInputElement>(':scope > input[type="hidden"][name="panels_data"]');
	}
	if (node.matches(legacyPane)) {
		const input = paneInput(node);
		if (input) return input;
	}
	return node.querySelector<HTMLTextAreaElement | HTMLInputElement>(
		':scope > textarea,:scope > input.panels-data',
	);
}

/** In Firefox, the legacy bundle's canvas can report a focused launcher
 * while the outer editor still routes typing to its own body. Re-enter
 * through the canvas container before the dialog remembers its launcher.
 * Leave a focused WordPress control and any other frame alone. */
function focusCanvas(trigger: HTMLElement) {
	if (!inEditorCanvas || document.activeElement !== trigger || !document.hasFocus()) return;
	const container = window.frameElement?.parentElement;
	if (!container || container.ownerDocument.activeElement !== container.ownerDocument.body)
		return;
	const temporary = !container.hasAttribute('tabindex');
	if (temporary) container.tabIndex = -1;
	try {
		container.focus({ preventScroll: true });
		if (container.ownerDocument.activeElement === container)
			trigger.focus({ preventScroll: true });
	} finally {
		if (temporary) container.removeAttribute('tabindex');
	}
}

function classicContent() {
	const source = document.querySelector<HTMLTextAreaElement>('#content');
	let original = source?.defaultValue || '';
	function remember() {
		original = source?.value || '';
	}
	source?.addEventListener('input', remember);
	return {
		read() {
			const visual = window.tinymce?.get('content');
			// An editor instance can exist before its iframe has loaded the
			// document. The textarea remains authoritative during that gap.
			if (visual?.initialized && !visual.isHidden()) {
				if (!source || visual.isDirty?.() !== false)
					return String(visual.getContent() || '');
				// WordPress periodically flushes an unchanged TinyMCE document
				// through removep(). That adds newlines and drops explicit tags,
				// even while hidden behind Page Builder. Use the last exact source
				// only when the textarea contains that automatic serialization.
				if (
					original &&
					source.value !== original &&
					(!visual.undoManager?.hasUndo?.() ||
						wp.editor?.removep?.(original) === source.value) &&
					wp.editor?.removep?.(visual.getContent()) === source.value
				)
					return original;
			}
			return source?.value || '';
		},
		remove: () => source?.removeEventListener('input', remember),
	};
}
function loadState(value: unknown) {
	try {
		return readStored(value).rows.length > 0 ? 'ready' : 'empty';
	} catch {
		return 'locked';
	}
}
function saveForm(form: HTMLFormElement, home: boolean, quickLink: boolean) {
	if (home) {
		form.requestSubmit();
		return;
	}
	if (postLockDialog(form)) throw Error(postLockMessage());
	// Never substitute Publish for a disabled Save Draft. Only Update is safe
	// when a post is already published, scheduled or private.
	const original = form.querySelector<HTMLInputElement>('#original_post_status')?.value;
	const update = !!original && ['publish', 'private', 'future'].includes(original);
	const button = form.querySelector<HTMLButtonElement>(update ? '#publish' : '#save-post');
	// WordPress briefly adds a class during its own autosave. A click in
	// that window is ignored even though the native disabled flag is false.
	if (!button || button.matches(':disabled, .disabled, [aria-disabled="true"]'))
		throw Error(
			quickLink
				? wp.i18n.__(
						'Close the live editor and use the page save controls to save your changes.',
						'siteorigin-panels',
					)
				: wp.i18n.__(
						'Use WordPress’s page controls to finish saving this post.',
						'siteorigin-panels',
					),
		);
	let field: HTMLInputElement | undefined;
	if (quickLink) {
		field = document.createElement('input');
		field.type = 'hidden';
		field.name = 'so_live_editor';
		field.value = '1';
		form.append(field);
	}
	button.click();
	// A prevented submit must not affect later saves outside Live Editor.
	if (field) window.setTimeout(() => field?.remove(), 0);
}
function intent(container: HTMLElement, next: 'classic' | 'block' | 'cancel') {
	let field = container.querySelector<HTMLInputElement>('input[name="so_panels_intent"]');
	if (next === 'cancel') {
		field?.remove();
		return;
	}
	if (!field) {
		field = document.createElement('input');
		field.type = 'hidden';
		field.name = 'so_panels_intent';
		container.append(field);
	}
	field.value = next;
}
function initialize(container: HTMLElement, options: Options) {
	const source = sourceField(container);
	const isPost = container.hasAttribute('data-so-post');
	const home = container.hasAttribute('data-so-home');
	const standalone = container.matches(standaloneHost)
		? container.closest<HTMLFormElement>(standaloneForm)
		: null;
	const primary = isPost || home || !!standalone;
	const formId = Number(standalone?.dataset.postId);
	const selected =
		options.supports ??
		container.getAttribute('data-builder-supports') ??
		standalone?.getAttribute('data-builder-supports') ??
		window.jQuery?.(container).data('builderSupports');
	const supports =
		isPost || home
			? permissions(config.builderSupports)
			: selected == null
				? permissions()
				: panePermissions(selected) || { ...readOnly };
	const initial =
		options.value !== undefined ? detached(options.value) : source ? source.value : false;
	const bundle = container.matches(bundleField);
	const custom = container.matches(customPane);
	const legacy = container.matches(legacyPane);
	const pane = container.hasAttribute('data-so-nested') || legacy;
	const blank = pane && emptyPane(initial);
	const loaded = loadState(blank ? false : initial);
	if (loaded === 'locked' && source && (isPost || standalone)) source.disabled = true;
	const release = loaded === 'locked' && source && pane ? retainPane(source) : undefined;
	const alias = source && !source.classList.contains('siteorigin-panels-data-field');
	if (alias) source.classList.add('siteorigin-panels-data-field');
	const trigger = legacy
		? container.querySelector<HTMLElement>('.siteorigin-panels-display-builder')
		: null;
	const commands: { current: Commands | null } = { current: null };
	const queue: ((api: Commands) => void)[] = [];
	let removed = false;
	const element = document.createElement('div');
	if (pane && source) paneFields.set(element, { field: source, options });
	element.dataset.soRoot = '';
	if (
		custom &&
		trigger &&
		container.dataset.mode === 'dialog' &&
		loaded !== 'locked' &&
		supports.liveEditor
	)
		element.hidden = true;
	// WordPress copies widget form HTML. Replace any copied rendering, retaining
	// only the named textarea as the authoritative form value.
	container.querySelectorAll(':scope > [data-so-root]').forEach((copy) => copy.remove());
	container.append(element);
	const parentForm = container.closest<HTMLFormElement>('form');
	const trackForm = primary || (custom && parentForm?.matches(standaloneForm));
	const unsaved =
		parentForm && trackForm && loaded !== 'locked'
			? guardChanges(parentForm, blank ? false : initial)
			: undefined;
	const events = subscriptions();
	const content = isPost ? classicContent() : undefined;
	const classic = isPost ? document.getElementById('postdivrich') : null;
	const previousHidden = classic?.hidden;
	const setOriginal = (hidden: boolean) => {
		if (classic) classic.hidden = hidden;
	};
	const query = new URLSearchParams(location.search);
	const live =
		options.live ??
		(isPost &&
			(query.get('so_live_editor') === '1' ||
				query.get('siteorigin_panels_live_editor') === '1'));
	// A blank post is still a WordPress document until the author builds a
	// layout. Keep the original editor available if the first edit is undone.
	const switchable =
		loaded === 'empty' && supports.revertToEditor && !!classic?.querySelector('#content');
	const baseline = switchable ? JSON.stringify(write(readStored(initial))) : undefined;

	function publish(layout: Layout) {
		if (removed) return;
		const serialized = JSON.stringify(layout);
		unsaved?.changed(serialized);
		if (source) {
			source.value = serialized;
			source.disabled =
				serialized === baseline && !container.querySelector('[name="so_panels_intent"]');
			source.dispatchEvent(new Event('input', { bubbles: true }));
			source.dispatchEvent(new Event('change', { bubbles: true }));
		}
		const published = JSON.parse(serialized);
		options.onChange?.(published);
		announce('fieldChanged', container, published);
	}
	function run(fn: (api: Commands) => void) {
		if (removed || loaded === 'locked') return;
		if (commands.current) fn(commands.current);
		else queue.push(fn);
	}
	const root = fieldPortal(element) ?? wp.element.createRoot?.(element);
	function showPane(event: Event) {
		event.preventDefault();
		if (trigger) focusCanvas(trigger);
		if (loaded !== 'locked') run((api) => api.openLive());
	}
	trigger?.addEventListener('click', showPane);
	const bridge = {
		...events,
		contentPreview: '',
		$: (target: unknown) => window.jQuery?.(target),
		el: element,
		$el: window.jQuery?.(element),
		config: {
			editorType: isPost ? 'tinyMCE' : 'standalone',
			postId: Number.isSafeInteger(formId) && formId >= 0 ? formId : config.postId,
			builderType:
				isPost || home
					? config.builderType
					: options.builderType ||
						standalone?.dataset.type ||
						container.dataset.type ||
						(pane && !bundle ? 'layout_widget' : 'standalone'),
			supports,
		},
		supports: (feature: Feature) => supportsFeature(supports, feature),
		getData: () =>
			loaded === 'locked'
				? null
				: (commands.current?.getData() ??
					detached(
						write(readStored(blank ? false : initial, container.dataset.soOrder)),
					)),
		setData: (value: unknown, position?: Side) => {
			const input = commands.current ? value : detached(value);
			run((api) => api.setData(input, position));
		},
		displayAddRowDialog: () => run((api) => api.addRow()),
		displayAddWidgetDialog: () => run((api) => api.addWidget()),
		displayAddPrebuiltDialog: () => run((api) => api.showLibrary()),
		displayLiveEditor: () => run((api) => api.openLive()),
		displayHistoryDialog: () => run((api) => api.showHistory()),
		undo: () => run((api) => api.undo()),
		redo: () => run((api) => api.redo()),
		remove: () => {
			if (removed) return;
			removed = true;
			content?.remove();
			unsaved?.remove();
			standalone?.removeEventListener('submit', submit);
			release?.();
			if (alias) source.classList.remove('siteorigin-panels-data-field');
			if (source && window.jQuery?.(source).data('builder') === controller)
				window.jQuery?.(source).removeData('builder');
			trigger?.removeEventListener('click', showPane);
			window
				.jQuery?.(container)
				.removeData('builderView')
				.removeData('soPanelsBuilderWidgetInitialized');
			if (window.soPanelsBuilderView === controller) delete window.soPanelsBuilderView;
			events.off();
			if (root) root.unmount();
			else (wp.element as any).unmountComponentAtNode?.(element);
			element.remove();
			mounted.delete(container);
			setOriginal(!!previousHidden);
			announce('unmounted', container);
		},
	};
	const model = builderModel(
		events,
		bridge.getData,
		bridge.setData,
		loaded === 'locked',
		pane ? initial : undefined,
	);
	const controller = {
		...bridge,
		model,
		get currentData() {
			if (model.loadFailed) return undefined;
			const layout = bridge.getData();
			return layout && Object.keys(layout.grids).length ? layout : '';
		},
	};
	function attachController() {
		window.jQuery?.(container).data('builderView', controller);
		if (source) window.jQuery?.(source).data('builder', controller);
		if (legacy) window.jQuery?.(container).data('soPanelsBuilderWidgetInitialized', true);
	}
	function submit() {
		// PHP can encode an empty standalone template as []. On a real form
		// submission the receiving plugin expects all three collections.
		if (source && loaded === 'empty' && source.value === initial && !source.disabled)
			source.value = JSON.stringify(bridge.getData());
		model.refreshPanelsData();
	}
	standalone?.addEventListener('submit', submit);
	function Host() {
		const [value, update] = useState(blank ? false : initial);
		const [mode, select] = useState<'builder' | 'classic' | 'choice'>(() => {
			if (!switchable || live) return 'builder';
			if (content?.read().trim()) return 'choice';
			const newPost =
				parentForm?.querySelector<HTMLInputElement>('#auto_draft')?.value === '1';
			return query.has('siteorigin_panels') ||
				query.has('siteorigin-page-builder') ||
				(newPost && bool(config.settings['load-on-attach']))
				? 'builder'
				: 'classic';
		});
		const active = mode === 'builder';
		const previous = wp.element.useRef(mode);
		const [existing, original] = useState<string | null>(null);
		function importPage(page: Page) {
			run((api) => api.setData(write(page)));
			original(null);
			select('builder');
		}
		const session = usePostSession(isPost && loaded !== 'locked' ? parentForm : null, source);
		const recovery = useRecovery(
			container,
			isPost && loaded !== 'locked' && !home && !pane,
			initial,
			session.blocked,
			session.taken,
		);
		const notice = session.blocked ? (
			source &&
			!source.disabled && (
				<div tabIndex={-1} ref={session.warning}>
					<Message error>
						{wp.i18n.__(
							'To save this layout, sign in to WordPress in another tab with the account that opened this page. Your changes are still in this editor.',
							'siteorigin-panels',
						)}
					</Message>
				</div>
			)
		) : recovery.late ? (
			<LockBackup classic source={recovery.source} order={recovery.order} />
		) : isPost ? (
			<RecoveryNotice
				worker={recovery}
				starting={!active}
				restore={(copy) => {
					select('builder');
					run((api) => recovery.use(copy, api.restore));
				}}
			/>
		) : null;
		useLayoutEffect(() => {
			setOriginal(active && loaded !== 'locked');
			if (previous.current !== mode) {
				const back = previous.current === 'builder';
				previous.current = mode;
				if (back && !active) {
					const visual = window.tinymce?.get('content');
					if (visual?.initialized && !visual.isHidden()) visual.focus();
					else classic?.querySelector<HTMLTextAreaElement>('#content')?.focus();
				} else
					element
						.querySelector<HTMLButtonElement>(
							'.sop-toolbar button:enabled, .sop-start > .sop-actions > .sop-primary',
						)
						?.focus();
			}
			if (active && commands.current) {
				const api = commands.current;
				queue.splice(0).forEach((fn) => fn(api));
			}
		}, [active, mode]);
		useLayoutEffect(() => {
			if (!legacy) attachController();
			if (standalone) container.classList.remove('so-panels-loading');
			if (primary) window.soPanelsBuilderView = controller;
			const cancel = notifySetup(controller);
			announce('mounted', container, controller);
			events.trigger('builder_attached');
			return cancel;
		}, []);
		if (mode === 'classic')
			return (
				<div className="sop sop-stack sop-start">
					{notice}
					<div className="sop-actions">
						<Button
							tone="primary"
							icon="grid"
							onClick={() => select(content?.read().trim() ? 'choice' : 'builder')}
						>
							{wp.i18n.__('Open Page Builder', 'siteorigin-panels')}
						</Button>
					</div>
				</div>
			);
		if (!active)
			return (
				<div className="sop sop-stack sop-start">
					{notice}
					<Message>
						{wp.i18n.__(
							'This page has WordPress content. Choose how to start before editing it with Page Builder. The original content will be backed up on save.',
							'siteorigin-panels',
						)}
						<BlockAdvice content={content?.read() ?? ''} />
					</Message>
					<div className="sop-actions">
						<Button
							tone="primary"
							icon="convert"
							onClick={() => {
								const html = content?.read() ?? '';
								if (!html.trim()) return select('builder');
								const target = existingTarget(html);
								if ('blocked' in target || target.check) original(html);
								else importPage(classicPage(html, target.widget));
							}}
						>
							{wp.i18n.__('Use existing content', 'siteorigin-panels')}
						</Button>
						<Button onClick={() => select('builder')}>
							{wp.i18n.__('Start with an empty layout', 'siteorigin-panels')}
						</Button>
					</div>
					{existing !== null && (
						<ExistingContent
							content={existing}
							accept={importPage}
							cancel={() => original(null)}
						/>
					)}
				</div>
			);
		return (
			<Builder
				kind={isPost ? 'classic' : home ? 'home' : 'field'}
				layoutWidget={pane && !bundle && !custom && !primary}
				layoutOrder={container.dataset.soOrder}
				supports={supports}
				commands={commands}
				owner={controller}
				value={value}
				live={!!live}
				recovery={notice}
				onChange={(layout) => {
					recovery.change(layout);
					publish(layout);
					update(layout);
				}}
				source={content?.read}
				backToClassic={
					switchable && source?.disabled
						? () => select(content?.read().trim() ? 'choice' : 'classic')
						: undefined
				}
				exportName={
					isPost
						? () =>
								exportStem(
									parentForm?.querySelector<HTMLInputElement>('#title')?.value ??
										'',
									config.postId,
								)
						: undefined
				}
				convert={
					isPost
						? (next, layout) => {
								intent(container, next);
								if (next !== 'cancel') publish(layout);
								else if (source && source.value === baseline) {
									// Undo may have removed the first row while a conversion
									// was pending. Cancel also releases the layout field.
									publish(layout);
									update(layout);
								} else unsaved?.refresh();
							}
						: undefined
				}
				save={
					parentForm && (isPost || home)
						? () => saveForm(parentForm, home, !!live)
						: undefined
				}
			/>
		);
	}
	// $.fn.soPanelsSetupBuilderWidget callers can read the model immediately,
	// including on versions of WordPress that defer the React mount.
	if (legacy) attachController();
	if (!pane) setupEvent('before_panels_setup', controller);
	if (root) root.render(<Host />);
	else wp.element.render?.(<Host />, element);
	return controller;
}
function mount(container: HTMLElement, options: Options = {}) {
	const active = mounted.get(container);
	if (active && container.contains(active.el)) {
		// A provider can retain the widget wrapper and replace only the
		// field. Never write the next edit to a detached input.
		const pane = paneFields.get(active.el);
		if (!pane || container.contains(pane.field)) return active;
		// Keep explicit host permissions and callbacks, but read the
		// replacement value from the new field.
		options = { ...pane.options, value: undefined, ...options };
	}
	active?.remove();
	const handle = initialize(container, options);
	mounted.set(container, handle);
	return handle;
}
function discover(node: Element, options?: Options) {
	if (!node.matches(selector)) return;
	const field = sourceField(node);
	if (
		!field ||
		field.name.includes('__i__') ||
		field.name.includes('__number__') ||
		field.name.includes('{{') ||
		// The old Bundle stores a hidden HTML template in each repeater.
		// Only live rows own a named input and a builder. Never clone a
		// mounted editor into a new item.
		(node.matches(bundleField) && !field.name) ||
		node.closest(templates)
	)
		return;
	if (node.matches(widgetPanes) && node.closest('.widget-content')) {
		const form = node.closest('.widget,form');
		if (form?.querySelector<HTMLInputElement>('input.widget-id')?.value.includes('__i__'))
			return;
	}
	mount(node as HTMLElement, options);
}

export const api = {
	preservesDetachedLayouts: false,
	analysis,
	Builder,
	helpers,
	model: legacyModels,
	LayoutField,
	mount,
	events: hub,
	decodeTransfer,
	stageTransfer,
	dialog,
	get: (container: HTMLElement) => mounted.get(container),
	read,
	readStored,
	write,
	asGroup,
	fromBlocks,
};
declare global {
	interface Window {
		__experimentalEnableRealTimeCollaboration?: boolean;
		SiteOriginPanels: typeof api;
		siteoriginPanels?: typeof api;
		panels?: typeof api;
		soPanelsBuilderView?: unknown;
	}
}
window.SiteOriginPanels = api;
window.siteoriginPanels ??= api;
window.panels ??= api;
const extensions = (window.jQuery as { fn?: Record<string, unknown> } | undefined)?.fn;
if (extensions && !extensions.soPanelsSetupBuilderWidget) {
	extensions.soPanelsSetupBuilderWidget = function (
		this: { each: (fn: (this: HTMLElement) => void) => unknown },
		settings?: boolean | { builderType?: string; builderSupports?: Partial<Supports> },
		force?: boolean,
	) {
		return this.each(function () {
			if (!this.matches(selector) && paneInput(this)) this.dataset.soWidgetPane = '';
			if (force === true || settings === true) mounted.get(this)?.remove();
			const options = typeof settings === 'object' && settings ? settings : {};
			discover(this, { builderType: options.builderType, supports: options.builderSupports });
		});
	};
}
if (!inEditorCanvas) registerBlock();
wp.domReady(() => {
	if (!inEditorCanvas) {
		const { postId, postRoute, documentVersion } = config;
		const user = Number(config.legacyOptions?.user);
		if (
			postId &&
			postRoute?.startsWith('/') &&
			documentVersion &&
			Number.isSafeInteger(user) &&
			user > 0
		)
			wp.apiFetch.use?.(
				guardPostVersion(
					postId,
					postRoute,
					user,
					documentVersion,
					(field, value) => {
						const editor = wp.data.select('core/editor');
						// Leave real-time collaboration and other entities to core.
						if (
							window.__experimentalEnableRealTimeCollaboration ||
							postId !== Number(editor?.getCurrentPostId?.())
						)
							return false;
						if (field === undefined)
							return editor?.isSavingPost?.() || editor?.isAutosavingPost?.();
						// Require the exact pending document or visibility field.
						// An independent REST write must not advance the version.
						const core = wp.data.select('core');
						const key = ['postType', editor.getCurrentPostType(), postId] as const;
						if (!core?.isSavingEntityRecord?.(...key)) return false;
						const edited = core.getEntityRecordEdits?.(...key);
						return edited?.[field] === value;
					},
					versionNotice,
					config.firstLayout,
				),
			);
		followFormRefresh();
		installAnalysis();
		installListCopy(config);
		api.preservesDetachedLayouts = installDetach();
		legacyLayoutNotice();
	}
	// Classic extensions register one-time setup listeners in jQuery's ready
	// callbacks. Queue discovery behind them, with the post before its forms.
	const post = document.querySelector(primaryHost);
	if (post && window.jQuery) window.jQuery(() => watchFields(post));
	else watchFields(post);
});

function watchFields(post: Element | null) {
	if (post?.isConnected) discover(post);
	document.querySelectorAll(selector).forEach((node) => {
		if (node !== post) discover(node);
	});
	// A cloned WordPress widget can receive its final number after the
	// wrapper is in the DOM. Updating an input value is not a DOM insertion.
	window
		.jQuery?.(document)
		.on(
			'widget-added.soPanelsFields widget-updated.soPanelsFields',
			(_event: unknown, widget?: Element | { 0?: Element }) => {
				const host = widget instanceof Element ? widget : widget?.[0];
				if (
					!(host instanceof Element) ||
					!host.isConnected ||
					host.closest('.sop-legacy-widget')
				)
					return;
				if (host.matches(widgetPanes)) discover(host);
				host.querySelectorAll(widgetPanes).forEach((node) => discover(node));
			},
		);
	const observe = new MutationObserver((changes) => {
		for (const mutation of changes) {
			for (const item of mutation.addedNodes) {
				if (item.nodeType !== 1) continue;
				const node = item as Element;
				discover(node);
				node.querySelectorAll(selector).forEach((child) => discover(child));
			}
			for (const item of mutation.removedNodes) {
				if (item.nodeType !== 1 || item.isConnected) continue;
				const node = item as HTMLElement;
				mounted.get(node)?.remove();
				node.querySelectorAll<HTMLElement>(selector).forEach((entry) =>
					mounted.get(entry)?.remove(),
				);
			}
		}
	});
	observe.observe(document.body, { childList: true, subtree: true });
	announce('ready', api);
}
