import { markers } from './audience.ts';
import type { LayoutOrders } from './block-order.ts';
import { matchesOrder, type LayoutOrder } from './collections.ts';
import {
	decode,
	detached,
	emptyPane,
	encodedLike,
	portable,
	readStored,
	record,
	type Data,
} from './layout.ts';
import { isLayoutClass } from './widget-class.ts';

const owns = (value: object, key: string) => Object.prototype.hasOwnProperty.call(value, key);
const parts = ['grids', 'grid_cells', 'widgets'] as const;
const fields = new Set<string>([...parts, 'nested']);
const unsafe = new Set(['__proto__', 'constructor', 'prototype']);

function dictionary(value: unknown): value is Data {
	if (!record(value)) return false;
	const proto = Object.getPrototypeOf(value);
	return proto === null || Object.getPrototypeOf(proto) === null;
}

/** A clipboard can come from another site. Accept positions only for a
 * complete set of actual own keys, including every nested Layout map. */
function complete(raw: unknown, order: unknown, depth: number): boolean {
	if (depth > 32) return false;
	const data = decode(raw);
	if (!dictionary(data)) return false;
	const hint = order === undefined ? {} : order;
	if (!dictionary(hint)) return false;
	const keys = Object.keys(hint);
	if (order !== undefined && (!keys.length || keys.some((key) => !fields.has(key)))) return false;
	for (const part of parts) {
		const items = owns(data, part) ? data[part] : part === 'widgets' ? [] : null;
		if (Array.isArray(items)) {
			if (owns(hint, part)) return false;
			continue;
		}
		if (!dictionary(items) || !owns(hint, part)) return false;
		const names = hint[part];
		if (
			!Array.isArray(names) ||
			!names.length ||
			Object.keys(names).length !== names.length ||
			Object.keys(names).some((key, i) => key !== String(i)) ||
			!matchesOrder(items, names) ||
			names.some((name) => unsafe.has(name))
		)
			return false;
	}
	const nested = owns(hint, 'nested') ? hint.nested : undefined;
	if (nested !== undefined && (!dictionary(nested) || !Object.keys(nested).length)) return false;
	let matched = 0;
	for (const [id, widget] of Object.entries(
		owns(data, 'widgets') ? (data.widgets as object) : {},
	)) {
		if (!dictionary(widget)) return false;
		if (!owns(widget, 'panels_data') || emptyPane(widget.panels_data)) continue;
		const field = owns(widget, 'panels_info') ? 'panels_info' : 'info';
		const info = widget[field];
		if (!owns(widget, field) || !dictionary(info) || !owns(info, 'class')) return false;
		if (typeof info.class !== 'string' || !isLayoutClass(info.class)) continue;
		const child = nested && owns(nested, id) ? nested[id] : undefined;
		if (child !== undefined) matched++;
		if (!complete(widget.panels_data, child, depth + 1)) return false;
	}
	return !nested || matched === Object.keys(nested).length;
}

export function selfContained(data: unknown) {
	try {
		return complete(data, undefined, 0);
	} catch {
		return false;
	}
}

export function copyOrder(data: unknown, hint: unknown): LayoutOrder | undefined {
	try {
		if (record(hint) && complete(data, hint, 0)) return detached(hint) as LayoutOrder;
	} catch {
		// Keep malformed layouts available for review in the editor.
	}
}

type Source = { content?: string | { raw?: string }; siteoriginLayoutOrders?: LayoutOrders };
export function menuSource(initial: {
	postId: number;
	layoutOrders?: LayoutOrders;
}): Source | undefined {
	const editor = wp.data.select('core/editor');
	const post = editor?.getCurrentPost?.();
	if (post?.id || !initial.layoutOrders?.length || !initial.postId) return post;
	// In 6.6 the block parser initializes from the preloaded post type
	// record before the editor store knows which post is open.
	const type =
		editor?.getCurrentPostType?.() || (window as Window & { typenow?: string }).typenow;
	if (type) return wp.data.select('core')?.getRawEntityRecord?.('postType', type, initial.postId);
}

