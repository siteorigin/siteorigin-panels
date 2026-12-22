import {
	cloneWidget,
	detached,
	LayoutError,
	merge,
	read,
	readStored,
	record,
	replacement,
	write,
	type Column,
	type Data,
	type Layout,
	type Page,
	type Row,
	type Side,
	type Widget,
} from './layout.ts';
import { validWidgetClass } from './widget-class.ts';

export const standaloneForm = 'form.siteorigin-panels-builder-form';

export const layoutPosition = Object.freeze({
	BEFORE: 'before',
	AFTER: 'after',
	REPLACE: 'replace',
});

export function isValidLayoutPosition(value: unknown): value is Side {
	return value === 'before' || value === 'after' || value === 'replace';
}

// Existing extension callers omit the position to replace the whole page.
// An explicit insertion must never discard the surrounding document.
export function placeLayout(page: Page, source: unknown, side?: Side): Page {
	const value = detached(source);
	if (side !== 'before' && side !== 'after') return replacement(page, value);
	const incoming = read(value);
	return incoming.rows.length ? merge(page, incoming, side) : page;
}

export function concatPanelsData(first: unknown, second: unknown) {
	return write(placeLayout(read(detached(first)), second, 'after'));
}

// Some extensions construct a temporary builder, copy a menu selection into
// it and export the result. Keep that scratch document separate from the
// active layout, its history and its WordPress form.
type Kind = 'row' | 'cell' | 'widget';
type Selection = () => { siteorigin: string; content: Layout };
const selections = new WeakMap<object, Selection>();

export function bindSelection(model: object, snapshot: Selection) {
	selections.set(model, snapshot);
}

function widgetData(item: Widget) {
	const { grid, cell, id, ...info } = item.info;
	return {
		missing: false,
		raw: false,
		read_only: false,
		style: {},
		...info,
		values: item.instance,
	};
}
function cellData(item: Column) {
	return { ...item.fields, widgets: item.widgets.map(widgetData) };
}
function rowData(item: Row) {
	return { ...item.fields, cells: item.columns.map(cellData) };
}

function serialize(model: unknown) {
	const snapshot = record(model) && selections.get(model);
	if (!snapshot) return detached(model);
	const { siteorigin, content } = snapshot();
	const rows = readStored(content).rows;
	if (siteorigin === 'layout') return { rows: rows.map(rowData) };
	if (siteorigin === 'row') return rowData(rows[0]);
	const column = rows[0].columns[0];
	return siteorigin === 'column' ? cellData(column) : widgetData(column.widgets[0]);
}

class Parts {
	readonly models: Part[] = [];
	readonly kind: Kind;
	constructor(kind: Kind, entries: unknown = [], duplicate = false) {
		this.kind = kind;
		if (!Array.isArray(entries)) throw new LayoutError('collection');
		for (const entry of entries) this.models.push(new Part(kind, entry, duplicate));
	}
	get length() {
		return this.models.length;
	}
	at(index: number) {
		return this.models[index < 0 ? this.models.length + index : index];
	}
	add(input: Part | Data) {
		const item = input instanceof Part ? input : new Part(this.kind, input);
		if (item.kind !== this.kind) throw new LayoutError('collection');
		if (!this.models.includes(item)) this.models.push(item);
		return item;
	}
	each(callback: (item: Part, index: number) => void) {
		this.models.forEach(callback);
	}
	toJSON() {
		return this.models.map((item) => item.toJSON());
	}
}

class Part {
	readonly kind: Kind;
	attributes: Data;
	constructor(kind: Kind, source: unknown, duplicate = false) {
		this.kind = kind;
		if (!record(source)) throw new LayoutError('object');
		if (kind === 'row') {
			const { cells, ...attrs } = source;
			this.attributes = {
				style: {},
				...detached(attrs),
				cells: new Parts('cell', cells, duplicate),
			};
		} else if (kind === 'cell') {
			const { widgets, ...attrs } = source;
			this.attributes = {
				style: {},
				...detached(attrs),
				widgets: new Parts('widget', widgets, duplicate),
			};
		} else {
			const { values, missing, ...info } = source;
			if (!validWidgetClass(info.class) || !record(values)) throw new LayoutError('widget');
			const original: Widget = {
				key: '',
				instance: values,
				placement: 'panels_info',
				info: { ...info, class: info.class },
			};
			this.attributes = duplicate ? widgetData(cloneWidget(original)) : detached(source);
		}
	}
	get(key: string) {
		return Object.prototype.hasOwnProperty.call(this.attributes, key)
			? this.attributes[key]
			: undefined;
	}
	set(key: string | Data, value?: unknown) {
		const changes = typeof key === 'string' ? { [key]: value } : key;
		this.attributes = { ...this.attributes, ...detached(changes) };
		return this;
	}
	toJSON() {
		return detached(this.attributes);
	}
}

function unserialize(data: unknown, type: string) {
	switch (type) {
		case 'row-model':
			return new Part('row', data, true);
		case 'cell-model':
			return new Part('cell', data, true);
		case 'widget-model':
			return new Part('widget', data, true);
		case 'cell-collection':
			return new Parts('cell', data, true);
		case 'widget-collection':
			return new Parts('widget', data, true);
		default:
			throw new LayoutError('model');
	}
}

class ScratchBuilder {
	readonly layoutPosition = layoutPosition;
	readonly isValidLayoutPosition = isValidLayoutPosition;
	readonly concatPanelsData = concatPanelsData;
	private rows = new Parts('row');
	private extra: Data = {};
	get(key: string) {
		if (key === 'rows') return this.rows;
		if (key === 'data') return this.getPanelsData();
	}
	addRow(attributes: Data = {}, cells: Data[] = [{ weight: 1 }]) {
		return this.rows.add({ ...attributes, cells });
	}
	loadPanelsData(source: unknown, position?: Side) {
		const page =
			position === 'before' || position === 'after'
				? placeLayout(read(this.getPanelsData()), source, position)
				: read(detached(source));
		if (page.rows.some((row) => !row.columns.length)) throw new LayoutError('column');
		this.rows = new Parts('row', page.rows.map(rowData));
		this.extra = page.extra;
	}
	getPanelsData(): Layout {
		const grids: Data[] = [];
		const grid_cells: Data[] = [];
		const widgets: Data[] = [];
		for (const [grid, row] of this.rows.toJSON().entries()) {
			const { cells, ...settings } = row;
			if (!Array.isArray(cells) || !cells.length) throw new LayoutError('column');
			grids.push({ ...settings, cells: cells.length });
			for (const [cell, column] of cells.entries()) {
				if (!record(column)) throw new LayoutError('column');
				const { widgets: items, ...properties } = column;
				if (!Array.isArray(items)) throw new LayoutError('widget');
				grid_cells.push({ ...properties, grid, index: cell });
				for (const [position, item] of items.entries()) {
					if (!record(item)) throw new LayoutError('widget');
					const { values, missing, read_only, ...info } = item;
					if (!record(values)) throw new LayoutError('widget');
					if (read_only) info.read_only = read_only;
					if ('cell_index' in info) info.cell_index = position;
					if ('widget_index' in info) info.widget_index = widgets.length;
					const panels_info = { ...info, grid, cell, id: widgets.length };
					widgets.push({ ...values, panels_info });
				}
			}
		}
		const result = { ...detached(this.extra), grids, grid_cells, widgets };
		read(result);
		return result;
	}
}

export const model = { builder: ScratchBuilder };
export const helpers = { serialize: { serialize, unserialize } };
