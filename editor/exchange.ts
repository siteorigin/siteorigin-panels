import { losesRule } from './audience.ts';
import { isLayoutClass } from './widget-class.ts';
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
	emptyPage,
	newRow,
	rowDelete,
	rowEdit,
	rowInsert,
	string,
	targets,
	widgetAt,
	widgetDelete,
	widgetInsert,
	type Address,
	type Column,
	type Page,
	type Row,
	type Target,
	type Widget,
} from './layout.ts';

export type Piece = 'widget' | 'row' | 'column';
export type Subject = number | Address | Target | undefined;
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

/** Clipboard fragments carry their own fields only. Compare with an empty
 * destination before publishing a fragment or offering it to a layout library.
 * The source block's own audience is outside panelsData, even for a whole page.
 */
export function copySource(page: Page, subject: Subject, audience: () => unknown[] = () => []) {
	if (subject === undefined)
		return { item: page, losesInheritedVisibility: () => losesRule(audience(), []) };
	const kind = typeof subject === 'number' ? 'row' : 'position' in subject ? 'widget' : 'column';
	const from =
		typeof subject === 'number'
			? { row: subject, column: 0, position: 0 }
			: { position: 0, ...subject };
	const item =
		kind === 'row'
			? page.rows[from.row]
			: kind === 'column'
				? columnAt(page, from)
				: widgetAt(page, from);
	return {
		item,
		losesInheritedVisibility: () =>
			changesAudience(page, kind, from, from, audience(), emptyPage(), []),
	};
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
		const layoutId = isLayoutClass(widget.info.class) && string(widget.instance.builder_id);
		if (widgetId) widgets.add(widgetId);
		if (layoutId) layouts.add(layoutId);
	}
	for (const target of targets(recipient)) remember(widgetAt(recipient, target));
	function incoming(widget: Widget): Widget {
		const collision =
			widgets.has(string(widget.info.widget_id)) ||
			(isLayoutClass(widget.info.class) && layouts.has(string(widget.instance.builder_id)));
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
