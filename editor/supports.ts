import { bool, fields, record, type Data, type Page, type Row, type Widget } from './layout.ts';

const features = [
	'addRow',
	'editRow',
	'moveRow',
	'deleteRow',
	'addWidget',
	'editWidget',
	'moveWidget',
	'deleteWidget',
	'prebuilt',
	'history',
	'liveEditor',
	'revertToEditor',
] as const;

export type Supports = Record<(typeof features)[number], boolean>;
export type Feature = keyof Supports | 'rowAction' | 'widgetAction';

export function supportsFeature(values: Supports, feature: Feature) {
	if (feature === 'rowAction') return values.addRow || values.editRow || values.deleteRow;
	if (feature === 'widgetAction')
		return values.addWidget || values.editWidget || values.deleteWidget;
	return values[feature];
}

/** A missing setting keeps its historical default of true. */
export function permissions(value?: unknown): Supports {
	const options = fields(value);
	return Object.fromEntries(
		features.map((key) => [key, !(key in options) || bool(options[key])]),
	) as Supports;
}

/** Older Layout Builder widgets include an encoded array directly on each
 * pane. PHP serializes its empty options map as [] as well as {}. */
export function panePermissions(value: unknown): Supports | null {
	if (typeof value === 'string') {
		try {
			value = JSON.parse(value);
		} catch {
			return null;
		}
	}
	if (Array.isArray(value) && !value.length) return permissions();
	return record(value) ? permissions(value) : null;
}

export const readOnly = Object.fromEntries(features.map((key) => [key, false])) as Supports;

export type EditingMode = 'default' | 'contentOnly' | 'disabled';
type BlockStore = {
	getBlockAttributes?: (id: string) => Data | null;
	getBlockParents?: (id: string) => string[];
	getBlockEditingMode?: (id: string) => string;
	getTemplateLock?: (id: string) => false | string;
	canEditBlock?: (id: string) => boolean;
};

/** Block placement locks (move/remove and templateLock=all) still allow
 * authors to edit the content. An edit lock on the surrounding Group also
 * covers its children, although canEditBlock only inspects the child. */
export function layoutEditingMode(blocks: BlockStore, id: string): EditingMode {
	const mode = blocks.getBlockEditingMode?.(id);
	if (mode === 'disabled') return mode;
	const parents = blocks.getBlockParents?.(id) ?? [];
	for (const key of [id, ...parents]) {
		const attrs = blocks.getBlockAttributes?.(key);
		if (blocks.canEditBlock?.(key) === false || bool(fields(attrs?.lock).edit))
			return 'disabled';
		if (key === id && fields(fields(attrs?.metadata).bindings).panelsData) return 'disabled';
	}
	// On older WordPress versions there is no editing mode selector. These
	// versions can still open a template written by a newer installation.
	if (!mode && parents.some((key) => blocks.getTemplateLock?.(key) === 'contentOnly'))
		return 'disabled';
	return mode === 'contentOnly' ? mode : 'default';
}

export function inMode(settings: Supports, mode: EditingMode): Supports {
	if (mode === 'default') return settings;
	if (mode === 'disabled') return { ...readOnly };
	const { editWidget, history, liveEditor } = settings;
	return { ...readOnly, editWidget, history, liveEditor };
}

export function editable(widget: Widget, supports: Supports): boolean {
	return supports.editWidget && !bool(widget.info.read_only);
}

/** Inserting or deleting a populated row changes its widgets as well.
 * Use the same permissions in the row dialog and on the canvas. */
export function rowCommands(row: Row, supports: Supports) {
	const empty = row.columns.every((column) => column.widgets.length === 0);
	return {
		duplicate: supports.addRow && (empty || supports.addWidget),
		remove:
			supports.deleteRow &&
			(empty ||
				(supports.deleteWidget &&
					row.columns.every((column) =>
						column.widgets.every((widget) => !bool(widget.info.read_only)),
					))),
	};
}

