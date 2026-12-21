import {
	layouts,
	fragment,
	missing,
	parts,
	replaceLayouts,
	sections,
	type Fragment,
	type Document as Content,
} from './analysis.ts';
import { blockName, config, post } from './config.ts';
import { eventHub } from './events.ts';
import type { Commands } from './builder.tsx';
import { write, read } from './layout.ts';

type Application = {
	registerPlugin: (name: string, settings: { status: string }) => void;
	registerModification: (
		type: string,
		callback: typeof analysis,
		name: string,
		priority: number,
	) => void;
	refresh: () => void;
};
declare global {
	interface Window {
		YoastSEO?: { app?: Application };
		rankMathEditor?: { refresh?: (field: string) => void };
	}
}

const semantic = new Set(
	'p h1 h2 h3 h4 h5 h6 ul ol li dl dt dd img figure figcaption a strong em i b u s sub sup del ins code pre blockquote cite q caption br table thead tbody tfoot tr th td hr'.split(
		' ',
	),
);
const group = new Set('article aside div main section header footer'.split(' '));

/** Use a detached template. Parsing must never load a resource or run a widget.
 * Keep the words, links and images used for analysis, not scripts or controls. */
export function forAnalysis(markup: string) {
	if (!markup) return '';
	const tree = document.createElement('template');
	tree.innerHTML = markup;
	const walker = document.createTreeWalker(tree.content, NodeFilter.SHOW_COMMENT);
	const comments: Node[] = [];
	while (walker.nextNode()) comments.push(walker.currentNode);
	for (const comment of comments) comment.parentNode?.removeChild(comment);
	tree.content
		.querySelectorAll(
			'iframe,script,style,link,object,video,audio,form,textarea,button,select,noscript,template,svg,[hidden],[aria-hidden="true"],.screen-reader-text',
		)
		.forEach((node) => node.remove());
	for (const node of Array.from(tree.content.querySelectorAll('*'))) {
		const type = node.localName;
		if (!semantic.has(type)) {
			if (group.has(type)) node.append(' ');
			const children = document.createDocumentFragment();
			while (node.firstChild) children.append(node.firstChild);
			node.replaceWith(children);
			continue;
		}
		for (const name of node.getAttributeNames()) {
			if (type === 'img' && name === 'alt') continue;
			if ((type === 'a' && name === 'href') || (type === 'img' && name === 'src')) {
				try {
					const url = new URL(node.getAttribute(name) || '', document.baseURI);
					if (['https:', 'http:', 'tel:', 'mailto:'].includes(url.protocol)) continue;
				} catch {
					// An invalid link still contributes its visible label.
				}
			}
			node.removeAttribute(name);
		}
	}
	return tree.innerHTML.trim();
}

type View = {
	contentPreview: string;
	getData: () => unknown;
	trigger: (event: string, ...args: unknown[]) => unknown;
};
const cache = new Map<string, string>();
let classic: { view: View; preview: string } | undefined;
const blockViews = new Map<string, ReturnType<typeof makeBlockView>>();
let blockOrder: string[] = [];
let source: Content = [];
let generation = 0;
let timer: ReturnType<typeof setTimeout> | undefined;
let inFlight: AbortController | undefined;
let activeYoast: Application | undefined;
const namespace = 'siteorigin-panels/analysis';
const active = Object.values(config.seo || {}).some(Boolean);

function render(item: Fragment) {
	return cache.get(item.key) ?? forAnalysis(item.fallback);
}

/** The incoming string can already contain the work of other integrations. */
export function analysis(markup: string): string {
	if (typeof markup !== 'string') return markup;
	if (classic && active) return classic.preview;
	if (!markup && source.length) return replaceLayouts(source, render);
	return replaceLayouts(parts(markup), render);
}

function attachYoast() {
	const app = window.YoastSEO?.app;
	if (!app?.registerPlugin || !app.registerModification || activeYoast === app) return;
	try {
		app.registerPlugin('SiteOriginSeoCompat', { status: 'ready' });
		app.registerModification('content', analysis, 'SiteOriginSeoCompat', 5);
		activeYoast = app;
	} catch (error) {
		wp.hooks?.doAction('siteorigin.panels.analysisError', error);
	}
}

