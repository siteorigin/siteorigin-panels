/**
 * Page Builder uses parallel arrays on disk. Keep the widget payload separate
 * from the coordinates so moving a widget never rewrites its form fields.
 */
import {
	assign,
	collection,
	copy,
	entry,
	matchesOrder,
	orderHint,
	orderedKeys,
	type Collection,
	type LayoutOrder,
} from './collections.ts';
import { isLayoutClass, validWidgetClass } from './widget-class.ts';

export type Data = Record<string, unknown>;
export type Layout = Data & {
	grids: Collection;
	grid_cells: Collection;
	widgets: Collection;
};
export type Widget = {
	key: string;
	instance: Data;
	info: Data & { class: string };
	placement: 'panels_info' | 'info';
	originalIndex?: number;
	nestedOrder?: LayoutOrder;
};
export type Column = { key: string; originalKey?: string; fields: Data; widgets: Widget[] };
export type Row = { key: string; id?: string; fields: Data; columns: Column[] };
export type Page = {
	extra: Data;
	rows: Row[];
	original?: Layout;
	initial?: Row[];
	order?: LayoutOrder;
	ambiguous?: boolean;
	reordered?: boolean;
};
export type Address = { row: number; column: number };
export type Target = Address & { position: number };
export type Side = 'before' | 'after' | 'replace';

export class LayoutError extends Error {
	constructor(reason: string) {
		super(reason);
		this.name = 'LayoutError';
	}
}

let serial = 0;
function key(): string {
	return 'so-' + ++serial;
}

// Uniqueness for links between widgets, not an authentication token.
export function identity(): string {
	if (typeof globalThis.crypto?.randomUUID === 'function') return crypto.randomUUID();
	const bytes = crypto.getRandomValues(new Uint8Array(16));
	bytes[6] = (bytes[6] & 15) | 64;
	bytes[8] = (bytes[8] & 63) | 128;
	const h = [...bytes].map((n) => n.toString(16).padStart(2, '0')).join('');
	return [h.slice(0, 8), h.slice(8, 12), h.slice(12, 16), h.slice(16, 20), h.slice(20)].join('-');
}

export function record(value: unknown): value is Data {
	return value !== null && typeof value === 'object' && !Array.isArray(value);
}
export function fields(value: unknown): Data {
	return record(value) ? value : {};
}
export function string(value: unknown): string {
	return ['number', 'string'].includes(typeof value) ? String(value) : '';
}
export function bool(value: unknown): boolean {
	return value !== '0' && value !== 'false' && !!value;
}

/** Detach JSON crossing an extension boundary from shared undo snapshots. */
export function detached<T>(value: T): T {
	return value && typeof value === 'object' ? JSON.parse(JSON.stringify(value)) : value;
}

function dictionary(value: unknown): Data {
	// PHP's empty associative array becomes [] in JSON.
	if (Array.isArray(value) && !value.length) return {};
	if (!record(value)) throw new LayoutError('object');
	return value;
}

export function decode(value: unknown, layers: 1 | 3 = 3): unknown {
	// Some older exports contain a JSON string around the actual document.
	for (let pass = 0; pass < layers && typeof value === 'string'; ++pass) {
		if (value.length > 16 * 1024 * 1024) throw new LayoutError('size');
		try {
			value = JSON.parse(value.replace(/^\uFEFF/, ''));
		} catch {
			throw new LayoutError('json');
		}
	}
	return value;
}

/** Empty widget fields were saved both as an empty string and its JSON
 * encoding. Only nested adapters can treat these exact values as unconfigured. */
export function emptyPane(value: unknown) {
	return value === undefined || value === '' || value === '""';
}
export function emptyPage(): Page {
	return { rows: [], extra: {} };
}

/** Save signatures expire on edits. Other document-level fields can
 * carry extension settings even when their value is empty or false. */
export function hasLayoutSettings(page: Page) {
	return Object.keys(page.extra).some(
		(key) => key !== 'sanitize_signature' && page.extra[key] !== undefined,
	);
}

