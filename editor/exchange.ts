import {
	LayoutError,
	bool,
	cloneWidget,
	cloneColumn,
	cloneRow,
	columnAt,
	columnDelete,
	columnInsert,
	detached,
	newRow,
	rowDelete,
	rowEdit,
	rowInsert,
	string,
	targets,
	widgetAt,
	widgetDelete,
	widgetInsert,
	type Column,
	type Page,
	type Target,
	type Widget,
} from './layout.ts';

export type Piece = 'widget' | 'row' | 'column';
export type OtherLayout = {
	id: string;
	title: string;
	page: Page;
	place: (to: Target, copy: boolean) => boolean;
};
export type OtherLayouts = (page: Page, kind: Piece, from: Target) => OtherLayout[];

const nested = 'SiteOrigin_Panels_Widgets_Layout';

export function locked(source: Page, kind: Piece, at: Target): boolean {
	const frozen = (widget: Widget) => bool(widget.info.read_only);
	if (kind === 'widget') return frozen(widgetAt(source, at));
	if (kind === 'column') return columnAt(source, at).widgets.some(frozen);
	return source.rows[at.row].columns.some((column) => column.widgets.some(frozen));
}

/**
 * Prepare both halves of a transfer together. No edit reaches WordPress until
 * both have valid positions. Moves retain stable widget IDs where possible.
 */
export function exchange(
	source: Page,
	recipient: Page,
	kind: Piece,
	from: Target,
	to: Target,
	copy: boolean,
) {
	if (source === recipient) throw new LayoutError('destination');
	const item = source.rows[from.row];
	if (!item) throw new LayoutError('row');
	if (locked(source, kind, from)) throw new LayoutError('locked');
	const widgets = new Set<string>();
	const layouts = new Set<string>();
	function remember(widget: Widget) {
		const widgetId = string(widget.info.widget_id);
		const layoutId = widget.info.class === nested && string(widget.instance.builder_id);
		if (widgetId) widgets.add(widgetId);
		if (layoutId) layouts.add(layoutId);
	}
	for (const target of targets(recipient)) remember(widgetAt(recipient, target));
	function incoming(widget: Widget): Widget {
		const collision =
			widgets.has(string(widget.info.widget_id)) ||
			(widget.info.class === nested && layouts.has(string(widget.instance.builder_id)));
		const result =
			copy || collision
				? cloneWidget(widget)
				: {
						...widget,
						info: detached(widget.info),
						instance: detached(widget.instance),
						originalIndex: undefined,
					};
		remember(result);
		return result;
	}
	function column(input: Column): Column {
		if (copy) return cloneColumn(input);
		return { ...input, fields: detached(input.fields), widgets: input.widgets.map(incoming) };
	}
	let before = source;
	let after = recipient;
	if (kind === 'row') {
		const id =
			(!recipient.rows.length || recipient.rows.some((row) => row.id)) &&
			!recipient.rows.some((row) => row.id === item.id)
				? item.id
				: undefined;
		after = rowInsert(
			recipient,
			to.row,
			copy
				? cloneRow(item)
				: {
						...item,
						id,
						fields: detached(item.fields),
						columns: item.columns.map(column),
					},
		);
		if (!copy) before = rowDelete(source, from.row);
	} else if (kind === 'column') {
		after = columnInsert(recipient, to, column(columnAt(source, from)));
		if (!copy)
			before =
				item.columns.length > 1
					? columnDelete(source, from)
					: rowEdit(source, from.row, { ...item, columns: newRow().columns });
	} else {
		const widget = incoming(widgetAt(source, from));
		const receiving =
			to.row === recipient.rows.length ? rowInsert(recipient, to.row, newRow()) : recipient;
		after = widgetInsert(receiving, to, widget);
		if (!copy) before = widgetDelete(source, from);
	}
	return { source: before, recipient: after };
}