function refresh() {
	attachYoast();
	for (const update of [
		() => activeYoast?.refresh?.(),
		() => window.rankMathEditor?.refresh?.('content'),
	]) {
		try {
			update();
		} catch (error) {
			wp.hooks?.doAction('siteorigin.panels.analysisError', error);
		}
	}
	wp.hooks?.doAction('siteorigin.panels.analysisUpdated');
}

function makeBlockView(clientId: string, api: React.MutableRefObject<Commands | null>) {
	const events = eventHub();
	const getData = () => api.current?.getData();
	const setData = (value: unknown) => api.current?.setData(value);
	return {
		...events,
		clientId,
		getData,
		setData,
		model: { ...events, getPanelsData: getData, loadPanelsData: setData },
		$: (target: unknown) => window.jQuery?.(target),
		displayAddRowDialog: () => api.current?.addRow(),
		displayAddWidgetDialog: () => api.current?.addWidget(),
		displayLiveEditor: () => api.current?.openLive(),
		displayHistoryDialog: () => api.current?.showHistory(),
		undo: () => api.current?.undo(),
		redo: () => api.current?.redo(),
		contentPreview: '',
		layoutPreview: '',
	};
}

function display(view: View, html: string) {
	if (view.contentPreview === html) return;
	view.contentPreview = html;
	view.trigger('analysis_updated', html);
	// Classic changes are delivered by the host synchronously. AIOSEO also
	// listens for completion of its delayed initial content analysis.
	if (!classic || config.seo?.aioseo)
		view.trigger('content_change', view.getData(), { reason: 'analysis' });
}

function publish() {
	const items = layouts(source);
	if (classic) {
		classic.preview = items.length ? render(items[0]) : '';
		display(classic.view, classic.preview);
	} else if (blockOrder.length) {
		// AIOSEO reads all builder views rather than the serialized document.
		// Give it each portion once, including surrounding native/WB blocks.
		const mixed = config.seo?.aioseo ? sections(source, render) : [];
		const list: View[] = [];
		for (const [index, id] of blockOrder.entries()) {
			const view = blockViews.get(id);
			if (!view) continue;
			const item = items[index];
			view.layoutPreview = item ? render(item) : '';
			const part = mixed[index];
			const html =
				part === undefined
					? view.layoutPreview
					: forAnalysis(window.SiteOriginWidgets?.analysis?.(part) ?? part);
			display(view, html);
			list.push(view);
		}
		if (list.length) window.soPanelsBuilderView = list;
	}
}

let context = 0;
function update(next: Content, postId: number) {
	const current = ++generation;
	source = next;
	clearTimeout(timer);
	inFlight?.abort();
	if (context !== postId) cache.clear();
	context = postId;
	const items = layouts(next);
	for (const item of items)
		if (item.layout && !item.layout.widgets.length) cache.set(item.key, '');
	const keys = new Set(items.map((item) => item.key));
	for (const key of cache.keys()) if (!keys.has(key)) cache.delete(key);
	publish();
	if (!active || !postId) return;
	const batches = missing(next, cache);
	// Conversion to native blocks and clearing a classic layout also need a refresh.
	if (!batches.length) {
		refresh();
		return;
	}
	timer = setTimeout(async () => {
		const request = new AbortController();
		inFlight = request;
		const timeout = setTimeout(() => request.abort(), 30000);
		try {
			for (const batch of batches) {
				const result = await post<{ items: string[] }>(
					'analysis',
					{ postId, layouts: batch.map((item) => item.layout) },
					request.signal,
				);
				if (generation !== current) return;
				if (
					!Array.isArray(result?.items) ||
					result.items.length !== batch.length ||
					result.items.some((item) => typeof item !== 'string')
				)
					throw Error('Invalid analysis response');
				result.items.forEach((html, i) => cache.set(batch[i].key, forAnalysis(html)));
			}
		} catch (error) {
			if (generation === current)
				wp.hooks?.doAction('siteorigin.panels.analysisError', error);
		} finally {
			clearTimeout(timeout);
			if (generation === current) {
				inFlight = undefined;
				publish();
				refresh();
			}
		}
	}, 250);
}