function widgetFrom(item: Data): Widget {
	// PHP consults the older field only for a missing or null panels_info.
	// An invalid primary record must not be replaced by a plausible backup.
	const placement = item.panels_info == null ? 'info' : 'panels_info';
	const { [placement]: raw, ...instance } = item;
	if (!record(raw) || !validWidgetClass(raw.class)) throw new LayoutError('widget');
	return { key: key(), instance, info: raw as Widget['info'], placement };
}

export function read(value: unknown, allowEmpty = true): Page {
	return parse(value, allowEmpty, false);
}

/** Only loaded documents can carry old sparse cell or widget maps.
 * A gap in a new submission could indicate missing data. */
export function readStored(value: unknown, hint?: unknown, allowEmpty = true): Page {
	return parse(value, allowEmpty, true, orderHint(hint));
}

function parse(value: unknown, allowEmpty: boolean, stored: boolean, hint?: LayoutOrder): Page {
	const data = decode(value);
	if (
		allowEmpty &&
		(data === false || (data !== null && typeof data === 'object' && !Object.keys(data).length))
	)
		return emptyPage();
	if (!record(data)) throw new LayoutError('shape');
	const { grids, grid_cells, widgets = [], ...extra } = data;
	const groups = collection(grids, stored ? 'stored' : 'rows', hint?.grids);
	const cells = collection(grid_cells, stored ? 'stored' : 'list', hint?.grid_cells);
	const items = collection(widgets, stored ? 'stored' : 'list', hint?.widgets);
	if (!groups || !cells || !items) throw new LayoutError('indices');
	const lookup = new Map<string, Row>();
	for (const id of groups.keys) {
		lookup.set(id, {
			key: key(),
			id: groups.keyed ? id : undefined,
			fields: dictionary(entry(groups.value, id)),
			columns: [],
		});
	}
	for (const id of cells.keys) {
		const column = dictionary(entry(cells.value, id));
		const row = lookup.get(string(column.grid));
		if (!row) throw new LayoutError('column');
		row.columns.push({ key: key(), originalKey: id, fields: column, widgets: [] });
	}
	for (const [index, id] of items.keys.entries()) {
		const widget = widgetFrom(dictionary(entry(items.value, id)));
		widget.originalIndex = index;
		if (hint?.nested && Object.prototype.hasOwnProperty.call(hint.nested, id))
			widget.nestedOrder = orderHint(hint.nested[id]);
		const row = lookup.get(string(widget.info.grid));
		const ref = string(widget.info.cell);
		if (!row || !/^(0|[1-9]\d*)$/.test(ref) || !row.columns[Number(ref)])
			throw new LayoutError('position');
		row.columns[Number(ref)].widgets.push(widget);
	}
	const rows = [...lookup.values()];
	const original = {
		...data,
		grids: groups.value,
		grid_cells: cells.value,
		widgets: items.value,
	};
	return {
		rows,
		extra,
		initial: rows,
		original,
		order: hint,
		ambiguous: groups.ambiguous || cells.ambiguous || items.ambiguous,
		reordered: groups.reordered || cells.reordered || items.reordered,
	};
}

function sameIndex(value: unknown, next: string | number): string | number {
	return typeof value === 'string' && value === String(next) ? value : next;
}

// Some integrations omit optional coordinate fields or save widgets in a
// different order from the rows they appear in. An instance edit must not
// rewrite that template, even when the data has no explicit widget IDs.
function originalStructure(page: Page): boolean {
	const { original, initial, rows } = page;
	if (!original || !initial || rows.length !== initial.length) return false;
	if (rows === initial) return true;
	return rows.every((row, ri) => {
		const old = initial[ri];
		if (row === old) return true;
		if (old.key !== row.key || old.id !== row.id || old.columns.length !== row.columns.length)
			return false;
		return row.columns.every((column, ci) => {
			const prior = old.columns[ci];
			if (column === prior) return true;
			if (prior.key !== column.key || prior.widgets.length !== column.widgets.length)
				return false;
			return column.widgets.every((widget, i) => {
				const previous = prior.widgets[i];
				return (
					widget === previous ||
					(previous.key === widget.key &&
						previous.originalIndex === widget.originalIndex &&
						previous.info.grid === widget.info.grid &&
						previous.info.cell === widget.info.cell)
				);
			});
		});
	});
}

