import { matchesOrder, type LayoutOrder } from './collections.ts';
import { decode, record, type Data } from './layout.ts';

export type LayoutOrders = ({ builderId?: string; order: LayoutOrder } | null)[];
type Owner = {
	getCurrentPost?: () => Entity | undefined;
	getCurrentPostId?: () => string | number | undefined;
	getCurrentPostType?: () => string | undefined;
	getRenderingMode?: () => string;
	getCurrentTemplateId?: () => string | undefined;
};
type Store = {
	getClientIdsWithDescendants?: () => string[];
	getBlockParents?: (id: string) => string[];
	areInnerBlocksControlled?: (id: string) => boolean;
	getBlockName: (id: string) => string;
	getBlockAttributes?: (id: string) => Data | null;
	getBlock: (id: string) => { attributes: Data } | null;
};
type Entity = {
	id?: string | number;
	siteoriginLayoutOrders?: LayoutOrders;
	siteoriginCanDetachLayout?: boolean;
	siteoriginPatternPublic?: boolean;
	siteoriginCanDetachWidgets?: boolean;
	status?: string;
	password?: string;
};
type EntityKey = ['postType', string, string | number];
type Entities = {
	getCurrentTheme?: () => { stylesheet?: string } | undefined;
	hasEntityRecord?: (...key: EntityKey) => boolean;
	getEditedEntityRecord?: (...key: EntityKey) => Entity | undefined;
	getEntityRecordEdits?: (...key: EntityKey) => Entity | undefined;
	hasFinishedResolution?: (selector: string, args: unknown[]) => boolean;
	getEntityRecord?: (...args: [...EntityKey, { context: 'view' }?]) => Entity | undefined;
};
type Context = { postId?: string | number; postType?: string };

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

/** In the locked view a template owns the root canvas. The page's own
 * blocks remain behind a Post Content boundary, even if the two layouts
 * have matching IDs, widget keys and positions. Keep entityOrders on the
 * post for analysis, which consumes only the page's serialized content. */
export function canvasOrders(
	editor: Owner | undefined,
	initial: Parameters<typeof entityOrders>[1],
	core: Entities | undefined,
) {
	if (editor?.getRenderingMode?.() !== 'template-locked') return entityOrders(editor, initial);
	const template = editor.getCurrentTemplateId?.();
	if (core && typeof template === 'string' && template)
		return ordersIn(loadedRecord(core, ['postType', 'wp_template', template]));
}

/** Descendants of a synced pattern or template part are rendered beside
 * the page but their source and occurrence numbers belong to another file. */
export function boundary(
	store: Pick<Store, 'getBlockParents' | 'getBlockName' | 'areInnerBlocksControlled'>,
	id: string,
) {
	const parents = store.getBlockParents?.(id) || [];
	for (let index = parents.length - 1; index >= 0; index--) {
		const parent = parents[index];
		if (
			store.areInnerBlocksControlled?.(parent) ||
			['core/block', 'core/template-part', 'core/post-content', 'core/widget-area'].includes(
				store.getBlockName(parent),
			)
		)
			return parent;
	}
}
export function ownedLayout(store: Parameters<typeof boundary>[0], id: string, owner?: string) {
	return boundary(store, id) === owner;
}

/** A locked canvas also contains template parts, queries, and sometimes a
 * second copy of the same pattern. Only the page's Post Content list
 * corresponds to the serialized document given to SEO integrations. */
export function pageContentRoot(
	store: Parameters<typeof boundary>[0] & {
		getBlocksByName?: (name: string) => string[];
		getClientIdsWithDescendants?: () => string[];
	},
) {
	const ids =
		store.getBlocksByName?.('core/post-content') ??
		store
			.getClientIdsWithDescendants?.()
			.filter((id) => store.getBlockName(id) === 'core/post-content');
	return ids?.find(
		(id) =>
			ownedLayout(store, id) &&
			!store
				.getBlockParents?.(id)
				.some((parent) =>
					['core/query', 'core/post-template'].includes(store.getBlockName(parent)),
				),
	);
}

/** Read only records WordPress has already loaded to display this entity.
 * A reusable block is generally read with view context, whereas a template
 * part is normally available as an editable record. Never issue a request
 * for an edit context or inherit the enclosing page's collection order. */
function referenceKey(
	name: string,
	attrs: Data | null | undefined,
	core: Entities,
	context?: Context,
): EntityKey | undefined {
	switch (name) {
		case 'core/block':
			if (typeof attrs?.ref !== 'number' || !attrs.ref) return;
			return ['postType', 'wp_block', attrs.ref];
		case 'core/template-part': {
			if (!attrs?.slug || typeof attrs.slug !== 'string') return;
			// An unsaved part can have just a slug. Use the already resolved
			// active theme, as WordPress does when it renders that reference.
			let theme = attrs.theme;
			if (theme === undefined && core.hasFinishedResolution?.('getCurrentTheme', []))
				theme = core.getCurrentTheme?.()?.stylesheet;
			if (!theme || typeof theme !== 'string') return;
			return ['postType', 'wp_template_part', theme + '//' + attrs.slug];
		}
		case 'core/post-content':
			if (!context?.postType || !context.postId) return;
			return ['postType', context.postType, context.postId];
		default:
			return;
	}
}

function ordersIn(record: Entity | undefined) {
	const orders = record?.siteoriginLayoutOrders;
	if (Array.isArray(orders)) return orders;
}

function editedRecord(core: Entities, key: EntityKey) {
	// Before hasEntityRecord, the resolver still tracked template parts
	// loaded by the parent edit component. Never initiate that lookup here.
	const loaded =
		core.hasEntityRecord?.(...key) ??
		core.hasFinishedResolution?.('getEditedEntityRecord', key);
	return loaded ? core.getEditedEntityRecord?.(...key) : undefined;
}

