import { test } from 'node:test';
import {
	allowedChange,
	editable,
	panePermissions,
	permissions,
	supportsFeature,
	recoveryPage,
} from '../editor/supports.ts';
import assert from 'node:assert/strict';
import * as graph from '../editor/layout.ts';
import * as replay from '../editor/history.ts';

const seed = () => ({
	layoutId: 'custom',
	grids: [
		{ cells: 2, label: 'Features', style: { padding: '1em', show: 'weekends' } },
		{ cells: 1 },
	],
	grid_cells: [
		{ grid: 0, index: 0, weight: 0.7, style: { class: 'intro' } },
		{ grid: 0, index: 1, weight: 0.3 },
		{ grid: 1, index: 0, weight: 1 },
	],
	widgets: [
		{
			text: 'One',
			opaque: { x: 7 },
			panels_info: { class: 'Test_First', grid: 0, cell: 0, id: 0, widget_id: 'abc' },
		},
		{
			text: 'Two',
			items: [{ nested: 'x' }],
			panels_info: { class: 'Test_Second', grid: 0, cell: 0, id: 1, widget_id: 'def' },
		},
		{
			text: 'Three',
			info: {
				class: 'Test_Third',
				grid: 1,
				cell: 0,
				id: 2,
				widget_id: 'ghi',
				label: 'Third title',
			},
		},
	],
});
const first = { row: 0, column: 0, position: 0 };
const last = { row: 1, column: 0, position: 0 };
const noDrop = (page) => {
	const stored = graph.write(page);
	assert.deepEqual(stored.widgets.map((w) => w.text).sort(), ['One', 'Three', 'Two']);
	assert.equal(new Set(stored.widgets.map((w) => (w.info || w.panels_info).widget_id)).size, 3);
	assert.deepEqual(graph.write(graph.read(stored)), stored);
};

test('loading, doubly encoded exports and no-op saves preserve the input exactly', () => {
	const data = seed();
	for (const raw of [
		data,
		JSON.stringify(data),
		JSON.stringify(JSON.stringify(data)),
		'\ufeff' + JSON.stringify(data),
	]) {
		assert.deepEqual(graph.write(graph.read(raw)), data);
	}
	const { widgets, ...without } = data;
	assert.deepEqual(graph.write(graph.read(without)), { ...without, widgets: [] });
	for (const placeholder of [{}, [], false])
		assert.deepEqual(graph.write(graph.read(placeholder)), {
			grids: [],
			grid_cells: [],
			widgets: [],
		});
	for (const file of [{}, [], false])
		assert.throws(() => graph.read(file, false), graph.LayoutError);
});

test('Toolbar placement follows a selected column and otherwise uses the last usable row', () => {
	const page = graph.read(seed());
	const column = page.rows[0].columns[1];
	const destination = (layout) =>
		graph.widgetDestination(layout, graph.columnAddress(layout, column.key));
	assert.deepEqual(graph.widgetDestination(page), { ...last, position: 1 });
	assert.deepEqual(destination(page), { row: 0, column: 1, position: 0 });
	const moved = graph.rowMove(page, 0, 1);
	assert.deepEqual(destination(moved), { row: 1, column: 1, position: 0 });
	const shifted = graph.columnMove(moved, { row: 1, column: 1 }, { row: 0, column: 0 });
	assert.deepEqual(destination(shifted), first);
	const removed = graph.columnDelete(shifted, first);
	assert.deepEqual(destination(removed), { ...last, position: 2 });
	const empty = { ...graph.newRow(), columns: [] };
	assert.deepEqual(destination(graph.rowInsert(removed, 2, empty)), { ...last, position: 2 });
	assert.deepEqual(destination(graph.rowInsert(graph.emptyPage(), 0, empty)), last);
	assert.deepEqual(destination(graph.emptyPage()), first);
});

test('refuse incomplete and mixed layouts before handing out any partial state', () => {
	const d = seed();
	for (const malformed of [
		null,
		'null',
		0,
		1,
		'',
		'""',
		'invalid',
		'{}{}',
		{ widgets: [] },
		{ ...d, grid_cells: null },
		{ ...d, grids: [false] },
		{ ...d, grids: { 1: { cells: 1 } } },
		{ ...d, widgets: [...d.widgets, {}] },
		{ ...d, grid_cells: [{ grid: -1 }] },
		{ ...d, widgets: [{ panels_info: { class: 'X', grid: 0, cell: '01' } }] },
		{ ...d, widgets: [{ panels_info: { class: 'X', grid: 1, cell: 1 } }] },
		{ ...d, widgets: [{ panels_info: { class: '', grid: 0, cell: 0 } }] },
	])
		assert.throws(() => graph.read(malformed), graph.LayoutError);
});

