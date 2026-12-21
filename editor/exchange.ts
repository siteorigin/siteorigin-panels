import { losesRule } from './audience.ts';
import { className, layoutClass } from './widget-class.ts';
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
	type Row,
	type Target,
	type Widget,
} from './layout.ts';

export type Piece = 'widget' | 'row' | 'column';
export type OtherLayout = {
	id: string;
	title: string;
	page: Page;
	requiresReview: (to: Target) => boolean;
	place: (to: Target, copy: boolean) => boolean;
};
export type OtherLayouts = (page: Page, kind: Piece, from: Target) => OtherLayout[];

/** Compare the inherited permissions, including rules carried into the
 * destination by the row, column or widget that is actually moving. */
export function changesAudience(
	source: Page,
	kind: Piece,
	from: Target,
	to: Target,
	sourceScope: unknown[] = [],
	target: Page = source,
	targetScope = sourceScope,
) {
	const row = source.rows[from.row];
	const dest = target.rows[to.row];
	if (kind === 'row') return losesRule(sourceScope, [...targetScope, row.fields.style]);
	const column = row.columns[from.column];
	const original = [...sourceScope, row.fields.style];
	const next = [...targetScope, dest?.fields.style];
	if (kind === 'column') return losesRule(original, [...next, column.fields.style]);
	const item = column.widgets[from.position];
	return losesRule(
		[...original, column.fields.style],
		[
			...next,
			dest?.columns[to.column]?.fields.style,
			item.info.style,
			item.instance.siteoriginPremium,
		],
	);
}

/** Reducing a row's column count also moves its overflow widgets. */
export function mergeChangesAudience(row: Row, next: Row, scope: unknown[] = []) {
	if (row.columns.length <= next.columns.length) return false;
	const destination = next.columns[next.columns.length - 1];
	const target = [...scope, next.fields.style, destination?.fields.style];
	return row.columns
		.slice(next.columns.length)
		.some((column) =>
			column.widgets.some((item) =>
				losesRule(
					[row.fields.style, column.fields.style],
					[...target, item.info.style, item.instance.siteoriginPremium],
				),
			),
		);
}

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
		const layoutId =
			className(widget.info.class) === layoutClass && string(widget.instance.builder_id);
		if (widgetId) widgets.add(widgetId);
		if (layoutId) layouts.add(layoutId);
	}
	for (const target of targets(recipient)) remember(widgetAt(recipient, target));
	function incoming(widget: Widget): Widget {
		const collision =
			widgets.has(string(widget.info.widget_id)) ||
			(className(widget.info.class) === layoutClass &&
				layouts.has(string(widget.instance.builder_id)));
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
