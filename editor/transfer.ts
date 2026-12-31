import {
	decode,
	emptyPage,
	LayoutError,
	newRow,
	portable,
	read,
	record,
	rowInsert,
	widgetInsert,
	write,
	type Column,
	type Data,
	type Layout,
	type Page,
	type Row,
	type Target,
	type Widget,
} from './layout.ts';
import { classKey } from './widget-class.ts';

export type CopyKind = 'layout' | 'row' | 'column' | 'widget';
export type Transfer = { kind: CopyKind; page: Page };
export const MAX_BYTES = 16 * 1024 * 1024;

/** A saved row can have no columns. Its menu still makes a valid anchor for
 * rows and columns. A widget needs the toolbar's usable column or a new row. */
export function pasteDestination(
	page: Page,
	kind: CopyKind,
	fallback: Target,
	focused?: Target,
): Target {
	const point = focused ?? fallback;
	const last = page.rows.length;
	if (kind === 'row')
		return { row: focused ? Math.min(last, focused.row + 1) : last, column: 0, position: 0 };
	if (kind === 'column') {
		const row = Math.min(last, point.row);
		const count = page.rows[row]?.columns.length || 0;
		return { row, column: Math.min(count, point.column + 1), position: 0 };
	}
	if (kind === 'widget' && !page.rows[point.row]?.columns[point.column]) return fallback;
	return point;
}

function fromWidget(widget: Widget) {
	return widgetInsert(
		rowInsert(emptyPage(), 0, newRow()),
		{ row: 0, column: 0, position: 0 },
		widget,
	);
}
export function encode(item: Widget | Column | Row | Page): string {
	let kind: CopyKind;
	let page: Page;
	if ('rows' in item) {
		kind = 'layout';
		page = item;
	} else if ('columns' in item) {
		kind = 'row';
		page = rowInsert(emptyPage(), 0, item);
	} else if ('widgets' in item) {
		kind = 'column';
		page = rowInsert(emptyPage(), 0, { ...newRow(), columns: [item] });
	} else {
		kind = 'widget';
		page = fromWidget(item);
	}
	const snapshot = write(page, kind === 'row');
	const content =
		!Array.isArray(snapshot.grid_cells) ||
		!Array.isArray(snapshot.widgets) ||
		(!Array.isArray(snapshot.grids) &&
			Object.keys(snapshot.grids).some((key) => /^\d+$/.test(key))) ||
		page.reordered ||
		page.order?.nested
			? portable(page)
			: snapshot;
	return JSON.stringify({ siteorigin: kind, version: 1, content });
}

// Page Builder 2 stored row and widget objects in the browser. Convert the
// hierarchy to a layout first, so the ordinary import checks still apply.
function fromLegacy(source: Data): Transfer {
	const widget =
		source.thingType === 'widget-model' ||
		(!source.thingType && typeof source.class === 'string');
	if (!widget && source.thingType !== 'row-model') throw new LayoutError('clipboard');
	const { thingType: _kind, collection: _collection, cells, ...fields } = source;
	const columns = widget ? [{ weight: 1, widgets: [source] }] : cells;
	if (!Array.isArray(columns) || !columns.length) throw new LayoutError('column');
	const widgets: Data[] = [];
	const grid_cells = columns.map((column, index) => {
		if (!record(column) || !Array.isArray(column.widgets)) throw new LayoutError('column');
		const { widgets: items, thingType: _type, ...attributes } = column;
		for (const item of items) {
			if (!record(item) || typeof item.class !== 'string' || !item.class.trim())
				throw new LayoutError('widget');
			const { values, thingType: _kind, missing: _missing, ...options } = item;
			const instance = Array.isArray(values) && !values.length ? {} : values;
			if (!record(instance)) throw new LayoutError('widget');
			widgets.push({
				...instance,
				panels_info: { ...options, grid: 0, cell: index, id: widgets.length },
			});
		}
		return { ...attributes, grid: 0, index };
	});
	const page = read(
		{ grids: [{ ...(widget ? {} : fields), cells: columns.length }], grid_cells, widgets },
		false,
	);
	return { kind: widget ? 'widget' : 'row', page };
}

