import { announce } from './hooks.ts';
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
import { patternContent } from './analysis-patterns.ts';
import {
	entityOrders,
	orderForBlock,
	ownedLayout,
	pageContentRoot,
	publicPattern,
	type LayoutOrders,
} from './block-order.ts';
import { editorView } from './extensions.ts';
import { previewLayout, readStored } from './layout.ts';
import { readOnly } from './supports.ts';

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
			// Using the editor document here makes WebKit start image loads
			// as soon as an image leaves the template, even while detached.
			const children = node.ownerDocument.createDocumentFragment();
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
const blockViews = new Map<string, ReturnType<typeof editorView>>();
const previews = new Map<string, ReturnType<typeof editorView>>();
let blockOrder: string[] = [];
let source: Content = [];
let patterns: ReturnType<typeof patternContent>;
let orders: LayoutOrders | undefined;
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
	const expanded = patterns?.expand(markup) ?? markup;
	if (patterns && expanded === patterns.body) return replaceLayouts(source, render);
	return replaceLayouts(
		parts(
			expanded,
			orders ?? config.layoutOrders,
			expanded === markup ? undefined : patterns?.positions,
		),
		render,
	);
}

function attachYoast() {
	const app = window.YoastSEO?.app;
	if (!app?.registerPlugin || !app.registerModification || activeYoast === app) return;
	try {
		app.registerPlugin('SiteOriginSeoCompat', { status: 'ready' });
		app.registerModification('content', analysis, 'SiteOriginSeoCompat', 5);
		activeYoast = app;
	} catch (error) {
		announce('analysisError', error);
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
			announce('analysisError', error);
		}
	}
	announce('analysisUpdated');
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

function detach(view: ReturnType<typeof editorView>) {
	view.contentPreview = '';
	view.layoutPreview = '';
	view.off();
}

/** Gutenberg unmounts unselected hidden blocks, including the children of
 * a hidden Group. Keep one analysis slot in document order without binding
 * editing commands or retaining the previous rendered content. A viewport
 * preference can also unmount a block whose text is still public. */
function viewForAnalysis(id: string) {
	const mounted = blockViews.get(id);
	if (mounted) return mounted;
	const cached = previews.get(id);
	if (cached) return cached;
	// Leave an ordinary block's initial mount to its real editor. In
	// particular, do not announce an inert view to extensions on first load.
	const blocks = wp.data.select('core/block-editor');
	const controlled = [id, ...(blocks.getBlockParents?.(id) ?? [])].some((key) => {
		const flag = blocks.getBlockAttributes?.(key)?.metadata?.blockVisibility;
		return flag === false || Object.values(flag?.viewport ?? {}).includes(false);
	});
	if (!controlled) return;
	const view = editorView(id, { current: null }, { ...readOnly }, config.builderType);
	previews.set(id, view);
	return view;
}

