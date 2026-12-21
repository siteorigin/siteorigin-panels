import { read, write, type Layout } from './layout.ts';

export type Fragment = { key: string; layout?: Layout; fallback: string };
export type Document = (string | Fragment)[];

export function fragment(data: unknown, fallback = ''): Fragment {
	try {
		const layout = write(read(data, false));
		return { key: JSON.stringify(layout), layout, fallback };
	} catch {
		// An older or unavailable widget can still have ordinary saved markup.
		return { key: '', fallback };
	}
}

const prefix = /^\/?wp:siteorigin-panels\/layout-block(?=\s|$)/;
function decode(text: string, fallback: string) {
	try {
		const fields = JSON.parse(text || '{}');
		return fragment(
			fields?.panelsData,
			fallback.trim()
				? fallback
				: typeof fields?.contentPreview === 'string'
					? fields.contentPreview
					: '',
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
export function parts(source: string): Document {
	if (!source.includes('wp:siteorigin-panels/layout-block')) return [source];
	const result: Document = [];
	let start = 0;
	let cursor = 0;
	let depth = 0;
	let opening = 0;
	let body = 0;
	let header = '';
	while (cursor < source.length) {
		const left = source.indexOf('<!--', cursor);
		if (left === -1) break;
		const end = source.indexOf('-->', left + 4);
		if (end === -1) break;
		cursor = end + 3;
		const text = source.slice(left + 4, end).trim();
		const tag = text.match(prefix)?.[0];
		if (!tag) continue;
		if (tag.startsWith('/')) {
			if (!depth || --depth) continue;
			result.push(source.slice(start, opening), decode(header, source.slice(body, left)));
			start = cursor;
		} else if (text.endsWith('/')) {
			if (depth) continue;
			result.push(source.slice(start, left), decode(text.slice(tag.length, -1).trim(), ''));
			start = cursor;
		} else if (!depth++) {
			opening = left;
			body = cursor;
			header = text.slice(tag.length).trim();
		}
	}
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