export function unpack(source: unknown): Transfer {
	// A UTF-16 code unit needs at most three UTF-8 bytes. Count actual
	// bytes near the limit, without allocating a Blob for ordinary copies.
	if (
		typeof source === 'string' &&
		(source.length > MAX_BYTES ||
			(source.length > MAX_BYTES / 3 && new Blob([source]).size > MAX_BYTES))
	)
		throw new LayoutError('size');
	const data = decode(source);
	if (record(data) && typeof data.siteorigin === 'string' && 'content' in data) {
		const kind = data.siteorigin;
		if (data.version !== 1 || !['layout', 'row', 'column', 'widget'].includes(kind))
			throw new LayoutError('version');
		const page = read(data.content, false);
		if (kind !== 'layout' && page.rows.length !== 1) throw new LayoutError('clipboard');
		if (kind === 'column' && page.rows[0].columns.length !== 1)
			throw new LayoutError('clipboard');
		if (
			kind === 'widget' &&
			(page.rows[0].columns.length !== 1 || page.rows[0].columns[0].widgets.length !== 1)
		)
			throw new LayoutError('clipboard');
		return { kind: kind as CopyKind, page };
	}
	if (
		record(data) &&
		!('grids' in data) &&
		('thingType' in data || typeof data.class === 'string')
	)
		return fromLegacy(data);
	return { kind: 'layout', page: read(data, false) };
}

export function decodeTransfer(value: unknown) {
	const { kind, page } = unpack(value);
	return { siteorigin: kind, version: 1, content: write(page) };
}

/** Use the current editor title, with an entity ID for unnamed pages.
 * Gutenberg can have more than one layout, including inside a Group.
 * Limit by code point so a multibyte name still fits a desktop filename. */
export function exportStem(title: string, postId: number, path: number[] = []) {
	const slug = title
		.normalize('NFC')
		.toLowerCase()
		.replace(/[^\p{L}\p{N}\p{M}]+/gu, '-');
	const short = Array.from(slug).slice(0, 48).join('').replace(/^-|-$/g, '');
	const name = /[\p{L}\p{N}]/u.test(short) ? short : postId > 0 ? String(postId) : '';
	const indices = path
		.filter((i) => Number.isSafeInteger(i) && i >= 0)
		.join('-')
		.slice(0, 40);
	if (!name && !indices) return;
	const base = /^(con|prn|aux|nul|com\d|lpt\d)$/.test(name) ? 'layout-' + name : name;
	return [base || 'siteorigin-layout', indices].filter(Boolean).join('-');
}
/** Keep ordinary exports readable. A larger file can still fit the importer
 * without indentation. Leave original, possibly malformed, text untouched. */
export function layoutFile(source: Layout | string): Blob {
	const json = (text: string) => new Blob([text], { type: 'application/json;charset=utf-8' });
	if (typeof source === 'string') return json(source);
	const readable = json(JSON.stringify(source, null, 2));
	return readable.size <= MAX_BYTES ? readable : json(JSON.stringify(source));
}

export function download(page: Page, stem?: string) {
	const layout = portable(page);
	return stem ? downloadFile(layout, stem) : downloadSource(layout, 'siteorigin-layout');
}
export function downloadSource(source: Layout | string, filename: string) {
	return downloadFile(source, filename + '-' + new Date().toISOString().slice(0, 10));
}
function downloadFile(source: Layout | string, filename: string) {
	const file = layoutFile(source);
	const url = URL.createObjectURL(file);
	const link = document.createElement('a');
	link.href = url;
	link.download = filename + '.json';
	document.body.append(link);
	link.click();
	link.remove();
	window.setTimeout(() => URL.revokeObjectURL(url), 30000);
	return file.size;
}
export function classicPage(content: string, widgetClass = 'WP_Widget_Text'): Page {
	const key = classKey(widgetClass);
	const instance: Data =
		key === 'wp_widget_custom_html' || key === 'wp_widget_block'
			? { content }
			: key === 'siteorigin_widget_editor_widget'
				? { text: content, autop: true }
				: { text: content, filter: true };
	const starter = {
		grids: [{ cells: 1 }],
		grid_cells: [{ grid: 0, index: 0, weight: 1 }],
		widgets: [{ ...instance, panels_info: { class: widgetClass, grid: 0, cell: 0, id: 0 } }],
	};
	return read(starter);
}