function publish() {
	const items = layouts(source);
	if (previews.size) {
		const current = new Set(blockOrder);
		for (const [id, view] of previews) {
			if (current.has(id) && !blockViews.has(id)) continue;
			detach(view);
			previews.delete(id);
		}
	}
	if (classic) {
		classic.preview = items.length ? render(items[0]) : '';
		display(classic.view, classic.preview);
	} else if (blockOrder.length) {
		// AIOSEO reads all builder views rather than the serialized document.
		// Give it each portion once, including surrounding native/WB blocks.
		const mixed = config.seo?.aioseo ? sections(source, render) : [];
		const list: View[] = [];
		for (const [index, id] of blockOrder.entries()) {
			const view = viewForAnalysis(id);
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
		else if (Array.isArray(window.soPanelsBuilderView)) delete window.soPanelsBuilderView;
	} else if (Array.isArray(window.soPanelsBuilderView)) delete window.soPanelsBuilderView;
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
		if (item.layout && !Object.keys(item.layout.widgets).length) cache.set(item.key, '');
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
			if (generation === current) announce('analysisError', error);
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

export function blockView(clientId: string, view: ReturnType<typeof editorView>) {
	if (
		!document.body.classList.contains('block-editor-page') ||
		!wp.data.select('core/block-editor')?.getBlock(clientId)
	)
		return;
	blockViews.set(clientId, view);
	queueMicrotask(() => syncBlocks(true));
	return () => {
		if (blockViews.get(clientId) === view) blockViews.delete(clientId);
		detach(view);
		queueMicrotask(() => syncBlocks(true));
	};
}

let lastContent = '';
let lastTree: unknown;
// Editing a neighbouring paragraph should not serialize every unchanged
// pattern again. WordPress replaces the list on a controlled block edit.
const serializedPatterns = new WeakMap<object, string>();

function clearBlocks(postId: number) {
	patterns = undefined;
	orders = undefined;
	if (!lastContent) return;
	lastContent = '';
	lastTree = undefined;
	blockOrder = [];
	update([], postId);
}
function syncBlocks(force = false) {
	if (!document.body.classList.contains('block-editor-page')) return;
	const editor = wp.data.select('core/editor');
	const postId = Number(editor?.getCurrentPostId?.());
	if (!postId || postId !== config.postId) return clearBlocks(0);
	const blocks = wp.data.select('core/block-editor');
	const locked = editor.getRenderingMode?.() === 'template-locked';
	const root = locked && blocks ? pageContentRoot(blocks) : undefined;
	if (locked && !root) return clearBlocks(postId);
	const tree = blocks?.getBlocks?.(root);
	const nextOrders = entityOrders(editor, config);
	if (
		!force &&
		tree === lastTree &&
		context === postId &&
		orders === nextOrders &&
		(!patterns || patterns.current())
	)
		return;
	lastTree = tree;
	const all: string[] =
		blocks?.getBlocksByName?.(blockName) ||
		(blocks?.getClientIdsWithDescendants?.() || []).filter(
			(id: string) => blocks.getBlockName(id) === blockName,
		);
	const raw: string = all.length ? editor?.getEditedPostContent?.() || '' : '';
	// Even a pattern two levels above a Layout can restrict the
	// document. Find its owner from the loaded block tree, not raw text
	// supplied by an analysis plugin. Ordinary posts skip this scan.
	let owners: Set<number> | undefined;
	const preview = patternContent(
		raw,
		tree || [],
		(id) => blocks.getBlocks(id),
		(items) => {
			const previous = serializedPatterns.get(items);
			if (previous !== undefined) return previous;
			const html = wp.blocks.serialize(items);
			serializedPatterns.set(items, html);
			return html;
		},
		blocks?.getSettings?.()?.__experimentalBlockBindingsSupportedAttributes,
		(id) => orderForBlock(undefined, blocks, id, undefined, wp.data.select('core')),
		(ref) => {
			if (!owners) {
				owners = new Set();
				for (const id of all) {
					for (const parent of blocks.getBlockParents(id)) {
						if (blocks.getBlockName(parent) !== 'core/block') continue;
						const owner = blocks.getBlockAttributes(parent)?.ref;
						if (typeof owner === 'number') owners.add(owner);
					}
				}
			}
			return publicPattern(wp.data.select('core'), ref, owners.has(ref));
		},
	);
	const body = preview?.body ?? raw;
	if (!preview?.withheld && !body.includes('wp:siteorigin-panels/layout-block'))
		return clearBlocks(postId);
	const ids = preview?.ids ?? all.filter((id) => ownedLayout(blocks, id, root));
	const previous = patterns?.body ?? lastContent;
	const priorPositions = patterns?.positions;
	patterns = preview;
	if (
		context === postId &&
		raw === lastContent &&
		body === previous &&
		orders === nextOrders &&
		priorPositions?.length === preview?.positions.length &&
		!preview?.positions.some((position, index) => position !== priorPositions?.[index]) &&
		ids.join() === blockOrder.join()
	) {
		if (force) publish();
		return;
	}
	lastContent = raw;
	blockOrder = ids;
	orders = nextOrders;
	update(parts(body, orders, patterns?.positions), postId);
}

function syncClassic(container: HTMLElement, view: View) {
	if (!container.hasAttribute('data-so-post')) return;
	const field = container.querySelector<HTMLTextAreaElement>(':scope > textarea');
	if (!field) return;
	let input;
	try {
		input = previewLayout(readStored(field.value, container.dataset.soOrder));
	} catch {
		return;
	}
	const editing = !field.disabled || Object.keys(input.grids).length > 0;
	const root = container.querySelector<HTMLElement>(':scope > [data-so-root]');
	if (root && !document.getElementById('so-panels-panels')) root.id = 'so-panels-panels';
	root?.classList.toggle('attached-to-editor', editing);
	if (!editing) {
		// Undoing a first import gives WordPress its own text back.
		if (classic?.view === view) {
			display(view, '');
			classic = undefined;
			update([], config.postId);
		}
		return;
	}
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
		function schedule() {
			if (scheduled) return;
			scheduled = true;
			queueMicrotask(() => {
				scheduled = false;
				syncBlocks();
			});
		}
		wp.data.subscribe(schedule, 'core/block-editor');
		// A delayed entity response can arrive without a block change.
		wp.data.subscribe(() => {
			if (patterns?.observed) schedule();
		}, 'core');
		syncBlocks();
	}
}