test('legacy references and keyed rows survive a field edit', () => {
	const data = {
		grids: { café: { label: 'Notes', cells: 1 } },
		grid_cells: { 0: { grid: 'café', index: 0, weight: 1 } },
		widgets: {
			0: {
				content: 'A',
				info: { class: 'Namespaced\\Class', grid: 'café', cell: '0', id: 0 },
			},
		},
	};
	const page = graph.read(data);
	const item = graph.widgetAt(page, first);
	const result = graph.write(
		graph.widgetEdit(page, first, { ...item, instance: { content: 'B' } }),
	);
	assert.deepEqual(result.widgets[0], { ...data.widgets[0], content: 'B' });
	assert.deepEqual(result.grids, data.grids);
	assert.deepEqual(result.grid_cells, [data.grid_cells[0]]);
	const merged = graph.write(graph.rowInsert(page, 0, graph.newRow()));
	assert.equal(Object.keys(merged.grids).length, 2);
	assert.ok(Array.isArray(merged.grids));
	assert.equal(merged.widgets[0].info.grid, 1);
	assert.equal(merged.grid_cells[1].grid, 1);
	assert.equal(graph.read(merged).rows[1].fields.label, 'Notes');
});

test('Legacy widget class escapes round-trip while malformed locations stay read only', () => {
	const info = { grid: 0, cell: 0, class: 'WP_Widget_Text' };
	const data = (entry) => ({ ...seed(), widgets: [{ text: 'Canopy', ...entry }] });
	for (const raw of [
		'\\Acme\\Map',
		'Acme\\\\Map',
		'Acme&#92;Map',
		'Acme&#x5C;Map',
		'Été\\Météo',
		'_Map12',
	]) {
		const source = data({ panels_info: null, info: { ...info, class: raw } });
		const page = graph.readStored(source);
		const item = graph.widgetAt(page, first);
		const after = graph.write(
			graph.widgetEdit(page, first, {
				...item,
				instance: { ...item.instance, text: 'Clouds' },
			}),
		);
		assert.deepEqual(after.widgets[0], { ...source.widgets[0], text: 'Clouds' });
	}
	for (const raw of ['8Map', 'Trail map', 'Map-Widget', 'Map\n', '&#92;', '\\', 'Map\\!']) {
		const source = data({ panels_info: { ...info, class: raw } });
		assert.throws(() => graph.read(source), graph.LayoutError, raw);
		assert.throws(() => graph.readStored(source), graph.LayoutError, raw);
	}
	for (const panels_info of [false, 'broken', [], 1]) {
		assert.throws(() => graph.readStored(data({ panels_info, info })), graph.LayoutError);
	}
	for (const cell of ['03', 'coast', '9999999999999999999999', true, -1, [], null]) {
		assert.throws(
			() => graph.readStored(data({ panels_info: { ...info, cell } })),
			graph.LayoutError,
		);
	}
});

test('widget edits preserve storage order until the user also changes the layout', () => {
	const data = seed();
	data.widgets.unshift(data.widgets.pop());
	const page = graph.read(data);
	assert.deepEqual(graph.targetForIndex(page, 0), last);
	assert.deepEqual(graph.write(page), data);
	const widget = graph.widgetAt(page, first);
	const edited = graph.widgetEdit(page, first, {
		...widget,
		instance: { ...widget.instance, text: 'Updated' },
	});
	assert.deepEqual(graph.write(edited), {
		...data,
		widgets: data.widgets.map((item, i) => (i === 1 ? { ...item, text: 'Updated' } : item)),
	});
	assert.deepEqual(graph.targetForIndex(edited, 0), last);
	assert.deepEqual(graph.targetForIndex(edited, 1), first);
	const update = graph.rowEdit(page, 0, {
		...page.rows[0],
		fields: { ...page.rows[0].fields, label: 'New' },
	});
	assert.deepEqual(graph.targetForIndex(update, 0), last);
	assert.deepEqual(graph.write(update).widgets, data.widgets);
	assert.equal(graph.write(update).grids[0].label, 'New');
});

