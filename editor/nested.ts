import { assign, copy, entry, orderedKeys, type LayoutOrder } from './collections.ts';
import {
	decode,
	LayoutError,
	portable,
	readStored,
	record,
	type Data,
	type Layout,
	type Row,
} from './layout.ts';
import { className, layoutClass } from './widget-class.ts';

/** Page Builder 2 read both placement names on a page. Inside a Layout
 * Builder widget it read only panels_info. Never promote an older child
 * just because a parent layout was copied, edited or converted. */
function hidden(widget: Data) {
	const info = widget.info;
	return (
		widget.panels_info == null &&
		record(info) &&
		info.class != null &&
		info.grid != null &&
		info.cell != null
	);
}

function contains(value: unknown, depth = 0, deep = true): boolean {
	if (depth > 32) return false;
	let data: unknown;
	try {
		data = decode(value);
	} catch {
		return false;
	}
	if (!record(data) || (!record(data.widgets) && !Array.isArray(data.widgets))) return false;
	for (const widget of Object.values(data.widgets)) {
		if (!record(widget)) continue;
		if (hidden(widget)) return true;
		const info = widget.panels_info;
		if (
			deep &&
			record(info) &&
			typeof info.class === 'string' &&
			className(info.class) === layoutClass &&
			contains(widget.panels_data, depth + 1)
		)
			return true;
	}
	return false;
}

export function hiddenInRow(row: Row) {
	return row.columns.some((column) =>
		column.widgets.some(
			(widget) =>
				className(widget.info.class) === layoutClass &&
				contains(widget.instance.panels_data),
		),
	);
}

/** In the opposite direction an explicit paste of *visible* page content
 * into a Layout Builder must not turn it into hidden content. Change the
 * placement name only on the direct items crossing that boundary. */
export function asChild(layout: Layout): Layout {
	if (!contains(layout, 0, false)) return layout;
	const widgets = copy(layout.widgets);
	for (const key of Object.keys(widgets)) {
		const widget = entry(widgets, key);
		if (!hidden(widget)) continue;
		const { info, ...instance } = widget;
		assign(widgets, key, { ...instance, panels_info: info });
	}
	return { ...layout, widgets };
}

/** Keep hidden children out of every view of the embedded editor, including
 * its live view and clipboard. The parent retains all records. Structural
 * changes are locked, so each visible instance has one original slot. */
export function nestedView(value: unknown, hint?: unknown) {
	if (!contains(value, 0, false)) return;
	try {
		const page = readStored(value, hint, false);
		const source = page.ambiguous ? portable(page) : page.original!;
		const order = page.ambiguous ? undefined : page.order;
		const keys = orderedKeys(source.widgets, order?.widgets).filter(
			(key) => !hidden(entry(source.widgets, key)),
		);
		const nested: Record<string, LayoutOrder> = {};
		const visible = keys.map((key, index) => {
			const child = order?.nested?.[key];
			if (child) nested[index] = child;
			return entry(source.widgets, key);
		});
		return {
			value: { ...source, widgets: visible },
			order: { grids: order?.grids, grid_cells: order?.grid_cells, nested },
			restore(next: Layout): Layout {
				if (!Array.isArray(next.widgets) || keys.length !== next.widgets.length)
					throw new LayoutError('position');
				const widgets = copy(source.widgets);
				for (const [i, key] of keys.entries()) {
					const item = next.widgets[i];
					if (!record(item.panels_info)) throw new LayoutError('widget');
					assign(widgets, key, item);
				}
				return { ...source, widgets };
			},
		};
	} catch {
		// The normal invalid-layout guard preserves unreadable original bytes.
		return;
	}
}
