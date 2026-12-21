import { current, type History } from './history.ts';
import { extensionModel, type Scope } from './extensions.ts';
import {
	record,
	targets,
	widgetAt,
	widgetEdit,
	type Data,
	type Page,
	type Target,
} from './layout.ts';
import { editable, type Supports } from './supports.ts';

const { useLayoutEffect, useRef } = wp.element;

// The grid owns one direct child per row. An extension may also insert
// controls between rows, so verify the index before using the fast path.
function rowElement(scope: Scope, index: number) {
	const grid = scope.grid.current;
	if (!grid) return null;
	const child = grid.children[index] as HTMLElement | undefined;
	return child?.getAttribute('data-so-row-index') === String(index)
		? child
		: grid.querySelector<HTMLElement>('[data-so-row-index="' + index + '"]');
}

function widgetView(scope: Scope, key: string) {
	function cell() {
		const location = scope.resolve?.(key);
		if (!location) return;
		const {
			page,
			address: { row: index, column },
		} = location;
		const row = rowElement(scope, index);
		const el =
			row?.querySelector<HTMLElement>('[data-so-column-index="' + column + '"]') || null;
		return {
			el,
			$el: el ? window.jQuery?.(el) : undefined,
			model: extensionModel(page.rows[index].columns[column].fields),
			row: { el: row, builder: scope.owner },
		};
	}
	const model = extensionModel(
		() => {
			const location = scope.resolve?.(key);
			if (!location) return {};
			const { page, address } = location;
			const item = widgetAt(page, address);
			return {
				...item.info,
				grid: page.rows[address.row].id ?? address.row,
				cell: address.column,
				cell_index: address.position,
				id: item.info.id ?? address.position,
				values: item.instance,
			};
		},
		(changes) => scope.update?.(key, changes),
	);
	return {
		get el() {
			const position = scope.resolve?.(key)?.address.position;
			return position === undefined
				? null
				: cell()?.el?.querySelector<HTMLElement>(
						'[data-so-widget-index="' + position + '"]',
					) || null;
		},
		get $el() {
			return this.el ? window.jQuery?.(this.el) : undefined;
		},
		get cell() {
			return cell();
		},
		builder: scope.owner,
		model,
	};
}

function announceMoves(scope: Scope, previous: Page | null, page: Page) {
	const rows = scope.interested('row_added');
	const widgets = scope.interested('widget_added');
	const after = scope.interested('after_user_adds_widget');
	const moved = scope.interested('widget_sortable_move');
	const inserted = new Set(scope.inserted);
	scope.inserted.clear();
	const trackWidgets = widgets || moved || (after && inserted.size > 0);
	if (!rows && !trackWidgets) return;
	const priorRows = rows ? new Set(previous?.rows.map((row) => row.key)) : null;
	const positions = new Map<string, { column: string; position: number }>();
	if (trackWidgets)
		for (const row of previous?.rows || [])
			for (const column of row.columns)
				column.widgets.forEach((item, position) =>
					positions.set(item.key, { column: column.key, position }),
				);
	let reordered = false;
	let count = 0;
	let added = 0;
	page.rows.forEach((row, index) => {
		if (priorRows && !priorRows.has(row.key)) {
			const el = rowElement(scope, index);
			scope.emit('row_added', {
				el,
				$el: el ? window.jQuery?.(el) : undefined,
				model: extensionModel({ ...row.fields, cells: row.columns.length }),
				builder: scope.owner,
			});
		}
		if (!trackWidgets) return;
		row.columns.forEach((cell) => {
			cell.widgets.forEach((widget, position) => {
				count++;
				const prior = positions.get(widget.key);
				if (prior) {
					if (prior.column !== cell.key || prior.position !== position) reordered = true;
					return;
				}
				added++;
				if (!widgets && !inserted.has(widget.key)) return;
				const view = widgetView(scope, widget.key);
				if (widgets) scope.emit('widget_added', view);
				if (inserted.has(widget.key)) scope.emit('after_user_adds_widget', view.model);
			});
		});
	});
	if (moved && reordered && !added && count === positions.size)
		scope.emit('widget_sortable_move');
}

/** Bind event views after React commits, when the new controls exist. */
export function useViewEvents(
	scope: Scope,
	history: History | null,
	supports: Supports,
	apply: (page: Page, label: string) => void,
) {
	const previous = useRef<Page | null>(null);
	const page = history ? current(history) : null;
	useLayoutEffect(() => {
		const root = scope.root.current;
		if (!root) return;
		const original = scope.owner.el;
		if (!original) {
			scope.owner.el = root;
			scope.owner.$el = window.jQuery?.(root);
		}
		const observer = new ResizeObserver(() => {
			if (scope.interested('builder_resize')) scope.emit('builder_resize');
		});
		observer.observe(root);
		scope.emit('builder_rendered');
		return () => {
			observer.disconnect();
			if (!original) {
				scope.owner.el = undefined;
				scope.owner.$el = undefined;
			}
		};
	}, [scope, !!page]);
	useLayoutEffect(() => {
		if (!page) return;
		let locations: Map<string, Target> | undefined;
		scope.resolve = (key: string) => {
			locations ??= new Map(targets(page).map((at) => [widgetAt(page, at).key, at]));
			const address = locations.get(key);
			return address ? { page, address } : undefined;
		};
		scope.update = (key: string, changes: Data) => {
			// Resolve the identity again. A retained reference must never
			// update a replacement widget that happens to occupy the same slot.
			const address = scope.resolve?.(key)?.address;
			if (!address) return;
			const item = widgetAt(page, address);
			if (!editable(item, supports)) return;
			const instance = record(changes.values) ? changes.values : item.instance;
			const info = { ...item.info };
			if (typeof changes.label === 'string') info.label = changes.label;
			if (supports.addWidget && record(changes.style)) info.style = changes.style;
			if (JSON.stringify([item.instance, item.info]) === JSON.stringify([instance, info]))
				return;
			apply(
				widgetEdit(page, address, { ...item, instance, info }),
				wp.i18n.__('Edit widget', 'siteorigin-panels'),
			);
		};
		return () => {
			scope.update = null;
			scope.resolve = null;
		};
	});
	useLayoutEffect(() => {
		const prior = previous.current;
		previous.current = page;
		if (!page) {
			scope.emit(
				'load_panels_data_failed',
				Error(wp.i18n.__('This layout could not be read.', 'siteorigin-panels')),
			);
			return;
		}
		if (!prior || scope.loading) scope.emit('load_panels_data');
		scope.loading = false;
		if (prior !== page) announceMoves(scope, prior, page);
	}, [page, scope]);
}