test('A moved widget uses its position in the destination cell, independently of the column number', () => {
	const data = seed();
	data.widgets = [0, 0, 1, 1, 2].map((slot, id) => ({
		text: String(id),
		panels_info: {
			class: 'WP_Widget_Text',
			grid: slot === 2 ? 1 : 0,
			cell: slot % 2,
			id,
			cell_index: [0, 1, 0, 1, 84][id],
		},
	}));
	const page = graph.read(data);
	const from = { row: 0, column: 0, position: 0 };
	const to = { row: 0, column: 1, position: 2 };
	const moved = graph.widgetMove(page, from, to);
	const positions = (value) =>
		graph
			.write(value)
			.widgets.map(({ text, panels_info: info }) => [text, info.cell, info.cell_index]);
	assert.deepEqual(positions(moved), [
		['1', 0, 0],
		['2', 1, 0],
		['3', 1, 1],
		['0', 1, 2],
		['4', 0, 84],
	]);
	const copy = graph.widgetInsert(moved, to, graph.cloneWidget(graph.widgetAt(moved, to)));
	assert.deepEqual(positions(copy).slice(3, 5), [
		['0', 1, 2],
		['0', 1, 3],
	]);
	assert.deepEqual(graph.write(page), data);
});

test('moving widgets and rows is atomic even when source and destination coincide', () => {
	const seedData = seed();
	const page = graph.read(seedData);
	const moved = graph.widgetMove(page, first, last);
	assert.deepEqual(
		graph.write(moved).widgets.map((w) => w.text),
		['Two', 'One', 'Three'],
	);
	const reordered = graph.widgetMove(page, first, { ...first, position: 1 });
	assert.deepEqual(
		graph.write(reordered).widgets.map((w) => w.text),
		['Two', 'One', 'Three'],
	);
	const swapped = graph.rowMove(moved, 0, 1);
	assert.equal(graph.write(swapped).widgets[0].panels_info.grid, 0);
	assert.deepEqual(graph.write(swapped).widgets[0].opaque, { x: 7 });
	assert.equal(graph.write(swapped).grids[1].style.show, 'weekends');
	for (const item of [page, moved, reordered, swapped]) noDrop(item);
	assert.throws(() => graph.widgetMove(page, first, { ...first, position: 99 }));
	assert.deepEqual(seedData, seed());
});

test('narrowing a row never deletes its widgets; adjacent resize preserves the other columns', () => {
	const page = graph.read(seed());
	const moved = graph.widgetMove(page, last, { ...first, column: 1 });
	const shrunk = graph.rowEdit(moved, 0, graph.resizeRow(moved.rows[0], [1]));
	noDrop(shrunk);
	assert.equal(shrunk.rows[0].columns[0].widgets.length, 3);
	const wide = graph.resizeRow(shrunk.rows[0], [1, 2, 3]);
	const next = graph.split(wide, 0, 0.3);
	assert.deepEqual(graph.weights(next), [0.3, 0.2, 0.5]);
	assert.equal(graph.weights(graph.split(wide, 0, -99))[0], 0.05);
	assert.throws(() => graph.resizeRow(wide, [0, 2]));
	assert.throws(() => graph.ratios(100000000));
	assert.equal(graph.ratios(4, 2)[0], graph.ratios(4, 2, true)[3]);
});

test('cloning allocates distinct identities without sharing mutable payload objects', () => {
	const original = graph.read(seed());
	const merged = graph.merge(original, original, 'after');
	assert.equal(merged.rows.length, 4);
	const ids = graph.write(merged).widgets.map((w) => (w.panels_info || w.info).widget_id);
	assert.equal(new Set(ids).size, 6);
	const cloned = graph.widgetAt(merged, { row: 2, column: 0, position: 0 });
	cloned.instance.opaque.x = 8;
	assert.equal(graph.widgetAt(original, first).instance.opaque.x, 7);
});

test('history can restore the exact first state, undo restore, and discard a branch on edit', () => {
	const original = graph.read(seed());
	let history = replay.start(original);
	assert.equal(replay.jump(history, -1), history);
	for (let i = 0; i < 100; i++)
		history = replay.commit(history, graph.rowMove(replay.current(history), 0, 1), 'Move');
	assert.equal(history.entries.length, replay.MAX_ENTRIES);
	const previous = replay.current(history);
	history = replay.restore(history, 0, 'Restore');
	assert.equal(replay.current(history), original);
	assert.equal(replay.restore(history, 0, 'Restore again'), history);
	assert.equal(replay.current(replay.jump(history, history.cursor - 1)), previous);
	history = replay.commit(replay.jump(history, 0), graph.rowDelete(original, 1), 'Remove');
	assert.equal(history.entries.length, 2);
	history = replay.commit(history, graph.rowDelete(original, 0), 'Resize', 'adjacent', 100);
	history = replay.commit(history, graph.rowDelete(original, 1), 'Resize', 'adjacent', 102);
	assert.equal(history.entries.length, 3);
});

