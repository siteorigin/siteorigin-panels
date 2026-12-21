import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
	columnEdit,
	emptyPage,
	indexTargets,
	LayoutError,
	merge,
	newRow,
	portable,
	previewLayout,
	read,
	readStored,
	recoveryLayout,
	replacement,
	rowEdit,
	rowInsert,
	widgetAt,
	widgetEdit,
	write,
} from '../editor/layout.ts';
import { orderForBlock, orderForRecord } from '../editor/block-order.ts';
import { layouts, parts } from '../editor/analysis.ts';
import { encode, unpack } from '../editor/transfer.ts';

const make = (text, grid, cell = 0) => ({
	text,
	panels_info: { class: 'WP_Widget_Text', grid, cell, widget_id: 'place-' + text },
});
const order = {
	grids: ['岬', '4'],
	grid_cells: ['main', '9', '6'],
	widgets: ['tide', '0', 'flora', '38'],
};
function historical() {
	return {
		grids: { 岬: { cells: 2, label: 'Sea' }, 4: { cells: 1, label: 'Hill' } },
		grid_cells: {
			main: { grid: '岬', weight: 0.4, opaque: 'keep' },
			9: { grid: '岬', weight: 0.6 },
			6: { grid: 4, weight: 1 },
		},
		widgets: {
			tide: make('Surf', '岬'),
			0: make('Calm', '岬'),
			flora: make('Iris', 4),
			38: make('Light', '岬', 1),
		},
		vendor: { options: { fr: {}, ar: [] }, amount: '007' },
	};
}
const location = { row: 0, column: 0, position: 1 };
const edit = (page, target = location, text = 'Dawn') => {
	const widget = widgetAt(page, target);
	return widgetEdit(page, target, { ...widget, instance: { ...widget.instance, text } });
};
function expectDense(layout) {
	for (const part of ['grids', 'grid_cells', 'widgets'])
		assert.ok(Array.isArray(layout[part]), part);
	assert.deepEqual(
		layout.grids.map((r) => r.label),
		['Sea', 'Hill'],
	);
	assert.deepEqual(
		layout.grid_cells.map((c) => c.grid),
		[0, 0, 1],
	);
	assert.deepEqual(
		layout.widgets.map((w) => w.panels_info.grid),
		[0, 0, 1, 0],
	);
	assert.deepEqual(
		layout.widgets.map((w) => w.text),
		['Surf', 'Calm', 'Iris', 'Light'],
	);
	assert.deepEqual(layout.vendor, historical().vendor);
}

test('Sparse saved collections follow PHP order and retain exact keys through text, row and cell edits', () => {
	const data = historical();
	const stored = readStored(JSON.stringify(data), JSON.stringify(order));
	assert.deepEqual(write(stored), data);
	assert.equal(widgetAt(stored, location).instance.text, 'Calm');
	assert.deepEqual(indexTargets(stored)[1], location);
	assert.deepEqual(indexTargets(stored)[2], { row: 1, column: 0, position: 0 });
	const page = edit(stored);
	const row = page.rows[0];
	const renamed = rowEdit(page, 0, { ...row, fields: { ...row.fields, label: 'Bay' } });
	const cell = row.columns[0];
	const styled = columnEdit(renamed, location, {
		...cell,
		fields: { ...cell.fields, style: { padding: '12px' } },
	});
	const expected = historical();
	expected.widgets[0].text = 'Dawn';
	expected.grids['岬'].label = 'Bay';
	expected.grid_cells.main.style = { padding: '12px' };
	assert.deepEqual(write(styled), expected);
	assert.deepEqual(write(stored), historical());
	assert.deepEqual(indexTargets(styled), indexTargets(stored));
	assert.deepEqual(write(replacement(stored, expected)), expected);
});

