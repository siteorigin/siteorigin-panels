import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
	decode,
	encodedLike,
	portable,
	readStored,
	widgetAt,
	widgetEdit,
	write,
} from '../editor/layout.ts';
import { asChild, hiddenInRow, nestedView } from '../editor/nested.ts';
import { layoutClass } from '../editor/widget-class.ts';
import { encode, unpack } from '../editor/transfer.ts';

const layout = (widgets) => ({
	grids: [{ cells: 1 }],
	grid_cells: [{ grid: 0, weight: 1 }],
	widgets,
});
const place = (id, className = 'WP_Widget_Text') => ({
	class: className,
	grid: 0,
	cell: 0,
	widget_id: id,
});
const hidden = { text: 'Dormant content', info: place('old'), extra: { choice: false, count: 0 } };
const current = {
	text: 'Visible',
	panels_info: place('current'),
	info: { additional: 'private setting' },
};
const nested = (data) => ({ panels_info: place('nested', layoutClass), panels_data: data });
const pageHasHidden = (data) => readStored(data).rows.some(hiddenInRow);

test('Historic info stays visible at the page root and hidden only after a genuine Layout Builder boundary', () => {
	const old = layout([hidden, current]);
	assert.equal(pageHasHidden(old), false);
	assert.equal(pageHasHidden(layout([{ ...current, panels_data: old }])), false);
	assert.equal(pageHasHidden(layout([nested(layout([current]))])), false);
	assert.equal(nestedView(layout([current])), undefined);
	assert.equal(pageHasHidden(layout([nested(old)])), true);
	const inner = layout([{ ...hidden, panels_info: null }, current]);
	const deep = layout([nested(layout([nested(JSON.stringify(JSON.stringify(inner)))]))]);
	assert.equal(pageHasHidden(deep), true);
	const view = nestedView(inner);
	assert.deepEqual(view.value.widgets, [current]);
	assert.deepEqual(view.restore(view.value), inner);
	assert.equal(nestedView('not JSON'), undefined);
	assert.equal(nestedView(layout([{ ...hidden, info: { ...hidden.info, cell: 1 } }])), undefined);
});

test('A nested editor sees only visible sibling instances and reinserts changes into their original ordered slots', () => {
	const record = layout({
		7: { ...current, text: 'Second' },
		10: { ...hidden, info: place('old-map') },
		first: { ...current, text: 'First', panels_info: place('first') },
		last: hidden,
	});
	const hint = {
		widgets: ['first', '10', '7', 'last'],
		nested: { 7: { widgets: ['seven'] }, first: { widgets: ['one'] } },
	};
	const view = nestedView(JSON.stringify(record), hint);
	assert.deepEqual(
		view.value.widgets.map((item) => item.text),
		['First', 'Second'],
	);
	assert.deepEqual(view.order.nested, { 0: hint.nested.first, 1: hint.nested['7'] });
	const page = readStored(view.value, view.order);
	const target = { row: 0, column: 0, position: 1 };
	const original = widgetAt(page, target);
	const updated = widgetEdit(page, target, {
		...original,
		instance: { ...original.instance, text: 'After an edit' },
	});
	const saved = view.restore(write(updated));
	assert.deepEqual(saved, {
		...record,
		widgets: { ...record.widgets, 7: { ...record.widgets[7], text: 'After an edit' } },
	});
	assert.deepEqual(view.restore(write(page)), record);
	assert.throws(() => view.restore(layout([])), /position/);
	assert.throws(() => view.restore(layout([hidden, current])), /widget/);
	assert.deepEqual(nestedView(layout([hidden])).value.widgets, []);
});

test('Copying an affected row, column, widget or document carries hidden placements without making them visible', () => {
	const original = layout([nested(JSON.stringify(layout([hidden, current])))]);
	const page = readStored(original);
	const row = page.rows[0];
	const col = row.columns[0];
	for (const part of [page, row, col, col.widgets[0]]) {
		const transfer = unpack(encode(part));
		assert.ok(transfer.page.rows.some(hiddenInRow));
		const child = portable(transfer.page).widgets[0].panels_data;
		assert.deepEqual(decode(child), layout([hidden, current]));
	}
});

test('Visible page content pasted into a nested pane retains visibility without restoring a deeper level', () => {
	const source = layout([hidden, current, nested(layout([hidden]))]);
	const child = asChild(source);
	assert.ok(child.widgets[0].panels_info);
	assert.equal(child.widgets[0].info, undefined);
	assert.deepEqual(child.widgets[0].extra, hidden.extra);
	assert.deepEqual(child.widgets[2].panels_data, layout([hidden]));
	assert.equal(asChild(child), child);
	assert.equal(source.widgets[0], hidden);
	assert.equal(nestedView(child), undefined);
	for (const wrap of [
		(value) => value,
		JSON.stringify,
		(value) => JSON.stringify(JSON.stringify(value)),
	])
		assert.deepEqual(encodedLike(wrap(source), child), wrap(child));
});