test('5,000 deterministic drag and resize transactions retain each widget exactly once', () => {
	let page = graph.read(seed());
	let state = 8871;
	const index = (n) => (state = (Math.imul(state, 1664525) + 1013904223) >>> 0) % n;
	for (let i = 0; i < 5000; i++) {
		const positions = graph.targets(page);
		const columns = graph.addresses(page);
		const from = positions[index(positions.length)];
		const target = columns[index(columns.length)];
		const count = graph.columnAt(page, target).widgets.length;
		switch (index(3)) {
			case 0:
				page = graph.widgetMove(page, from, {
					...target,
					position: index(count + (graph.sameColumn(from, target) ? 0 : 1)),
				});
				break;
			case 1:
				page = graph.rowMove(page, 0, 1);
				break;
			default:
				page = graph.rowEdit(
					page,
					target.row,
					graph.resizeRow(page.rows[target.row], graph.ratios(1 + index(6))),
				);
		}
		noDrop(page);
	}
});

test('Template locks allow instance updates but preserve structure, widget identities and labels', () => {
	const options = permissions({
		addWidget: false,
		deleteWidget: false,
		moveWidget: false,
		addRow: '0',
		editRow: false,
		deleteRow: false,
		moveRow: false,
		prebuilt: false,
		revertToEditor: false,
	});
	assert.equal(options.liveEditor, true);
	assert.equal(options.history, true);
	const original = seed();
	original.widgets[1].panels_info.read_only = true;
	const page = graph.read(original);
	const second = { ...first, position: 1 };
	const text = graph.widgetAt(page, first);
	const locked = graph.widgetAt(page, second);
	assert.equal(editable(text, options), true);
	assert.equal(editable(locked, options), false);
	const edit = graph.widgetEdit(page, first, {
		...text,
		instance: { ...text.instance, text: 'Hello' },
		info: { ...text.info, raw: true },
	});
	assert.equal(allowedChange(page, edit, options), true);
	for (const blocked of [
		graph.widgetEdit(page, second, { ...locked, instance: { text: 'Changed' } }),
		graph.widgetEdit(page, first, { ...text, info: { ...text.info, label: 'New' } }),
		graph.widgetEdit(page, first, { ...text, info: { ...text.info, style: { color: 'red' } } }),
		graph.widgetInsert(page, first, graph.cloneWidget(text)),
		graph.widgetDelete(page, first),
		graph.widgetMove(page, first, second),
		graph.widgetMove(page, first, last),
		graph.rowEdit(page, 0, graph.resizeRow(page.rows[0], [1])),
		graph.rowEdit(page, 0, { ...page.rows[0], fields: { style: { color: 'red' } } }),
		graph.rowInsert(page, 0, graph.newRow()),
		graph.rowDelete(page, 1),
		graph.rowMove(page, 0, 1),
		graph.read(seed()),
	])
		assert.equal(allowedChange(page, blocked, options), false);
	assert.equal(allowedChange(page, edit, { ...options, editWidget: false }), false);
	const changed = seed();
	changed.grids[0].label = 'Another template';
	changed.widgets[0].text = 'My local edit';
	changed.widgets[0].panels_info.raw = false;
	changed.widgets[1].text = 'Edited after copying';
	const recovered = recoveryPage(page, graph.read(changed), options);
	assert.equal(graph.widgetAt(recovered, first).instance.text, 'My local edit');
	assert.equal(graph.widgetAt(recovered, first).info.raw, false);
	assert.equal(graph.widgetAt(recovered, second), locked);
	assert.equal(recovered.rows[0].fields, page.rows[0].fields);
	changed.widgets[0].panels_info.widget_id = 'new';
	assert.equal(recoveryPage(page, graph.read(changed), options), null);
});