test('Mixed index previews, clipboard, and structural edits are complete in display order', () => {
	const page = readStored(historical(), order);
	expectDense(portable(page));
	expectDense(previewLayout(page));
	expectDense(write(unpack(encode(page)).page));
	const inserted = write(rowInsert(page, 0, newRow()));
	assert.ok(Array.isArray(inserted.grids));
	assert.deepEqual(
		inserted.widgets.map((widget) => widget.text),
		['Surf', 'Calm', 'Light', 'Iris'],
	);
	assert.deepEqual(
		inserted.widgets.map((widget) => widget.panels_info.grid),
		[1, 1, 1, 2],
	);
	assert.deepEqual(write(read(inserted)), inserted);
	const named = {
		grids: { bay: { cells: 1 } },
		grid_cells: { right: { grid: 'bay' } },
		widgets: { dawn: make('First', 'bay'), dusk: make('Last', 'bay') },
	};
	assert.deepEqual(previewLayout(readStored(named)), named);
});

test('Recovery points retain matching map keys, including edited text, and reindex stale copies for a different document', () => {
	const data = historical();
	const page = readStored(data, order);
	const updated = edit(page);
	assert.equal(recoveryLayout(data, order, updated), data);
	assert.deepEqual(write(replacement(updated, recoveryLayout(data, order, updated))), data);
	expectDense(recoveryLayout(data, order, rowInsert(updated, 0, newRow())));
	expectDense(recoveryLayout(data, order, emptyPage()));
	expectDense(recoveryLayout(data, order));
	const partial = historical();
	delete partial.widgets.flora;
	assert.throws(() => recoveryLayout(partial, order), LayoutError);
	assert.throws(() => recoveryLayout(partial, order, page), LayoutError);
});

test('A contiguous map stored in reverse order becomes a correctly ordered list at its first edit', () => {
	const data = {
		grids: { 1: { cells: 1 }, 0: { cells: 1 } },
		grid_cells: { 1: { grid: 1 }, 0: { grid: 0 } },
		widgets: { 1: make('First', 1), 0: make('Last', 0) },
	};
	const page = readStored(data, {
		grids: ['1', '0'],
		grid_cells: ['1', '0'],
		widgets: ['1', '0'],
	});
	assert.deepEqual(write(page), data);
	assert.equal(widgetAt(page, { row: 0, column: 0, position: 0 }).instance.text, 'First');
	const changed = write(edit(page, { row: 0, column: 0, position: 0 }));
	assert.deepEqual(
		changed.widgets.map((widget) => widget.text),
		['Dawn', 'Last'],
	);
	assert.deepEqual(
		changed.widgets.map((widget) => widget.panels_info.grid),
		[0, 1],
	);
	assert.ok(Array.isArray(changed.grids));
	assert.deepEqual(
		previewLayout(page).widgets.map((widget) => widget.text),
		['First', 'Last'],
	);
});

test('Fresh imports reindex complete named rows and reject gaps, duplicate hints and missing records', () => {
	const source = {
		grids: { café: { cells: 1 } },
		grid_cells: [{ grid: 'café', weight: 1 }],
		widgets: [make('Hill', 'café')],
	};
	const fresh = write(merge(emptyPage(), read(source), 'replace'));
	assert.equal(fresh.widgets[0].panels_info.grid, 0);
	assert.equal(fresh.grid_cells[0].grid, 0);
	assert.deepEqual(fresh, write(replacement(emptyPage(), source)));
	const sparse = { ...source, widgets: { 3: source.widgets[0] } };
	assert.throws(() => read(sparse), LayoutError);
	assert.throws(() => unpack(sparse), LayoutError);
	assert.throws(() => replacement(emptyPage(), sparse), LayoutError);
	assert.equal(readStored(sparse).rows.length, 1);
	for (const hints of [
		['x', 'x'],
		['tide', '0', '0', '38'],
		['tide', '0', 'unknown', '38'],
	]) {
		const stored = readStored(historical(), { widgets: hints });
		assert.deepEqual(write(stored), historical());
		assert.equal(indexTargets(stored).length, 4);
	}
	const missing = historical();
	delete missing.grid_cells.main;
	assert.throws(() => readStored(missing, order), LayoutError);
});