export function write(page: Page, snapshot = false): Layout {
	if (page.original && page.initial && originalStructure(page)) {
		if (page.rows === page.initial) return page.original;
		const grids = copy(page.original.grids);
		const grid_cells = copy(page.original.grid_cells);
		const widgets = copy(page.original.widgets);
		const refs = Array.isArray(widgets) ? undefined : orderedKeys(widgets, page.order?.widgets);
		for (const [i, row] of page.rows.entries()) {
			const old = page.initial[i];
			if (row.fields !== old.fields) assign(grids, row.id ?? i, row.fields);
			for (const [j, column] of row.columns.entries()) {
				const prior = old.columns[j];
				if (column === prior) continue;
				if (column.fields !== prior.fields)
					assign(grid_cells, prior.originalKey!, column.fields);
				for (const [k, widget] of column.widgets.entries()) {
					if (widget === prior.widgets[k]) continue;
					const index = widget.originalIndex!;
					assign(widgets, refs?.[index] ?? index, {
						...widget.instance,
						[widget.placement]: widget.info,
					});
				}
			}
		}
		const layout = { ...page.original, ...page.extra, grids, grid_cells, widgets };
		return page.ambiguous ? denseLayout(layout, page.order) : layout;
	}
	// Structural edits produce a complete fresh set of consecutive positions.
	// A fragment exported for a menu extension can keep its named row.
	const keyed = snapshot && page.rows.some((row) => !!row.id);
	const cells: Data[] = [];
	const widgets: Data[] = [];
	const entries: [string, Data][] = [];
	const keys = new Set(page.rows.map((row) => row.id).filter(Boolean));
	page.rows.forEach((row, ri) => {
		let id: string | number = ri;
		if (keyed) {
			if (row.id) id = row.id;
			else {
				id = 'row-' + row.key;
				while (keys.has(id)) id += '_';
				keys.add(id);
			}
		}
		entries.push([
			String(id),
			{ ...row.fields, cells: sameIndex(row.fields.cells, row.columns.length) },
		]);
		row.columns.forEach((column, ci) => {
			const fields = column.fields;
			cells.push({
				...fields,
				grid: sameIndex(fields.grid, id),
				index: sameIndex(fields.index, ci),
			});
			for (const [position, widget] of column.widgets.entries()) {
				const info = widget.info;
				const location: Data = {
					...info,
					grid: sameIndex(info.grid, id),
					cell: sameIndex(info.cell, ci),
					id: sameIndex(info.id, widgets.length),
				};
				if ('widget_index' in location) location.widget_index = widgets.length;
				// A widget's cell_index is its position within a column. Leave
				// optional saved metadata alone when the widget did not move.
				const original = page.initial?.[ri]?.columns[ci]?.widgets[position];
				if (
					'cell_index' in info &&
					(original?.key !== widget.key ||
						info.grid !== location.grid ||
						info.cell !== location.cell ||
						info.id !== location.id)
				)
					location.cell_index = sameIndex(info.cell_index, position);
				widgets.push({
					...nestedFields(widget.instance, widget.nestedOrder),
					[widget.placement]: location,
				});
			}
		});
	});
	return {
		...page.extra,
		grids: keyed ? Object.fromEntries(entries) : entries.map(([, val]) => val),
		grid_cells: cells,
		widgets,
	};
}

/** An imported layout cannot depend on the source post's historical keys.
 * Reindex only the three structural collections and their grid references.
 * Leave widget IDs, builder IDs, nested encoding and opaque settings intact. */
