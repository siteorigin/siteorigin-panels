import { markers } from './audience.ts';
import { boundary } from './block-order.ts';
import type { LayoutOrder } from './collections.ts';
import { copyOrder } from './copy-order.ts';
import { emptyPane, fields, record, type Data } from './layout.ts';
import { isLayoutClass } from './widget-class.ts';

const layoutBlock = 'siteorigin-panels/layout-block';
const maxLength = 16 * 1024 * 1024;

/** Read the saved key sequence without JavaScript moving numeric keys
 * to the front. Mark property names only, including escaped names. The
 * prefixed object never supplies content or settings to the editor. */
function marked(text: string) {
	if (text.length > maxLength) throw new RangeError();
	const json = text
		.replace(/^\uFEFF/, '')
		.replace(/"(?:[^"\\]|\\.)*"(\s*:)?/g, (token, property) =>
			property ? '"$' + token.slice(1) : token,
		);
	return JSON.parse(json);
}

function keyOrder(doc: unknown, depth = 0): LayoutOrder | undefined {
	if (depth > 32) return;
	for (let i = 0; i < 3 && typeof doc === 'string'; i++) doc = marked(doc);
	if (!record(doc)) return;
	const order: LayoutOrder = {};
	for (const part of ['grids', 'grid_cells', 'widgets'] as const) {
		const list = doc['$' + part];
		if (record(list)) order[part] = Object.keys(list).map((key) => key.slice(1));
	}
	const widgets = doc.$widgets;
	if (record(widgets) || Array.isArray(widgets)) {
		const children: [string, LayoutOrder][] = [];
		for (const [name, widget] of Object.entries(widgets)) {
			if (!record(widget) || emptyPane(widget.$panels_data)) continue;
			const info = widget.$panels_info ?? widget.$info;
			if (!record(info) || typeof info.$class !== 'string' || !isLayoutClass(info.$class))
				continue;
			const child = keyOrder(widget.$panels_data, depth + 1);
			if (child) children.push([Array.isArray(widgets) ? name : name.slice(1), child]);
		}
		if (children.length) order.nested = Object.fromEntries(children);
	}
	if (Object.keys(order).length) return order;
}

/** WordPress supplies raw revision content independently of the current
 * post. Only use the matching occurrence with the exact same settings. */
export function revisionOrder(content: unknown, index: number, attrs: Data) {
	if (typeof content !== 'string' || index < 0 || content.length > maxLength) return;
	for (const part of markers(content)) {
		if (part.name !== layoutBlock || part.closing || index-- !== 0) continue;
		try {
			const saved = JSON.parse(part.header);
			if (
				saved.builder_id !== attrs.builder_id ||
				JSON.stringify(saved.panelsData) !== JSON.stringify(attrs.panelsData)
			)
				return;
			// Core's browser backup may already have passed through JavaScript.
			// Its explicit transport order survives that earlier enumeration.
			return (
				copyOrder(attrs.panelsData, saved.soLayoutOrder) ??
				copyOrder(attrs.panelsData, keyOrder(marked(part.header).$panelsData))
			);
		} catch {
			return;
		}
	}
}

type Revision = { id?: number; content?: string | { raw?: string } };
type Query = ['postType', string, number, Data];
type Core = {
	getCachedResolvers?: () => { getRevisions?: Map<Query, { status?: string }> };
	hasFinishedResolution?: (name: string, args: Query) => boolean;
	getRevisions?: (...args: Query) => Revision[] | undefined;
};

/** A removed block belongs to the older side of a comparison. Consult
 * only the pages of revision history which WordPress already loaded in
 * edit context. No request is made for earlier or missing versions. */
export function comparedContent(core: Core, current: Revision, type: string, selected: unknown) {
	if (!current?.id || !selected) return;
	// For a local browser backup core compares against the saved post.
	if (selected === current.id) {
		return typeof current.content === 'string' ? current.content : current.content?.raw;
	}
	const pages: Query[] = [];
	// Snapshot the arguments before reading selectors. A selector read
	// can re-order the underlying resolver cache.
	core.getCachedResolvers?.()?.getRevisions?.forEach?.((resolution, args) => {
		if (resolution?.status !== 'finished' || !Array.isArray(args)) return;
		const [kind, name, id, query] = args;
		if (
			kind === 'postType' &&
			name === type &&
			id === current.id &&
			query?.context === 'edit' &&
			query.order === 'desc' &&
			query.orderby === 'date' &&
			Number.isInteger(query.page) &&
			Number(query.page) > 0 &&
			Number(query.per_page) > 0
		)
			pages.push(args);
	});
	const cached = (args?: Query) =>
		args && core.hasFinishedResolution?.('getRevisions', args)
			? core.getRevisions?.(...args)
			: undefined;
	for (const args of pages) {
		const records = cached(args);
		const index = records?.findIndex((item) => item.id === selected) ?? -1;
		if (!records || index < 0) continue;
		let previous: Revision | undefined = records[index + 1];
		const query = args[3];
		if (!previous && records.length === query.per_page) {
			// At the oldest entry in the slider core compares against
			// the first record on the next page, if it has been loaded.
			const adjacent = pages.find(
				([, , , next]) =>
					next.page === Number(query.page) + 1 &&
					Object.keys(query).length === Object.keys(next).length &&
					Object.keys(query).every((key) => key === 'page' || query[key] === next[key]),
			);
			previous = cached(adjacent)?.[0];
		}
		if (typeof previous?.content === 'object') return previous.content?.raw;
	}
}

type Blocks = Parameters<typeof boundary>[0] & {
	getClientIdsWithDescendants?: () => string[];
	getBlockAttributes?: (id: string) => Data | undefined;
};
/** The comparison can contain both the removed and the new block. Count
 * each side separately, excluding children controlled by another entity. */
export function revisionIndex(blocks: Blocks, clientId: string, removed: boolean) {
	let index = 0;
	for (const id of blocks.getClientIdsWithDescendants?.() ?? []) {
		if (blocks.getBlockName(id) !== layoutBlock || boundary(blocks, id)) continue;
		if (id === clientId) return index;
		const status = fields(blocks.getBlockAttributes?.(id)?.__revisionDiffStatus).status;
		if (status !== (removed ? 'added' : 'removed')) index++;
	}
	return -1;
}
