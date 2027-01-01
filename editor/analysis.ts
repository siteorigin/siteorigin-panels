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
// Page Builder 2 also stored the rendered HTML as a JSON string inside
// the block attributes. Decode one layer for analysis only. Later writers
// can supply ordinary markup or literal text, including quoted headings.
function savedPreview(value: unknown): string {
	if (typeof value !== 'string') return '';
	if (/^\s*"/.test(value)) {
		try {
			const decoded: unknown = JSON.parse(value);
			if (typeof decoded === 'string' && /^\s*</.test(decoded)) return decoded;
		} catch {
			// A leading quote can be part of the content.
		}
	}
	return value;
}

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
			fallback.trim() ? fallback : savedPreview(fields?.contentPreview),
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
	type Omission = { start: number; level: number; end?: number };
	let hidden:
		| { start: number; open: string[]; layouts: number; core: boolean; native: Omission[] }
		| undefined;
	function endHidden(end: number) {
		// In a mixed post, core Hide also removes neighbouring paragraphs
		// from the public text. Other integrations project their own rules
		// on ranges outside a Layout.
		if (hidden && (hidden.layouts || hidden.core)) {
			result.push(source.slice(start, hidden.start));
			// AIOSEO indexes builder views by their original positions. Keep
			// a slot per hidden layout, without its data or a cached fallback.
			for (let i = 0; i < hidden.layouts; i++) result.push({ key: '', fallback: '' });
			ordinal += hidden.layouts;
			start = end;
		} else if (hidden) {
			// Another provider owns the enclosing restricted block. Leave
			// its markup intact except for children hidden by WordPress.
			for (const range of hidden.native) {
				result.push(source.slice(start, range.start));
				start = range.end ?? end;
			}
		}
		hidden = undefined;
		depth = 0;
	}
	for (const entry of markers(source)) {
		const { start: left, end: cursor, closing, single } = entry;
		const layout = entry.name === layoutName;
		if (!hidden && !depth && !closing) {
			const rule = restrictedHeader(entry.header);
			if (rule && (layout || !single || rule === 'core'))
				hidden = { start: left, open: [], layouts: 0, core: rule === 'core', native: [] };
		}
		if (hidden) {
			// Old widgets could leave stray block comments in their saved
			// HTML. A Paragraph marker cannot close a Layout or its Group.
			if (depth && !layout) continue;
			let range = hidden.native[hidden.native.length - 1];
			if (layout) {
				if (!closing && !depth) hidden.layouts++;
				if (!single) depth = Math.max(0, depth + (closing ? -1 : 1));
			} else if (
				!closing &&
				!hidden.core &&
				!hidden.layouts &&
				hidden.open.length &&
				(!range || range.end !== undefined) &&
				restrictedHeader(entry.header) === 'core'
			) {
				range = { start: left, level: hidden.open.length };
				hidden.native.push(range);
			}
			if (!single) {
				if (!closing) hidden.open.push(entry.name);
				else if (hidden.open[hidden.open.length - 1] === entry.name) hidden.open.pop();
			}
			if (range && range.end === undefined && range.level === hidden.open.length)
				range.end = cursor;
			if (!hidden.open.length) endHidden(cursor);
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