// Keep relative order when inserts or deletions alone are permitted.
function order(before: { key: string }[], after: { key: string }[]): boolean {
	const offsets = new Map(before.map(({ key }, i) => [key, i]));
	let last = -1;
	for (const item of after) {
		const index = offsets.get(item.key);
		if (index === undefined) continue;
		if (index <= last) return false;
		last = index;
	}
	return true;
}

function widgets(page: Page) {
	const table = new Map<string, { widget: Widget; column: string }>();
	for (const row of page.rows)
		for (const column of row.columns)
			for (const widget of column.widgets)
				table.set(widget.key, { widget, column: column.key });
	return table;
}

/** Extensions, clipboard operations and command calls can skip the toolbar.
 * Check those mutations against the same rules. PHP enforces the template
 * independently when saving a post. */
export function allowedChange(before: Page, after: Page, supports: Supports): boolean {
	const original = new Map(before.rows.map((row) => [row.key, row]));
	const proposed = new Map(after.rows.map((row) => [row.key, row]));
	if (!supports.moveRow && !order(before.rows, after.rows)) return false;
	if (!supports.deleteRow && before.rows.some((row) => !proposed.has(row.key))) return false;
	for (const row of after.rows) {
		const previous = original.get(row.key);
		if (!previous) {
			if (!supports.addRow) return false;
			continue;
		}
		if (
			!supports.editRow &&
			(previous.fields !== row.fields ||
				previous.columns.length !== row.columns.length ||
				row.columns.some((column, index) => {
					const old = previous.columns[index];
					return column.key !== old.key || column.fields !== old.fields;
				}))
		)
			return false;
		if (!supports.moveWidget) {
			const columns = new Map(previous.columns.map((column) => [column.key, column]));
			for (const column of row.columns) {
				const old = columns.get(column.key);
				if (old && !order(old.widgets, column.widgets)) return false;
			}
		}
	}

	const old = widgets(before);
	const next = widgets(after);
	for (const [key, { widget, column }] of old) {
		const updated = next.get(key);
		const locked = bool(widget.info.read_only);
		if (!updated) {
			if (!supports.deleteWidget || locked) return false;
			continue;
		}
		if (updated.column !== column && (!supports.moveWidget || locked)) return false;
		if (updated.widget === widget) continue;
		if (!editable(widget, supports)) return false;
		// CPT template settings own names, styling and placement. An instance
		// edit can still update the raw flag used during widget validation.
		if (!supports.addWidget) {
			const { raw: _before, ...from } = widget.info;
			const { raw: _after, ...to } = updated.widget.info;
			if (JSON.stringify(from) !== JSON.stringify(to)) return false;
		}
	}
	if (!supports.addWidget) for (const key of next.keys()) if (!old.has(key)) return false;
	return true;
}

/**
 * A saved template's internal keys are session-local. For a locked template,
 * the only recoverable data is the editable instance in each matching slot.
 * Never substitute a new layout skeleton, widget ID or read-only instance.
 */
export function recoveryPage(before: Page, copy: Page, supports: Supports): Page | null {
	if (allowedChange(before, copy, supports)) return copy;
	if (supports.addWidget || supports.addRow || before.rows.length !== copy.rows.length)
		return null;
	let matches = true;
	const rows = before.rows.map((row, i) => {
		const next = copy.rows[i];
		if (row.id !== next.id || row.columns.length !== next.columns.length) {
			matches = false;
			return row;
		}
		const columns = row.columns.map((column, j) => {
			const target = next.columns[j];
			if (column.widgets.length !== target.widgets.length) {
				matches = false;
				return column;
			}
			const items = column.widgets.map((widget, k) => {
				const other = target.widgets[k];
				if (
					widget.info.class !== other.info.class ||
					widget.info.widget_id !== other.info.widget_id
				) {
					matches = false;
					return widget;
				}
				if (!editable(widget, supports)) return widget;
				return {
					...widget,
					instance: other.instance,
					info: { ...widget.info, raw: other.info.raw },
				};
			});
			return { ...column, widgets: items };
		});
		return { ...row, columns };
	});
	const restored = { ...before, rows };
	return matches && allowedChange(before, restored, supports) ? restored : null;
}
