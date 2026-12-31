import { record, string, type Data } from './layout.ts';

// A Post Loop may mix any of these formats. Edit the layer which currently
// supplies the field so an old additional argument cannot undo a new choice.
const known = new Set([
	'post_type',
	'posts_per_page',
	'posts_limit',
	'order',
	'orderby',
	'offset',
	'author',
	'author_name',
	'post__in',
	'post__not_in',
	'tag__in',
	'tag__not_in',
	'category__in',
	'category__not_in',
	'cat',
	'tag',
	'tag_id',
	'category_name',
	'year',
	'monthnum',
	'day',
	'post_parent',
	'p',
	's',
	'meta_key',
	'meta_value',
	'meta_query',
	'tax_query',
	'tax_query_relation',
	'date_query',
	'sticky',
	'post_status',
	'post_mime_type',
	'ignore_sticky_posts',
	'fields',
]);

type Piece = { raw: string; separator: string; key?: string; index?: string; value?: string };
type Source = {
	data: Data;
	kind: 'object' | 'json' | 'query' | 'opaque';
	pieces?: Piece[];
	prefix?: string;
};
const has = (item: Data, key: string) => Object.prototype.hasOwnProperty.call(item, key);

function parse(raw: unknown): Source {
	if (raw === undefined || raw === null || (Array.isArray(raw) && !raw.length))
		return { data: {}, kind: 'object' };
	if (record(raw)) return { data: raw, kind: 'object' };
	const opaque: Source = { data: {}, kind: 'opaque' };
	if (typeof raw !== 'string') return opaque;
	if (/^\s*[\[{]/.test(raw)) {
		try {
			const item = JSON.parse(raw);
			if (record(item)) return { data: item, kind: 'json' };
		} catch {
			/* Keep malformed imports untouched. */
		}
		return opaque;
	}
	const prefix = raw.startsWith('?') ? '?' : '';
	const text = raw.slice(prefix.length);
	const data: Data = {};
	const pieces: Piece[] = [];
	for (const original of text ? text.split('&') : []) {
		// WordPress can escape a separator when saving block attributes. Keep
		// each separator so an edit never re-encodes adjacent extension fields.
		const escaped =
			pieces.length > 0 && /^amp;[\w-]+(?:(?:%5b|\[)[\w-]*(?:%5d|\])){0,12}=/i.test(original);
		const part = escaped ? original.slice(4) : original;
		const [name = '', value = ''] = new URLSearchParams(part).entries().next().value || [];
		const piece: Piece = { raw: part, separator: escaped ? '&amp;' : pieces.length ? '&' : '' };
		pieces.push(piece);
		const key = name.split('[')[0];
		if (!known.has(key) && key !== 'additional') continue;
		piece.key = key;
		if (name === key) {
			data[key] = value;
			continue;
		}
		const index = name.slice(key.length).match(/^\[(\d*)\]$/);
		if (!index || record(data[key])) {
			// A structured tax/meta clause in a query string. Never flatten it.
			data[key] = {};
			continue;
		}
		piece.index = index[1];
		const prior = data[key];
		data[key] = Array.isArray(prior) ? [...prior, value] : [value];
	}
	return { kind: 'query', data, prefix, pieces };
}

export function queryText(value: unknown): string {
	return Array.isArray(value) ? value.map(string).join(',') : string(value);
}

function patch(source: Source, key: string, input: unknown): unknown {
	const prior = source.data[key];
	const empty = input === '' || input === undefined;
	const value =
		Array.isArray(prior) && typeof input === 'string'
			? input
					.split(',')
					.map((item) => item.trim())
					.filter(Boolean)
					.map((item) =>
						typeof prior[0] === 'number' && /^\d+$/.test(item) ? Number(item) : item,
					)
			: typeof prior === 'number' && typeof input === 'string' && /^-?\d+$/.test(input)
				? Number(input)
				: input;
	if (source.kind === 'query') {
		const pieces = source.pieces || [];
		const index = pieces.findIndex((item) => item.key === key);
		const others = pieces.filter((item) => item.key !== key);
		if (!empty) {
			const encode = (name: string, item: unknown) =>
				new URLSearchParams([[name, string(item)]]).toString();
			const indexed = pieces[index]?.index;
			const entries = Array.isArray(value)
				? value.map((v, i) => encode(key + '[' + (indexed === '' ? '' : i) + ']', v))
				: [encode(key, value)];
			const separator = pieces[index]?.separator || pieces[1]?.separator || '&';
			others.splice(
				index < 0 ? others.length : index,
				0,
				...entries.map((raw) => ({ raw, separator })),
			);
		}
		return (
			(source.prefix || '') +
			others.map(({ raw, separator }, i) => (i ? separator : '') + raw).join('')
		);
	}
	const next = { ...source.data };
	if (empty) delete next[key];
	else next[key] = value;
	return source.kind === 'json' ? JSON.stringify(next) : next;
}

export function loopQuery(instance: Data) {
	const legacy = Object.fromEntries(Object.entries(instance).filter(([key]) => known.has(key)));
	const posts = parse(instance.posts);
	const extra = parse(posts.data.additional);
	const additional = parse(instance.additional);
	const source = { ...legacy, ...posts.data, ...extra.data, ...additional.data };
	delete source.additional;
	const legacyForm = Object.keys(legacy).length > 0 && !instance.posts;
	const opaque = [posts, extra, additional].some((part) => part.kind === 'opaque');
	const structured = (key: string) => {
		const current = source[key];
		if (Array.isArray(current))
			return (
				key === 'tax_query' ||
				current.some((item) => typeof item === 'object' && item !== null)
			);
		return record(current);
	};
	const edit = (key: string, value: string): Data => {
		if (opaque || !known.has(key) || structured(key)) return instance;
		if (has(additional.data, key))
			return { ...instance, additional: patch(additional, key, value) };
		if (has(extra.data, key))
			return { ...instance, posts: patch(posts, 'additional', patch(extra, key, value)) };
		if (!has(posts.data, key) && (has(legacy, key) || legacyForm)) {
			// The PHP widget overlays edits on an older instance. Explicitly
			// clear legacy top-level keys so the previous value cannot reappear.
			const next = patch({ data: instance, kind: 'object' }, key, value) as Data;
			if (value === '') next[key] = null;
			return next;
		}
		return { ...instance, posts: patch(posts, key, value) };
	};
	return { source, edit, structured, opaque };
}

export function queryList(input: unknown): string[] {
	return Array.from(
		new Set(
			queryText(input)
				.split(',')
				.map((item) => item.trim())
				.filter(Boolean),
		),
	);
}

/** A missing taxonomy inherits the last explicit slug. Expand before
 * removing a term, since it may have been the start of a group. */
export function queryTerms(input: unknown): string[] {
	let taxonomy = 'category';
	const terms = new Set<string>();
	for (const item of queryText(input).split(',')) {
		let slug = item.trim();
		const split = slug.indexOf(':');
		if (split > 0) {
			taxonomy = slug.slice(0, split);
			slug = slug.slice(split + 1);
		}
		if (slug) terms.add(taxonomy + ':' + slug);
	}
	return Array.from(terms);
}