function denseLayout(layout: Layout, order?: LayoutOrder, depth = 0): Layout {
	const rows = orderedKeys(layout.grids, order?.grids);
	const cells = orderedKeys(layout.grid_cells, order?.grid_cells);
	const widgets = orderedKeys(layout.widgets, order?.widgets);
	const keyed = !Array.isArray(layout.grids);
	const positions = new Map(rows.map((key, index) => [key, index]));
	function reference(value: Data) {
		if (!keyed) return value;
		const index = positions.get(string(value.grid));
		if (index === undefined) throw new LayoutError('position');
		return { ...value, grid: sameIndex(value.grid, index) };
	}
	let changed = keyed || !Array.isArray(layout.grid_cells) || !Array.isArray(layout.widgets);
	const portable = widgets.map((key) => {
		const raw = entry(layout.widgets, key);
		const item = nestedFields(raw, orderHint(order?.nested?.[key]), depth);
		if (item !== raw) changed = true;
		if (!keyed) return item;
		const field = record(item.panels_info) ? 'panels_info' : 'info';
		return { ...item, [field]: reference(fields(item[field])) };
	});
	return changed
		? {
				...layout,
				grids: rows.map((key) => entry(layout.grids, key)),
				grid_cells: cells.map((key) => reference(entry(layout.grid_cells, key))),
				widgets: portable,
			}
		: layout;
}

