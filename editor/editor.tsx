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
import { asGroup, fromBlocks } from './blocks.ts';
import { Builder, LayoutField, type Commands } from './builder.tsx';
import { config, textWidget } from './config.ts';
import { RecoveryNotice, useRecovery } from './classic-recovery.tsx';
import { guardChanges } from './unsaved.ts';
import { retainPane } from './controls.ts';
import { fieldPortal } from './field-portals.tsx';
import { bool, detached, emptyPane, read, write, type Layout, type Page } from './layout.ts';
import { ExistingContent, mayContainLayout } from './reconstruct.tsx';
import { classicPage, decodeTransfer, exportStem } from './transfer.ts';
import { Button, Message } from './ui.tsx';

const { useState, useLayoutEffect } = wp.element;

type Options = {
	value?: unknown;
	onChange?: (next: Layout) => void;
	live?: boolean;
	supports?: Partial<Supports>;
};
const mounted = new WeakMap<HTMLElement, ReturnType<typeof initialize>>();
const selector = '[data-so-builder],.siteorigin-page-builder-widget';
function sourceField(node: Element) {
	return node.querySelector<HTMLTextAreaElement | HTMLInputElement>(
		':scope > textarea,:scope > input.panels-data',
	);
}

function sourceContent() {
	const visual = window.tinymce?.get('content');
	const source = document.querySelector<HTMLTextAreaElement>('#content');
	// A newly initialized visual editor can be blank during startup, then
	// normalize whitespace, shortcodes and paragraph tags on getContent().
	// Prefer WordPress's text field unless there are actual visual edits.
	if (visual && !visual.isHidden() && (!source || visual.isDirty?.() !== false))
		return String(visual.getContent() || '');
	return source?.value || '';
}
function loadState(value: unknown) {
	try {
		return read(value).rows.length > 0 ? 'ready' : 'empty';
	} catch {
		return 'locked';
	}
}
function saveForm(form: HTMLFormElement, home: boolean, quickLink: boolean) {
	if (home) {
		form.requestSubmit();
		return;
	}
	// Never substitute Publish for a disabled Save Draft. Only Update is safe
	// when a post is already published, scheduled or private.
	const original = form.querySelector<HTMLInputElement>('#original_post_status')?.value;
	const update = !!original && ['publish', 'private', 'future'].includes(original);
	const button = form.querySelector<HTMLButtonElement>(update ? '#publish' : '#save-post');
	if (!button || button.disabled)
		throw Error(
			wp.i18n.__(
				'Close the live editor and use the page save controls to save your changes.',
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
	const selected =
		options.supports ??
		container.getAttribute('data-builder-supports') ??
		window.jQuery?.(container).data('builderSupports');
	const supports =
		isPost || home
			? permissions(config.builderSupports)
			: selected == null
				? permissions()
				: panePermissions(selected) || { ...readOnly };
	const initial =
		options.value !== undefined ? detached(options.value) : source ? source.value : false;
	const legacy = container.classList.contains('siteorigin-page-builder-widget');
	const pane = container.hasAttribute('data-so-nested') || legacy;
	const blank = pane && emptyPane(initial);
	const loaded = loadState(blank ? false : initial);
	if (loaded === 'locked' && source && isPost) source.disabled = true;
	const release = loaded === 'locked' && source && pane ? retainPane(source) : undefined;
	const alias = source && !source.classList.contains('siteorigin-panels-data-field');
	if (alias) source.classList.add('siteorigin-panels-data-field');
	const trigger = legacy
		? container.querySelector<HTMLElement>('.siteorigin-panels-display-builder')
		: null;
	const commands: { current: Commands | null } = { current: null };
	const queue: ((api: Commands) => void)[] = [];
	const element = document.createElement('div');
	element.dataset.soRoot = '';
	// WordPress copies widget form HTML. Replace any copied rendering, retaining
	// only the named textarea as the authoritative form value.
	container.querySelectorAll(':scope > [data-so-root]').forEach((copy) => copy.remove());
	container.append(element);
	const parentForm = container.closest<HTMLFormElement>('form');
	const unsaved =
		parentForm && (isPost || home) && loaded !== 'locked'
			? guardChanges(parentForm, initial)
			: undefined;
	const events = subscriptions();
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

	function publish(layout: Layout) {
		const serialized = JSON.stringify(layout);
		unsaved?.changed(serialized);
		if (source) {
			source.value = serialized;
			source.disabled = false;
			source.dispatchEvent(new Event('input', { bubbles: true }));
			source.dispatchEvent(new Event('change', { bubbles: true }));
		}
		const published = JSON.parse(serialized);
		options.onChange?.(published);
		wp.hooks?.doAction('siteorigin.panels.fieldChanged', container, published);
	}
	function run(fn: (api: Commands) => void) {
		if (commands.current) fn(commands.current);
		else queue.push(fn);
	}
	const root = fieldPortal(element) ?? wp.element.createRoot?.(element);
	function showPane(event: Event) {
		event.preventDefault();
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
			postId: config.postId,
			builderType: isPost || home ? config.builderType : 'standalone',
			supports,
		},
		supports: (feature: Feature) => supportsFeature(supports, feature),
		getData: () =>
			loaded === 'locked'
				? null
				: (commands.current?.getData() ?? detached(write(read(blank ? false : initial)))),
		setData: (value: unknown) => {
			const input = commands.current ? value : detached(value);
			run((api) => api.setData(input));
		},
		displayAddRowDialog: () => run((api) => api.addRow()),
		displayAddWidgetDialog: () => run((api) => api.addWidget()),
		displayAddPrebuiltDialog: () => run((api) => api.showLibrary()),
		displayLiveEditor: () => run((api) => api.openLive()),
		displayHistoryDialog: () => run((api) => api.showHistory()),
		undo: () => run((api) => api.undo()),
		redo: () => run((api) => api.redo()),
		remove: () => {
			unsaved?.remove();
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
			wp.hooks?.doAction('siteorigin.panels.unmounted', container);
		},
	};
	const model = builderModel(events, bridge.getData, bridge.setData, loaded === 'locked');
	const controller = { ...bridge, model };
	function Host() {
		const [value, update] = useState(blank ? false : initial);
		const [active, activate] = useState(
			() =>
				!isPost ||
				loaded !== 'empty' ||
				!supports.revertToEditor ||
				!sourceContent().trim() ||
				bool(config.settings['load-on-attach']),
		);
		const [existing, original] = useState<string | null>(null);
		function importPage(page: Page) {
			run((api) => api.setData(write(page)));
			original(null);
			activate(true);
		}
		const recovery = useRecovery(
			container,
			isPost && loaded !== 'locked' && !home && !pane,
			initial,
		);
		const notice = isPost ? (
			<RecoveryNotice
				worker={recovery}
				starting={!active}
				restore={(copy) => {
					activate(true);
					run((api) => recovery.use(copy, api.restore));
				}}
			/>
		) : null;
		useLayoutEffect(() => {
			setOriginal(active && loaded !== 'locked');
			if (active && commands.current) {
				const api = commands.current;
				queue.splice(0).forEach((fn) => fn(api));
			}
		}, [active]);
		useLayoutEffect(() => {
			window.jQuery?.(container).data('builderView', controller);
			if (source) window.jQuery?.(source).data('builder', controller);
			if (legacy) window.jQuery?.(container).data('soPanelsBuilderWidgetInitialized', true);
			if (isPost || home) window.soPanelsBuilderView = controller;
			window.jQuery?.(document).trigger('panels_setup', [controller, api]);
			wp.hooks?.doAction('siteorigin.panels.mounted', container, controller);
			events.trigger('builder_attached');
		}, []);
		if (!active)
			return (
				<div className="sop sop-stack sop-start">
					{notice}
					<Message>
						{wp.i18n.__(
							'This page has WordPress content. Choose how to start before editing it with Page Builder. The original content will be backed up on save.',
							'siteorigin-panels',
						)}
					</Message>
					<div className="sop-actions">
						<Button
							tone="primary"
							icon="convert"
							onClick={() => {
								const content = sourceContent();
								if (mayContainLayout(content)) original(content);
								else importPage(classicPage(content, textWidget()));
							}}
						>
							{wp.i18n.__('Use existing content', 'siteorigin-panels')}
						</Button>
						<Button onClick={() => activate(true)}>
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
				source={isPost ? sourceContent : undefined}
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
								else unsaved?.refresh();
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
	window.jQuery?.(document).trigger('before_panels_setup', [controller]);
	if (root) root.render(<Host />);
	else wp.element.render?.(<Host />, element);
	return controller;
}
function mount(container: HTMLElement, options: Options = {}) {
	const active = mounted.get(container);
	if (active && container.contains(active.el)) return active;
	active?.remove();
	const handle = initialize(container, options);
	mounted.set(container, handle);
	return handle;
}
function discover(node: Element) {
	if (!node.matches(selector)) return;
	const field = sourceField(node);
	if (
		!field ||
		field.name.includes('__i__') ||
		field.name.includes('__number__') ||
		field.name.includes('{{') ||
		node.closest('#widgets-left,#available-widgets,.widget-template')
	)
		return;
	mount(node as HTMLElement);
}

export const api = {
	analysis,
	Builder,
	LayoutField,
	mount,
	events: hub,
	decodeTransfer,
	dialog,
	get: (container: HTMLElement) => mounted.get(container),
	read,
	write,
	asGroup,
	fromBlocks,
};
declare global {
	interface Window {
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
		force?: boolean,
	) {
		return this.each(function () {
			if (force === true) mounted.get(this)?.remove();
			discover(this);
		});
	};
}
registerBlock();
wp.domReady(() => {
	installAnalysis();
	legacyLayoutNotice();
	document.querySelectorAll(selector).forEach(discover);
	const observe = new MutationObserver((changes) => {
		for (const mutation of changes) {
			for (const item of mutation.addedNodes) {
				if (item.nodeType !== 1) continue;
				const node = item as Element;
				discover(node);
				node.querySelectorAll(selector).forEach(discover);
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
	wp.hooks?.doAction('siteorigin.panels.ready', api);
});
