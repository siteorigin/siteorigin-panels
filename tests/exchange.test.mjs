import { test } from 'node:test';
import assert from 'node:assert/strict';
import { exchange } from '../editor/exchange.ts';
import { read, write, emptyPage, widgetAt } from '../editor/layout.ts';

const origin = { row: 0, column: 0, position: 0 };
function sample(name = 'delta', widget = 'route', builder = 'forum') {
	return read({
		context: name,
		grids: { [name]: { cells: 1, style: { padding: '5px' } } },
		grid_cells: [{ grid: name, index: 0, weight: 1, style: { id: name } }],
		widgets: [
			{
				builder_id: builder,
				panels_data: { grids: [], grid_cells: [], widgets: [], custom: [3] },
				panels_info: {
					grid: name,
					cell: 0,
					id: 0,
					class: 'SiteOrigin_Panels_Widgets_Layout',
					widget_id: widget,
				},
			},
			{
				text: 'One',
				info: {
					grid: name,
					cell: 0,
					id: 1,
					class: 'WP_Widget_Text',
					widget_id: widget + '-1',
				},
			},
		],
	});
}
test('Moving a complete group into an empty block preserves data and keeps both documents independent', () => {
	for (const kind of ['row', 'column', 'widget']) {
		const source = sample(),
			recipient = emptyPage();
		const pair = exchange(source, recipient, kind, origin, origin, false);
		const before = write(pair.source),
			after = write(pair.recipient);
		assert.equal(before.context, 'delta');
		assert.equal(after.context, undefined);
		assert.equal(after.widgets[0].builder_id, 'forum');
		assert.equal(after.widgets[0].panels_info.widget_id, 'route');
		assert.equal(after.widgets.length + before.widgets.length, 2);
		assert.deepEqual(write(read(before)), before);
		assert.deepEqual(write(read(after)), after);
		if (kind === 'row') assert.equal(after.grids.delta.style.padding, '5px');
		if (kind === 'column') {
			assert.equal(before.grid_cells.length, 1);
			assert.equal(before.grid_cells[0].style, undefined);
			assert.equal(after.grid_cells[0].style.id, 'delta');
		}
		after.widgets[0].panels_data.custom.push(4);
		assert.deepEqual(widgetAt(source, origin).instance.panels_data.custom, [3]);
		assert.equal(write(source).widgets.length, 2);
		assert.equal(write(recipient).widgets.length, 0);
	}
});

test('Repeated transfers keep named grids and duplicate identifiers distinct', () => {
	for (const copy of [true, false])
		for (const kind of ['row', 'column', 'widget']) {
			const source = sample(),
				recipient = sample();
			const pair = exchange(source, recipient, kind, origin, origin, copy);
			const stored = write(pair.recipient);
			const keys = stored.widgets.map((item) => (item.panels_info || item.info).widget_id);
			assert.equal(new Set(keys).size, keys.length);
			assert.equal(
				new Set(
					stored.widgets.filter((item) => item.builder_id).map((item) => item.builder_id),
				).size,
				2,
			);
			assert.equal(Object.keys(stored.grids).length, kind === 'row' ? 2 : 1);
			assert.equal(stored.grids.delta.style.padding, '5px');
			assert.equal(write(pair.source).widgets.length, copy ? 2 : kind === 'widget' ? 1 : 0);
			assert.deepEqual(write(read(stored)), stored);
			if (copy) {
				const duplicate = exchange(source, pair.recipient, kind, origin, origin, true);
				const items = duplicate.recipient.rows.flatMap((row) => [
					row,
					...row.columns,
					...row.columns.flatMap((column) => column.widgets),
				]);
				assert.equal(new Set(items.map((item) => item.key)).size, items.length);
				assert.equal(source, pair.source);
			}
		}
});

test('A rejected destination or locked widget never removes its original group', () => {
	for (const kind of ['row', 'column', 'widget']) {
		const source = sample(),
			recipient = sample('falls', 'water', 'shell');
		const before = structuredClone(write(source)),
			after = structuredClone(write(recipient));
		assert.throws(() =>
			exchange(source, recipient, kind, origin, { ...origin, row: 6 }, false),
		);
		assert.deepEqual(write(source), before);
		assert.deepEqual(write(recipient), after);
		widgetAt(source, origin).info.read_only = '1';
		for (const copy of [true, false])
			assert.throws(() => exchange(source, recipient, kind, origin, origin, copy), /locked/);
		assert.equal(write(source).widgets.length, 2);
		assert.deepEqual(write(recipient), after);
	}
});