test('Independent reorder locks allow insertion and deletion without changing relative order', () => {
	const options = permissions({ moveRow: false, moveWidget: false });
	const page = graph.read(seed());
	assert.equal(allowedChange(page, graph.rowInsert(page, 0, graph.newRow()), options), true);
	assert.equal(allowedChange(page, graph.rowDelete(page, 0), options), true);
	assert.equal(
		allowedChange(page, graph.widgetInsert(page, first, graph.createWidget('Test')), options),
		true,
	);
	assert.equal(allowedChange(page, graph.widgetDelete(page, first), options), true);
	assert.equal(allowedChange(page, graph.widgetMove(page, first, last), options), false);
	assert.equal(allowedChange(page, graph.rowMove(page, 0, 1), options), false);
});

test('Column moves keep the widgets, styles and usable row structure through repeated reordering', () => {
	let page = graph.read({
		grids: [
			{ cells: 2, label: 'A' },
			{ cells: 1, label: 'B' },
		],
		grid_cells: [
			{ grid: 0, index: 0, weight: 0.25, style: { background: 'red' } },
			{ grid: 0, index: 1, weight: 0.75 },
			{ grid: 1, index: 0, weight: 1 },
		],
		widgets: [
			{
				text: 'One',
				panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0, widget_id: 'one' },
			},
			{
				text: 'Two',
				panels_info: { class: 'WP_Widget_Text', grid: 1, cell: 0, widget_id: 'two' },
			},
		],
	});
	const first = graph.write(page);
	const swapped = graph.columnMove(page, { row: 0, column: 0 }, { row: 0, column: 1 });
	assert.deepEqual(graph.weights(swapped.rows[0]), [0.75, 0.25]);
	assert.equal(graph.write(swapped).widgets[0].panels_info.cell, 1);
	const moved = graph.columnMove(swapped, { row: 1, column: 0 }, { row: 0, column: 1 });
	assert.deepEqual(
		graph.write(moved).widgets.map((item) => item.text),
		['Two', 'One'],
	);
	assert.equal(moved.rows[1].columns.length, 1);
	assert.equal(moved.rows[1].columns[0].widgets.length, 0);
	assert.equal(moved.rows[0].columns[2].fields.style.background, 'red');
	assert.deepEqual(graph.write(page), first);
	assert.throws(() => graph.columnDelete(page, { row: 1, column: 0 }));
	assert.throws(() => graph.columnInsert(page, { row: 0, column: 9 }, moved.rows[0].columns[0]));
	const newRow = graph.columnMove(page, { row: 0, column: 0 }, { row: 2, column: 0 });
	assert.equal(newRow.rows[2].columns[0].fields.weight, 1);
	assert.equal(graph.write(newRow).widgets[1].text, 'One');
	let seed = 121;
	const random = (n) => {
		seed = (seed * 48271) % 2147483647;
		return seed % n;
	};
	for (let i = 0; i < 700; i++) {
		const fromRow = random(2);
		const from = { row: fromRow, column: random(page.rows[fromRow].columns.length) };
		const row = random(2);
		const to = {
			row,
			column: random(page.rows[row].columns.length + (fromRow === row ? 0 : 1)),
		};
		page = graph.columnMove(page, from, to);
		assert.deepEqual(
			graph
				.write(page)
				.widgets.map((w) => w.panels_info.widget_id)
				.sort(),
			['one', 'two'],
		);
		for (const r of page.rows) {
			assert.ok(r.columns.length);
			assert.ok(Math.abs(graph.weights(r).reduce((x, y) => x + y, 0) - 1) < 1e-10);
		}
	}
});

test('Only exact empty pane values are interpreted as an unconfigured nested editor', () => {
	for (const input of [undefined, '', '""']) {
		assert.equal(graph.emptyPane(input), true);
		assert.throws(() => graph.read(input));
	}
	for (const input of ['" "', null, 'null', ' "" \n', '"\\"\\""', '0', '[]', false, {}, []])
		assert.equal(graph.emptyPane(input), false);
});

test('Nested controls accept PHP maps and empty arrays without changing another pane', () => {
	const pane = panePermissions('{"editWidget":0,"editRow":false,"addRow":"0","deleteRow":false}');
	assert.equal(pane.editWidget, false);
	assert.equal(supportsFeature(pane, 'rowAction'), false);
	assert.equal(supportsFeature(pane, 'widgetAction'), true);
	assert.deepEqual(panePermissions([]), permissions());
	assert.deepEqual(panePermissions('{}'), permissions());
	assert.equal(panePermissions('[{"history":false}]'), null);
	assert.equal(panePermissions('{invalid'), null);
	assert.equal(panePermissions(null), null);
	assert.equal(panePermissions({}).editWidget, true);
});