export function blockView(clientId: string, api: React.MutableRefObject<Commands | null>) {
	if (
		!document.body.classList.contains('block-editor-page') ||
		!wp.data.select('core/block-editor')?.getBlock(clientId)
	)
		return;
	const view = makeBlockView(clientId, api);
	blockViews.set(clientId, view);
	queueMicrotask(() => syncBlocks(true));
	return () => {
		blockViews.delete(clientId);
		view.off();
		queueMicrotask(() => syncBlocks(true));
	};
}

let lastContent = '';
let lastTree: unknown;
function syncBlocks(force = false) {
	if (!document.body.classList.contains('block-editor-page')) return;
	const editor = wp.data.select('core/editor');
	const postId = Number(editor?.getCurrentPostId?.());
	if (!postId) return;
	const blocks = wp.data.select('core/block-editor');
	const tree = blocks?.getBlocks?.();
	if (!force && tree === lastTree && context === postId) return;
	lastTree = tree;
	const ids: string[] =
		blocks?.getBlocksByName?.(blockName) ||
		(blocks?.getClientIdsWithDescendants?.() || []).filter(
			(id: string) => blocks.getBlockName(id) === blockName,
		);
	const raw: string = ids.length ? editor?.getEditedPostContent?.() || '' : '';
	if (!raw.includes('wp:siteorigin-panels/layout-block')) {
		if (!lastContent) return;
		lastContent = '';
		blockOrder = [];
		if (Array.isArray(window.soPanelsBuilderView)) delete window.soPanelsBuilderView;
		update([], postId);
		return;
	}
	if (context === postId && raw === lastContent && ids.join() === blockOrder.join()) {
		if (force) publish();
		return;
	}
	lastContent = raw;
	blockOrder = ids;
	update(parts(raw), postId);
}

function syncClassic(container: HTMLElement, view: View) {
	if (!container.hasAttribute('data-so-post')) return;
	const field = container.querySelector<HTMLTextAreaElement>(':scope > textarea');
	if (!field) return;
	let input;
	try {
		input = write(read(field.value));
	} catch {
		return;
	}
	const editing = !field.disabled || Object.keys(input.grids).length > 0;
	const root = container.querySelector<HTMLElement>(':scope > [data-so-root]');
	if (root && !document.getElementById('so-panels-panels')) root.id = 'so-panels-panels';
	root?.classList.toggle('attached-to-editor', editing);
	if (!editing) return;
	classic = { view, preview: '' };
	update([fragment(input)], config.postId);
}

export function installAnalysis() {
	if (!config.postId) return;
	if (active) {
		wp.hooks?.addFilter('rank_math_content', namespace, analysis, 5);
		wp.hooks?.addAction('rank_math_loaded', namespace, () => {
			if (source.length) refresh();
		});
		window.jQuery?.(window).on('YoastSEO:ready.siteorigin-panels', () => {
			attachYoast();
			if (source.length) refresh();
		});
		attachYoast();
	}
	wp.hooks?.addAction('siteorigin.panels.mounted', namespace, syncClassic);
	wp.hooks?.addAction('siteorigin.panels.unmounted', namespace, (host: HTMLElement) => {
		if (!host.hasAttribute('data-so-post')) return;
		classic = undefined;
		update([], config.postId);
	});
	wp.hooks?.addAction('siteorigin.panels.fieldChanged', namespace, (host: HTMLElement) => {
		if (window.soPanelsBuilderView) syncClassic(host, window.soPanelsBuilderView as View);
	});
	wp.hooks?.addAction('siteorigin.widgets.analysisUpdated', namespace, publish);
	if (document.body.classList.contains('block-editor-page')) {
		let scheduled = false;
		wp.data.subscribe(() => {
			if (scheduled) return;
			scheduled = true;
			queueMicrotask(() => {
				scheduled = false;
				syncBlocks();
			});
		}, 'core/block-editor');
		syncBlocks();
	}
}