/** During a Code editor change core parses the current text before
 * returning to visual mode. The saved post still has the previous values. */
export function codeEdits(): Source | undefined {
	const editor = wp.data.select('core/editor');
	const mode = editor?.getEditorMode?.() ?? wp.data.select('core/edit-post')?.getEditorMode?.();
	if (mode !== 'text') return;
	const changes = editor?.getPostEdits?.();
	if (typeof changes?.content === 'string') return changes;
}

const sources = new WeakMap<
	Source,
	{
		entries: LayoutOrders;
		verified: LayoutOrders;
		known: Map<string, LayoutOrder | null>;
	}
>();
const signature = (attrs: Data) => JSON.stringify([attrs.builder_id, attrs.panelsData]);

/** The parser does not know the client ID or occurrence number yet. Match
 * a saved source by its full settings. Never guess between two identical
 * settings objects with conflicting original orders. */
function index(source: Source, entries: LayoutOrders) {
	const previousIndex = sources.get(source);
	if (previousIndex?.entries === entries) return previousIndex;
	const text = typeof source.content === 'string' ? source.content : source.content?.raw;
	const known = new Map<string, LayoutOrder | null>();
	const verified: LayoutOrders = entries.map(() => null);
	const result = { entries, known, verified };
	if (!text) return result;
	let position = 0;
	for (const part of markers(text)) {
		if (part.name !== 'siteorigin-panels/layout-block' || part.closing) continue;
		const entry = entries[position++];
		if (!entry) continue;
		let attrs: unknown;
		try {
			attrs = JSON.parse(part.header);
		} catch {
			// Unfinished code in one block cannot establish an assignment.
			continue;
		}
		if (
			!record(attrs) ||
			attrs.builder_id !== entry.builderId ||
			!copyOrder(attrs.panelsData, entry.order)
		)
			continue;
		verified[position - 1] = entry;
		const key = signature(attrs);
		const previous = known.get(key);
		const conflict =
			previous !== undefined && JSON.stringify(previous) !== JSON.stringify(entry.order);
		known.set(key, conflict ? null : entry.order);
	}
	if (position !== entries.length) {
		known.clear();
		verified.fill(null);
	}
	sources.set(source, result);
	return result;
}

/** Core's block options menu serializes attributes directly, bypassing
 * clipboard events. Carry only the original key order with that markup.
 * The saved source keeps its maps. A new editor needs independent lists. */
export function menuAttributes(
	attributes: Data,
	source?: Source,
	edits?: () => Source | undefined,
) {
	const entries = source?.siteoriginLayoutOrders;
	const carried = owns(attributes, 'soLayoutOrder') && attributes.soLayoutOrder !== undefined;
	if (!carried && !entries?.length) return attributes;
	const { soLayoutOrder, ...original } = attributes;
	try {
		const data = attributes.panelsData;
		const hint = carried && copyOrder(data, soLayoutOrder);
		if (source && entries?.length) {
			const { known, verified } = index(source, entries);
			const key = signature(attributes);
			let order = known.get(key);
			// A changed title no longer matches the saved settings. Keep the
			// map only if core is parsing that exact edit, in the same slot
			// with a complete key assignment verified against the saved post.
			if (order === undefined && hint && known.size) {
				const draft = edits?.();
				if (draft) order = index(draft, verified).known.get(key);
			}
			const match = copyOrder(data, order);
			if (match && (!hint || JSON.stringify(hint) === JSON.stringify(match)))
				return { ...original, soLayoutOrder: match };
		}
		if (hint) {
			const page = readStored(data, hint, false);
			return { ...original, panelsData: encodedLike(data, portable(page)) };
		}
	} catch {
		// This filter must never block WordPress parsing the remaining post.
	}
	return carried ? original : attributes;
}