test('Reindex nested object and JSON layouts without assigning an ID or rewriting unknown widget values', () => {
	const child = historical();
	const empty = '""';
	const prior = '{"grids":[],"grid_cells":[],"widgets":[],"extension":[true,null]}';
	const invalid = '{"grid_cells":[],"widgets":[{"oops":true}]}';
	for (const stored of [child, JSON.stringify(child), JSON.stringify(JSON.stringify(child))]) {
		const data = {
			grids: { south: { cells: 1 } },
			grid_cells: [{ grid: 'south' }],
			widgets: [
				{
					builder_id: 'nested-bay',
					panels_data: stored,
					panels_info: {
						class: 'SiteOrigin_Panels_Widgets_Layout',
						grid: 'south',
						cell: 0,
					},
					attachments: [
						{ panels_data: empty },
						{ panels_data: invalid },
						{ panels_data: prior },
					],
				},
			],
		};
		const original = JSON.stringify(data);
		const page = readStored(data, { nested: { 0: order } });
		const result = portable(page).widgets[0];
		assert.equal(result.builder_id, 'nested-bay');
		assert.equal('widget_id' in result.panels_info, false);
		assert.deepEqual(result.attachments, data.widgets[0].attachments);
		let before = stored,
			after = result.panels_data;
		while (typeof before === 'string') {
			assert.equal(typeof after, 'string');
			before = JSON.parse(before);
			after = JSON.parse(after);
		}
		expectDense(after);
		assert.equal(JSON.stringify(write(page)), original);
	}
});

test('A stable builder ID outranks a moved position when resolving original block order', () => {
	const entries = [null, { builderId: 'dawn', order }, { order: { widgets: ['last'] } }];
	const positions = ['native', 'dawn', 'other', 'final'];
	const store = {
		getClientIdsWithDescendants: () => positions,
		getBlockName: (id) =>
			id === 'native' ? 'core/paragraph' : 'siteorigin-panels/layout-block',
		getBlock: (id) => ({ attributes: { builder_id: id === 'dawn' ? 'dawn' : undefined } }),
	};
	assert.equal(orderForBlock(entries, store, 'dawn'), order);
	assert.equal(orderForBlock(entries, store, 'other'), undefined);
	assert.deepEqual(orderForBlock(entries, store, 'final'), { widgets: ['last'] });
});

test('An anonymous duplicate keeps the original map order even if the next record uses the same keys', () => {
	const source = historical();
	const reverse = { ...order, widgets: order.widgets.toReversed() };
	const entries = [{ order }, { order: reverse }];
	assert.equal(orderForRecord(entries, 0, undefined, source), order);
	assert.equal(orderForRecord(entries, 1, undefined, source), order);
	assert.equal(orderForRecord(entries, 1, undefined, structuredClone(source)), reverse);
	assert.equal(
		orderForRecord(entries, 1, undefined, { grids: [], grid_cells: [], widgets: [] }),
		undefined,
	);
});

test('Analysis retains mixed-key order across hidden and visible block occurrences', () => {
	const hidden = JSON.stringify({
		panelsData: historical(),
		siteoriginPremium: { disable_logged_out: true },
	});
	const visible = JSON.stringify({ panelsData: historical() });
	const document = parts(
		'<!-- wp:siteorigin-panels/layout-block ' +
			hidden +
			' /--><!-- wp:siteorigin-panels/layout-block ' +
			visible +
			' /-->',
		[{ order: { ...order, widgets: order.widgets.toReversed() } }, { order }],
	);
	const [none, kept] = layouts(document);
	assert.equal(none.layout, undefined);
	expectDense(kept.layout);
});

test('An ordinary outer layout carries a nested map in its stored order through the clipboard', () => {
	const source = {
		grids: [{ cells: 1 }],
		grid_cells: [{ grid: 0 }],
		widgets: [
			{
				panels_data: historical(),
				builder_id: 'inner',
				panels_info: { class: 'SiteOrigin_Panels_Widgets_Layout', grid: 0, cell: 0 },
			},
		],
	};
	const page = readStored(source, { nested: { 0: order } });
	const imported = unpack(encode(page)).page;
	expectDense(write(imported).widgets[0].panels_data);
	assert.deepEqual(write(page), source);
});
