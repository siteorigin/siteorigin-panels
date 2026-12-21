import { readStored, previewLayout, type Layout } from './layout.ts';
import { containsAudience, markers, restrictedHeader } from './audience.ts';
import { orderForRecord, type LayoutOrders } from './block-order.ts';
import type { LayoutOrder } from './collections.ts';

export type Fragment = { key: string; layout?: Layout; fallback: string };
export type Document = (string | Fragment)[];

export function fragment(data: unknown, fallback = '', order?: unknown): Fragment {
	// A saved preview can predate a new visibility rule. Let the server
	// project just the public rows, columns and widgets in that case.
	if (fallback && (containsAudience(data) || containsAudience(fallback))) fallback = '';
	try {
		const layout = previewLayout(readStored(data, order, false));
		return { key: JSON.stringify(layout), layout, fallback };
	} catch {
		// An older or unavailable widget can still have ordinary saved markup.
		return { key: '', fallback };
	}
}

const layoutName = 'siteorigin-panels/layout-block';
function decode(
	text: string,
	fallback: string,
	orders: LayoutOrders | undefined,
	position: number | LayoutOrder,
) {
	try {
		const fields = JSON.parse(text || '{}');
		return fragment(
			fields?.panelsData,
			fallback.trim()
				? fallback
				: typeof fields?.contentPreview === 'string'
					? fields.contentPreview
					: '',
			typeof position === 'number'
				? orderForRecord(orders, position, fields?.builder_id, fields?.panelsData)
				: position,
		);
	} catch {
		return fragment(null, fallback);
	}
}

/**
 * Other SEO providers may rely on the exact block comments they receive.
 * Splice just complete Layout blocks out of that string. A layout can be
 * self-closing, have portable HTML, or be nested in another block.
 */
export function parts(
	source: string,
	orders?: LayoutOrders,
	positions?: (number | LayoutOrder)[],
): Document {
	if (!source.includes('wp:siteorigin-panels/layout-block')) return [source];
	const result: Document = [];
	let start = 0;
	let depth = 0;
	let opening = 0;
	let body = 0;
	let header = '';
	let ordinal = 0;
	function item(attributes: string, fallback: string) {
		// The host post numbers only the blocks it owns. A synced pattern
		// can repeat the same builder ID with an unrelated collection order.
		const index = positions?.[ordinal] ?? ordinal;
		ordinal++;
		return decode(attributes, fallback, index === -1 ? undefined : orders, index);
	}
	let hidden: { start: number; depth: number; layouts: number } | undefined;
	function endHidden(end: number) {
		if (hidden?.layouts) {
			result.push(source.slice(start, hidden.start));
			// AIOSEO indexes builder views by their original positions. Keep
			// a slot per hidden layout, without its data or a cached fallback.
			for (let i = 0; i < hidden.layouts; i++) result.push({ key: '', fallback: '' });
			ordinal += hidden.layouts;
			start = end;
		}
		hidden = undefined;
		depth = 0;
	}
	for (const entry of markers(source)) {
		const { start: left, end: cursor, closing, single } = entry;
		const layout = entry.name === layoutName;
		if (!hidden && !depth && !closing && (layout || !single) && restrictedHeader(entry.header))
			hidden = { start: left, depth: 0, layouts: 0 };
		if (hidden) {
			if (layout) {
				if (!closing && !depth) hidden.layouts++;
				if (!single) depth = Math.max(0, depth + (closing ? -1 : 1));
			}
			if (!single) hidden.depth += closing ? -1 : 1;
			if (!hidden.depth) endHidden(cursor);
			continue;
		}
		if (!layout) continue;
		if (closing) {
			if (!depth || --depth) continue;
			result.push(source.slice(start, opening), item(header, source.slice(body, left)));
			start = cursor;
		} else if (single) {
			if (depth) continue;
			result.push(source.slice(start, left), item(entry.header, ''));
			start = cursor;
		} else if (!depth++) {
			opening = left;
			body = cursor;
			header = entry.header;
		}
	}
	if (hidden) endHidden(source.length);
	result.push(source.slice(start));
	return result;
}

export function layouts(doc: Document): Fragment[] {
	return doc.filter((item): item is Fragment => typeof item !== 'string');
}

export function replaceLayouts(doc: Document, render: (entry: Fragment) => string): string {
	return doc.map((item) => (typeof item === 'string' ? item : render(item))).join('');
}

// AIOSEO reads the public list of builder views in order. Include neighbouring
// native blocks once, even when a page has several SiteOrigin layouts.
export function sections(doc: Document, render: (item: Fragment) => string): string[] {
	let lead = '';
	const result: string[] = [];
	for (const item of doc) {
		if (typeof item === 'string') lead += item;
		else {
			result.push(lead + render(item));
			lead = '';
		}
	}
	if (result.length) result[result.length - 1] += lead;
	return result;
}

/** Deduplicate repeated layouts and respect the server batch size. */
export function missing(doc: Document, cache: ReadonlyMap<string, string>): Fragment[][] {
	const keys = new Set<string>();
	const output: Fragment[][] = [];
	let batch: Fragment[] = [];
	for (const item of layouts(doc)) {
		if (!item.layout || keys.has(item.key) || cache.has(item.key)) continue;
		keys.add(item.key);
		if (!batch.length) output.push(batch);
		batch.push(item);
		if (batch.length === 20) batch = [];
	}
	return output;
}