function resolvedRecord(core: Entities, key: EntityKey) {
	const view = [...key, { context: 'view' }] as [...EntityKey, { context: 'view' }];
	if (core.hasFinishedResolution?.('getEntityRecord', view))
		return core.getEntityRecord?.(...view);
	// Older reusable blocks call the same selector without a context object.
	if (!core.hasEntityRecord && core.hasFinishedResolution?.('getEntityRecord', key))
		return core.getEntityRecord?.(...key);
}

function loadedRecord(core: Entities, key: EntityKey) {
	const current = editedRecord(core, key);
	if (ordersIn(current) || current?.siteoriginCanDetachLayout !== undefined) return current;
	return resolvedRecord(core, key) ?? current;
}

function restrictedSource(entry: Entity | undefined) {
	return !!(
		(entry?.status && entry.status !== 'publish') ||
		entry?.password ||
		entry?.siteoriginPatternPublic === false ||
		entry?.siteoriginCanDetachWidgets === false
	);
}

/** A change of status or password is pending immediately, even before
 * the editor has received its first editable copy of a synced pattern.
 * Local changes may veto a copy, never authorize one on their own. */
function sourceRecords(core: Entities, key: EntityKey) {
	if (restrictedSource(core.getEntityRecordEdits?.(...key))) return;
	const current = editedRecord(core, key);
	const view = resolvedRecord(core, key);
	if (restrictedSource(current) || restrictedSource(view)) return;
	return [current, view] as const;
}

/** A file-backed part may have no database status. For a synced
 * pattern, require confirmation from the server as well. */
export function detachableSource(name: string, attrs: Data, core: Entities) {
	const key = referenceKey(name, attrs, core);
	if (!key) return;
	const records = sourceRecords(core, key);
	if (!records) return;
	if (name === 'core/block') {
		if (records.some((entry) => entry?.siteoriginCanDetachLayout === false)) return;
		if (
			!records.some(
				(entry) => entry?.siteoriginCanDetachLayout === true && entry.status === 'publish',
			)
		)
			return;
	}
	return { orders: ordersIn(records[0]) ?? ordersIn(records[1]) };
}

/** The SEO provider gets public text. Honor a restriction in either the
 * loaded or the edited record, even when the other copy predates it.
 * A public parent can contain a protected reference, so its Detach
 * decision does not determine whether to analyze its other children. */
export function publicPattern(
	core: Entities,
	ref: number,
	containsLayout: boolean,
	source?: Entity,
) {
	const records = sourceRecords(core, ['postType', 'wp_block', ref]);
	if (!records || restrictedSource(source)) return false;
	let published = source?.status === 'publish';
	let approved = !containsLayout || source?.siteoriginPatternPublic === true;
	for (const entry of records) {
		if (!entry) continue;
		if (entry.status === 'publish') published = true;
		if (entry.siteoriginPatternPublic === true) approved = true;
	}
	return published && approved;
}

/** Page Builder copies carry the selected layout, not its surrounding
 * pattern record. The Site Editor also opens a pattern as its own root,
 * without an enclosing core/block carrying the reference ID. */
export function leavesPatternRule(
	editor: Owner | undefined,
	core: Entities,
	blocks: Pick<Store, 'getBlockParents' | 'getBlockAttributes' | 'getBlockName'>,
	id: string,
) {
	if (editor?.getCurrentPostType?.() === 'wp_block') {
		const ref = Number(editor.getCurrentPostId?.());
		const source = editor.getCurrentPost?.();
		if (
			!Number.isSafeInteger(ref) ||
			ref <= 0 ||
			(source?.id !== undefined && Number(source.id) !== ref) ||
			!publicPattern(core, ref, true, source)
		)
			return true;
	}
	for (const parent of blocks.getBlockParents?.(id) ?? []) {
		if (blocks.getBlockName(parent) !== 'core/block') continue;
		const ref = blocks.getBlockAttributes?.(parent)?.ref;
		if (typeof ref !== 'number' || !publicPattern(core, ref, true)) return true;
	}
	return false;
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
// object with the original until the first edit. Retain that match within
// the same builder. Two named blocks can also share one settings object.
type OrdersByBuilder = Map<string, LayoutOrder>;
const known = new WeakMap<LayoutOrders, WeakMap<Data, OrdersByBuilder>>();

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
	const cache = known.get(entries) || new WeakMap<Data, OrdersByBuilder>();
	const key = typeof builder === 'string' ? builder : '';
	const previous = record(data) ? cache.get(data) : undefined;
	if (previous?.has(key)) return previous.get(key);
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
		cache.set(data, (previous ?? new Map()).set(key, choice.order));
		known.set(entries, cache);
	}
	return choice?.order;
}

export function orderForBlock(
	entries: LayoutOrders | undefined,
	store: Store,
	id: string,
	builder?: unknown,
	core?: Entities,
	context?: Context,
) {
	const root = boundary(store, id);
	if (root) {
		const attrs = store.getBlockAttributes?.(root) ?? store.getBlock(root)?.attributes;
		const key = core && referenceKey(store.getBlockName(root), attrs, core, context);
		entries = core && key && ordersIn(loadedRecord(core, key));
	}
	if (!entries?.length) return;
	const attributes = store.getBlockAttributes?.(id) ?? store.getBlock(id)?.attributes;
	const ids = store.getClientIdsWithDescendants?.() || [];
	const ordinal = ids
		.filter(
			(key) =>
				store.getBlockName(key) === 'siteorigin-panels/layout-block' &&
				boundary(store, key) === root,
		)
		.indexOf(id);
	return orderForRecord(
		entries,
		ordinal,
		builder || attributes?.builder_id,
		attributes?.panelsData,
	);
}
