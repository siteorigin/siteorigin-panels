import {
	decode,
	emptyPage,
	LayoutError,
	newRow,
	read,
	record,
	rowInsert,
	widgetInsert,
	write,
	type Data,
	type Page,
	type Row,
	type Widget,
} from './layout.ts';

export type CopyKind = 'layout' | 'row' | 'widget';
export type Transfer = { kind: CopyKind; page: Page };
export const MAX_BYTES = 16 * 1024 * 1024;

function fromWidget(widget: Widget) {
	return widgetInsert(
		rowInsert(emptyPage(), 0, newRow()),
		{ row: 0, column: 0, position: 0 },
		widget,
	);
}
export function encode(item: Widget | Row | Page): string {
	const kind = 'rows' in item ? 'layout' : 'columns' in item ? 'row' : 'widget';
	const page =
		'rows' in item
			? item
			: 'columns' in item
				? rowInsert(emptyPage(), 0, item)
				: fromWidget(item);
	return JSON.stringify({ siteorigin: kind, version: 1, content: write(page) });
}
export function unpack(source: unknown): Transfer {
	const data = decode(source);
	if (record(data) && typeof data.siteorigin === 'string' && 'content' in data) {
		const kind = data.siteorigin;
		if (data.version !== 1 || !['layout', 'row', 'widget'].includes(kind))
			throw new LayoutError('version');
		const page = read(data.content, false);
		if (kind !== 'layout' && page.rows.length !== 1) throw new LayoutError('clipboard');
		if (
			kind === 'widget' &&
			(page.rows[0].columns.length !== 1 || page.rows[0].columns[0].widgets.length !== 1)
		)
			throw new LayoutError('clipboard');
		return { kind: kind as CopyKind, page };
	}
	return { kind: 'layout', page: read(data, false) };
}

let local = '';
export function copied() {
	return local;
}
export async function copy(item: Widget | Row | Page) {
	const value = encode(item);
	local = value;
	try {
		await navigator.clipboard.writeText(value);
		return true;
	} catch {
		return false;
	}
}
export function download(page: Page) {
	downloadSource(JSON.stringify(write(page), null, 2), 'siteorigin-layout');
}
export function downloadSource(text: string, filename: string) {
	const url = URL.createObjectURL(new Blob([text], { type: 'application/json;charset=utf-8' }));
	const link = document.createElement('a');
	link.href = url;
	link.download = filename + '-' + new Date().toISOString().slice(0, 10) + '.json';
	document.body.append(link);
	link.click();
	link.remove();
	window.setTimeout(() => URL.revokeObjectURL(url), 30000);
}
export function discardCopied() {
	local = '';
}

export function classicPage(content: string, widgetClass = 'WP_Widget_Text'): Page {
	const instance: Data =
		widgetClass === 'WP_Widget_Custom_HTML' || widgetClass === 'WP_Widget_Block'
			? { content }
			: widgetClass === 'SiteOrigin_Widget_Editor_Widget'
				? { text: content, autop: true }
				: { text: content, filter: true };
	const starter = {
		grids: [{ cells: 1 }],
		grid_cells: [{ grid: 0, index: 0, weight: 1 }],
		widgets: [{ ...instance, panels_info: { class: widgetClass, grid: 0, cell: 0, id: 0 } }],
	};
	return read(starter);
}