/** Preserve the encoding of nested JSON supplied by older widget forms. */
export function encodedLike(value: unknown, layout: Layout) {
	let result: Layout | string = layout;
	for (let i = 0; i < 3 && typeof value === 'string'; i++) {
		result = JSON.stringify(result);
		// A normal JSON object needs exactly one layer. Avoid parsing the
		// entire previous document a second time on every widget edit.
		if (value === '""' || !/^\s*"/.test(value)) break;
		try {
			value = JSON.parse(value.replace(/^\uFEFF/, ''));
		} catch {
			break;
		}
	}
	return result;
}

function childLayout(raw: unknown, order: LayoutOrder | undefined, depth: number) {
	if (depth >= 32 || emptyPane(raw)) return raw;
	try {
		const child = readStored(raw, order, false);
		const layout = child.original!;
		const dense = denseLayout(layout, child.order, depth + 1);
		return dense === layout ? raw : encodedLike(raw, dense);
	} catch {
		// Other plugins can store unrelated or unreadable data under this
		// name. Their original bytes must survive an import or a move.
		return raw;
	}
}

function nestedFields(data: Data, order?: LayoutOrder, depth = 0): Data {
	function visit(value: unknown, level: number): unknown {
		if (!value || typeof value !== 'object' || level > 256) return value;
		let next: unknown[] | Data | undefined;
		for (const [key, item] of Object.entries(value)) {
			const child =
				key === 'panels_data' || key === 'panelsData'
					? childLayout(item, level === 0 ? order : undefined, depth)
					: visit(item, level + 1);
			if (item === child) continue;
			next ??= Array.isArray(value) ? value.slice() : { ...value };
			if (Array.isArray(next)) next[Number(key)] = child;
			else next[key] = child;
		}
		return next || value;
	}
	return visit(data, 0) as Data;
}

/** Generate a self-contained copy for a new post or foreign editor. */
export function portable(page: Page): Layout {
	const data = write(page);
	return denseLayout(data, originalStructure(page) ? page.order : undefined);
}

export function previewLayout(page: Page): Layout {
	return page.reordered || page.order?.nested ? portable(page) : write(page);
}

/** A host may finish loading the PHP key order after the form is visible.
 * Revisit the saved structure only. User moves and new arrays already have
 * an explicit order, even when their keys match an earlier document. */
export function withStoredOrder(page: Page, source: Data, order: LayoutOrder): Page {
	if (!page.original || !originalStructure(page)) return page;
	const data = { ...write(page) };
	let applicable = !!order.nested;
	for (const part of ['grids', 'grid_cells', 'widgets'] as const) {
		const original = source[part];
		if (!record(original) || !matchesOrder(original, order[part])) continue;
		const values = data[part];
		// Without an order, a numeric object such as {1: a, 0: b} was read
		// as a list. Restore its shape while retaining any edited fields.
		const keyed = Array.isArray(values) ? Object.fromEntries(values.entries()) : values;
		if (!matchesOrder(keyed, order[part])) continue;
		data[part] = keyed;
		applicable = true;
	}
	if (!applicable) return page;
	let ordered = readStored(data, order);
	if (ordered.ambiguous && page.rows !== page.initial) ordered = readStored(portable(ordered));
	// An open dialog's Previous and Next buttons refer to widget identities
	// in the earlier view. Carry the keys onto the newly parsed instances.
	const before = orderedKeys(page.original.widgets, page.order?.widgets);
	const after = orderedKeys(data.widgets, order.widgets);
	const keys = new Map(
		indexTargets(page).map((target, i) => [before[i], widgetAt(page, target).key]),
	);
	indexTargets(ordered).forEach((target, i) => {
		const key = keys.get(after[i]);
		if (key) widgetAt(ordered, target).key = key;
	});
	return ordered;
}

/** A recovery point can predate a structural change in another session.
 * Preserve matching records, but make older snapshots self-contained before
 * applying them to a different layout or offering them as a download. */
export function recoveryLayout(source: Layout, order?: LayoutOrder, current?: Page) {
	if (!order) return source;
	const saved = readStored(source, order, false);
	for (const field of ['grids', 'grid_cells', 'widgets'] as const) {
		const expected = order[field];
		if (expected && !matchesOrder(saved.original![field], expected))
			throw new LayoutError('indices');
	}
	if (
		current &&
		originalStructure(current) &&
		JSON.stringify(current.order) === JSON.stringify(order)
	)
		return source;
	return portable(saved);
}

/** API updates to the current layout can retain a known set of historical
 * indexes. New data still goes through the same completeness checks as a file. */
export function replacement(current: Page, source: unknown, allowEmpty = true) {
	const previous = write(current);
	const next = readStored(source, current.order, allowEmpty);
	if (!next.original) return next;
	for (const field of ['grids', 'grid_cells', 'widgets'] as const) {
		const after = next.original[field];
		if (Array.isArray(after)) continue;
		const before = previous[field];
		if (
			Array.isArray(before) ||
			JSON.stringify(Object.keys(before)) !== JSON.stringify(Object.keys(after))
		)
			return merge(current, read(source, allowEmpty), 'replace');
	}
	return next;
}

export function createWidget(name: string, instance: Data = {}): Widget {
	return {
		key: key(),
		instance,
		placement: 'panels_info',
		info: { class: name, widget_id: identity(), style: {}, raw: true },
	};
}

export function cloneWidget(widget: Widget): Widget {
	const instance = JSON.parse(JSON.stringify(widget.instance));
	// Two Layout Builder widgets must not generate the same layout container.
	if (isLayoutClass(widget.info.class)) instance.builder_id = identity().replace(/-/g, '');
	return {
		...widget,
		originalIndex: undefined,
		key: key(),
		instance,
		info: { ...detached(widget.info), widget_id: identity() },
	};
}

export function cloneColumn(column: Column): Column {
	return {
		key: key(),
		fields: detached(column.fields),
		widgets: column.widgets.map(cloneWidget),
	};
}

export function cloneRow(row: Row): Row {
	return { key: key(), fields: detached(row.fields), columns: row.columns.map(cloneColumn) };
}

export function newRow(weights: number[] = [1]): Row {
	return resizeRow({ key: key(), fields: { style: {} }, columns: [] }, weights);
}

export function weights(row: Row): number[] {
	return normalize(
		row.columns.map((column) => {
			const weight = Number(column.fields.weight);
			return Number.isFinite(weight) && weight > 0 ? weight : 1 / (row.columns.length || 1);
		}),
	);
}
export function normalize(values: number[]): number[] {
	if (values.some((n) => !Number.isFinite(n) || n <= 0)) throw new LayoutError('weight');
	const sum = values.reduce((total, n) => total + n, 0);
	if (!Number.isFinite(sum)) throw new LayoutError('weight');
	return values.map((n) => n / sum);
}
export function ratios(count: number, ratio = 1, reverse = false): number[] {
	if (!Number.isInteger(count) || count < 1 || count > 32) throw new LayoutError('count');
	return normalize(
		Array.from({ length: count }, (_, i) => ratio ** (reverse ? i : count - i - 1)),
	);
}

// Removing columns folds their widgets into the last surviving column in order.
export function resizeRow(row: Row, values: number[]): Row {
	if (!values.length) throw new LayoutError('count');
	const columns = normalize(values).map((weight, i) => {
		const previous = row.columns[i];
		const widgets = previous?.widgets || [];
		return {
			key: previous?.key || key(),
			fields: { ...previous?.fields, weight },
			widgets:
				i === values.length - 1 && row.columns.length > values.length
					? [
							...widgets,
							...row.columns.slice(values.length).flatMap((column) => column.widgets),
						]
					: widgets,
		};
	});
	return { ...row, columns };
}

export function splitRange(values: number[], divider: number) {
	if (divider < 0 || divider >= values.length - 1) throw new LayoutError('divider');
	const total = values[divider] + values[divider + 1];
	const floor = Math.min(0.05, total / 3);
	// Exact widths and older layouts can already be narrower than the
	// drag limit. A movement toward that edge must never reverse direction.
	return {
		total,
		min: Math.min(floor, values[divider]),
		max: Math.max(total - floor, values[divider]),
	};
}

export function split(row: Row, divider: number, first: number): Row {
	const values = weights(row);
	const { total, min, max } = splitRange(values, divider);
	const width = Math.max(min, Math.min(max, first));
	if (width === values[divider]) return row;
	values[divider] = width;
	values[divider + 1] = total - values[divider];
	return resizeRow(row, values);
}

function replace<T>(items: T[], index: number, item: T): T[] {
	if (!Number.isInteger(index) || index < 0 || index >= items.length)
		throw new LayoutError('index');
	const next = items.slice();
	next[index] = item;
	return next;
}
export function insert<T>(items: T[], index: number, item: T): T[] {
	if (!Number.isInteger(index) || index < 0 || index > items.length)
		throw new LayoutError('index');
	const next = items.slice();
	next.splice(index, 0, item);
	return next;
}
function remove<T>(items: T[], index: number): T[] {
	if (!Number.isInteger(index) || index < 0 || index >= items.length)
		throw new LayoutError('index');
	const next = items.slice();
	next.splice(index, 1);
	return next;
}
export function move<T>(items: T[], index: number, to: number): T[] {
	return index === to ? items : insert(remove(items, index), to, items[index]);
}
export function rowEdit(page: Page, index: number, row: Row): Page {
	return { ...page, rows: replace(page.rows, index, row) };
}
export function rowInsert(page: Page, index: number, row: Row): Page {
	return { ...page, rows: insert(page.rows, index, row) };
}
export function rowDelete(page: Page, index: number): Page {
	return { ...page, rows: remove(page.rows, index) };
}
export function rowMove(page: Page, index: number, to: number): Page {
	return { ...page, rows: move(page.rows, index, to) };
}
export function columnAt(page: Page, addr: Address): Column {
	const column = page.rows[addr.row]?.columns[addr.column];
	if (!column) throw new LayoutError('column');
	return column;
}
export function columnEdit(page: Page, addr: Address, column: Column): Page {
	const row = page.rows[addr.row];
	return rowEdit(page, addr.row, { ...row, columns: replace(row.columns, addr.column, column) });
}
// Retain the relative proportions of the surrounding columns. Copying a
// complete one-column row into a multi-column row gives it an average width.
function setColumns(page: Page, index: number, columns: Column[], sizes: number[]): Page {
	const proportions = normalize(sizes);
	const next = columns.map((column, i) => ({
		...column,
		fields: { ...column.fields, weight: proportions[i] },
	}));
	return rowEdit(page, index, { ...page.rows[index], columns: next });
}

export function columnInsert(page: Page, to: Address, column: Column): Page {
	if (to.row === page.rows.length && to.column === 0) {
		const row = {
			...newRow(),
			columns: [{ ...column, fields: { ...column.fields, weight: 1 } }],
		};
		return rowInsert(page, to.row, row);
	}
	const row = page.rows[to.row];
	if (!row) throw new LayoutError('row');
	const size = Number(column.fields.weight);
	const width =
		Number.isFinite(size) && size > 0 && size < 1 ? size : 1 / Math.max(1, row.columns.length);
	return setColumns(
		page,
		to.row,
		insert(row.columns, to.column, column),
		insert(weights(row), to.column, width),
	);
}

export function columnDelete(page: Page, from: Address): Page {
	const row = page.rows[from.row];
	if (!row || row.columns.length <= 1) throw new LayoutError('column');
	return setColumns(
		page,
		from.row,
		remove(row.columns, from.column),
		remove(weights(row), from.column),
	);
}

export function columnMove(page: Page, from: Address, to: Address): Page {
	const column = columnAt(page, from);
	if (sameColumn(from, to)) return page;
	const row = page.rows[from.row];
	if (from.row === to.row)
		return rowEdit(page, from.row, {
			...row,
			columns: move(row.columns, from.column, to.column),
		});
	const without =
		row.columns.length > 1
			? columnDelete(page, from)
			: rowEdit(page, from.row, { ...row, columns: newRow().columns });
	return columnInsert(without, to, column);
}

export function widgetAt(page: Page, target: Target): Widget {
	const widget = columnAt(page, target).widgets[target.position];
	if (!widget) throw new LayoutError('widget');
	return widget;
}
export function widgetInsert(page: Page, target: Target, widget: Widget): Page {
	const column = columnAt(page, target);
	return columnEdit(page, target, {
		...column,
		widgets: insert(column.widgets, target.position, widget),
	});
}
export function widgetEdit(page: Page, target: Target, widget: Widget): Page {
	const column = columnAt(page, target);
	return columnEdit(page, target, {
		...column,
		widgets: replace(column.widgets, target.position, widget),
	});
}
export function widgetDelete(page: Page, target: Target): Page {
	const column = columnAt(page, target);
	return columnEdit(page, target, {
		...column,
		widgets: remove(column.widgets, target.position),
	});
}
export function sameColumn(a: Address, b: Address): boolean {
	return a.row === b.row && a.column === b.column;
}
// The destination is always an index in the final array, after the removal.
export function widgetMove(page: Page, from: Target, to: Target): Page {
	if (sameColumn(from, to) && from.position === to.position) return page;
	return widgetInsert(widgetDelete(page, from), to, widgetAt(page, from));
}

export function indexTargets(page: Page): Target[] {
	const list = targets(page);
	if (!originalStructure(page)) return list;
	const ordered: Target[] = [];
	for (const target of list) ordered[widgetAt(page, target).originalIndex!] = target;
	return ordered;
}

export function targetForIndex(page: Page, index: number): Target | undefined {
	return indexTargets(page)[index];
}
export function addresses(page: Page): Address[] {
	return page.rows.flatMap((r, row) => r.columns.map((_, column) => ({ row, column })));
}
/** A row reorder changes the address but keeps the selected column. */
export function columnAddress(page: Page, key?: string): Address | undefined {
	if (!key) return;
	for (const [row, item] of page.rows.entries()) {
		const column = item.columns.findIndex((cell) => cell.key === key);
		if (column !== -1) return { row, column };
	}
}
/** With no selection, toolbar widgets go in the first column of the
 * last usable row. Some older layouts also contain rows with no columns. */
export function widgetDestination(page: Page, active?: Address): Target {
	if (active) return { ...active, position: columnAt(page, active).widgets.length };
	for (let row = page.rows.length - 1; row >= 0; --row) {
		const first = page.rows[row].columns[0];
		if (first) return { row, column: 0, position: first.widgets.length };
	}
	return { row: page.rows.length, column: 0, position: 0 };
}
export function targets(page: Page): Target[] {
	return addresses(page).flatMap((addr) =>
		columnAt(page, addr).widgets.map((_, position) => ({ ...addr, position })),
	);
}

export function merge(page: Page, incoming: Page, side: Side): Page {
	if (side === 'replace') {
		const data = portable(incoming);
		return data === incoming.original ? incoming : read(data, false);
	}
	const added = incoming.rows.map(cloneRow);
	return {
		...page,
		rows: side === 'before' ? [...added, ...page.rows] : [...page.rows, ...added],
	};
}
