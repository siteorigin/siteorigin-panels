import { matchesOrder, type LayoutOrder } from './collections.ts';
import { decode, record, type Data } from './layout.ts';

export type LayoutOrders = ({ builderId?: string; order: LayoutOrder } | null)[];
type Owner = {
	getCurrentPost?: () => { siteoriginLayoutOrders?: LayoutOrders } | undefined;
	getCurrentPostId?: () => string | number | undefined;
};
type Store = {
	getClientIdsWithDescendants?: () => string[];
	getBlockParents?: (id: string) => string[];
	areInnerBlocksControlled?: (id: string) => boolean;
	getBlockName: (id: string) => string;
	getBlock: (id: string) => { attributes: Data } | null;
};

/** The Site Editor can switch between entities without a page load. The
 * original PHP settings are valid only for the post that supplied them. */
export function entityOrders(
	editor: Owner | undefined,
	initial: { postId: number; layoutOrders?: LayoutOrders },
) {
	const orders = editor?.getCurrentPost?.()?.siteoriginLayoutOrders;
	if (Array.isArray(orders)) return orders;
	const current = editor?.getCurrentPostId?.();
	if (current != null && String(current) !== String(initial.postId)) return;
	return initial.layoutOrders;
}

/** Descendants of a synced pattern or template part are rendered beside
 * the page but their source and occurrence numbers belong to another file. */
export function ownedLayout(
	store: Pick<Store, 'getBlockParents' | 'getBlockName' | 'areInnerBlocksControlled'>,
	id: string,
) {
	return !(store.getBlockParents?.(id) || []).some(
		(parent) =>
			store.areInnerBlocksControlled?.(parent) ||
			['core/block', 'core/template-part', 'core/post-content', 'core/widget-area'].includes(
				store.getBlockName(parent),
			),
	);
}

function matches(data: Data, order: LayoutOrder) {
	for (const part of ['grids', 'grid_cells', 'widgets'] as const) {
		const expected = order[part];
		if (!expected) continue;
		const source = data[part];
		if (!record(source) || !matchesOrder(source, expected)) return false;
	}
	if (order.nested) {
		const widgets = data.widgets;
		return (
			!!widgets &&
			typeof widgets === 'object' &&
			Object.keys(order.nested).every((key) =>
				Object.prototype.hasOwnProperty.call(widgets, key),
			)
		);
	}
	return true;
}

// Gutenberg can duplicate an anonymous block by sharing the immutable data
// object with the original until the first edit. Retain that exact match.
const known = new WeakMap<LayoutOrders, WeakMap<Data, LayoutOrder>>();

/** The host supplies the PHP key order. A stable ID or the occurrence in
 * the original post resolves most records. After a move or duplicate, a
 * unique set of collection keys can still identify an anonymous source. */
export function orderForRecord(
	entries: LayoutOrders | undefined,
	ordinal: number,
	builder: unknown,
	value: unknown,
) {
	if (!entries?.length) return;
	let data: unknown;
	try {
		data = decode(value);
	} catch {
		return;
	}
	const cache = known.get(entries) || new WeakMap<Data, LayoutOrder>();
	if (record(data) && cache.has(data)) return cache.get(data);
	const choices = entries.filter(
		(entry) =>
			entry &&
			(!entry.builderId || entry.builderId === builder) &&
			(!record(data) || matches(data, entry.order)),
	);
	const named = choices.filter((entry) => !!builder && entry?.builderId === builder);
	const current = entries[ordinal];
	const choice =
		named.length === 1
			? named[0]
			: current && choices.includes(current)
				? current
				: record(data) && choices.length === 1
					? choices[0]
					: undefined;
	if (choice && record(data)) {
		cache.set(data, choice.order);
		known.set(entries, cache);
	}
	return choice?.order;
}

export function orderForBlock(
	entries: LayoutOrders | undefined,
	store: Store,
	id: string,
	builder?: unknown,
) {
	if (!entries?.length || !ownedLayout(store, id)) return;
	const attributes = store.getBlock(id)?.attributes;
	const ids = store.getClientIdsWithDescendants?.() || [];
	const ordinal = ids
		.filter(
			(key) =>
				store.getBlockName(key) === 'siteorigin-panels/layout-block' &&
				ownedLayout(store, key),
		)
		.indexOf(id);
	return orderForRecord(
		entries,
		ordinal,
		builder || attributes?.builder_id,
		attributes?.panelsData,
	);
}
