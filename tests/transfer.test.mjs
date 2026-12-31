import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
	classicPage,
	encode,
	unpack,
	exportStem,
	layoutFile,
	MAX_BYTES,
	pasteDestination,
} from '../editor/transfer.ts';
import {
	write,
	read,
	createWidget,
	cloneColumn,
	widgetAt,
	widgetInsert,
	widgetDestination,
	newRow,
	rowInsert,
	emptyPage,
} from '../editor/layout.ts';

const first = { row: 0, column: 0, position: 0 };
test('Paste below a columnless row retains the row anchor and offers a usable widget destination', () => {
	const bare = read({ grids: [{ cells: 0 }], grid_cells: [], widgets: [] });
	const next = { row: 1, column: 0, position: 0 };
	assert.deepEqual(pasteDestination(bare, 'widget', widgetDestination(bare), first), next);
	const mixed = rowInsert(bare, 1, newRow([1, 1]));
	const active = widgetDestination(mixed, { row: 1, column: 1 });
	assert.deepEqual(pasteDestination(mixed, 'widget', active, first), active);
	assert.deepEqual(pasteDestination(mixed, 'widget', active, next), next);
	assert.deepEqual(pasteDestination(mixed, 'column', active, first), first);
	assert.deepEqual(pasteDestination(mixed, 'row', active, first), next);
});

test('Layout filenames retain readable titles and zero-based block positions', () => {
	assert.equal(exportStem('The coastal path', 7), 'the-coastal-path');
	assert.equal(exportStem('Cafe\u0301 & Path / 海岸', 7, [0, 3]), 'café-path-海岸-0-3');
	assert.equal(exportStem('...\\ / \u202e', 7, [0]), '7-0');
	assert.equal(exportStem('', 0, [2]), 'siteorigin-layout-2');
	assert.equal(exportStem('NUL', 7), 'layout-nul');
	assert.equal(exportStem('', 0), undefined);
	const long = exportStem('𠮷'.repeat(200), 1, new Array(60).fill(158));
	assert.ok(Buffer.byteLength(long + '.json') < 255);
});
test('Classic source is passed unchanged to the configured text, editor or HTML widget', () => {
	const content = ' \n<p>Île et côte</p>\n[old_gallery] ';
	for (const [name, settings] of [
		['WP_Widget_Text', { text: content, filter: true }],
		['Custom_Text_Widget', { text: content, filter: true }],
		['SiteOrigin_Widget_Editor_Widget', { text: content, autop: true }],
		['siteorigin_Widget_Editor_widget', { text: content, autop: true }],
		['WP_Widget_Custom_HTML', { content }],
		['wp_widget_custom_html', { content }],
		['WP_Widget_Block', { content }],
		['Wp_Widget_block', { content }],
	]) {
		const { panels_info, ...widget } = write(classicPage(content, name)).widgets[0];
		assert.equal(panels_info.class, name);
		assert.deepEqual(widget, settings);
	}
});
const page = widgetInsert(
	rowInsert(emptyPage(), 0, newRow([1, 2])),
	first,
	createWidget('WP_Widget_Text', { text: 'Ordinary text', repeat: [{ opaque: 'stored' }] }),
);
test('Layout exports and recovery files keep their contents at the 16 MiB import boundary', async () => {
	const data = { ...write(page), notes: '' };
	assert.equal(await layoutFile(data).text(), JSON.stringify(data, null, 2));
	const original = '  {"grids":\n ';
	assert.equal(await layoutFile(original).text(), original);

	// Count UTF-8 bytes. The compact document exactly fits while indentation
	// would take it over the file limit.
	const space = MAX_BYTES - Buffer.byteLength(JSON.stringify(data));
	data.notes = '潮'.repeat(Math.floor(space / 3)) + 'x'.repeat(space % 3);
	const file = layoutFile(data);
	assert.equal(file.size, MAX_BYTES);
	assert.equal(await file.text(), JSON.stringify(data));
	data.notes += '!';
	const oversized = layoutFile(data);
	assert.equal(oversized.size, MAX_BYTES + 1);
	assert.equal(await oversized.text(), JSON.stringify(data));
});

test('widget, column, row and layout clipboard keep exactly one compatible payload', () => {
	for (const [kind, raw] of [
		['widget', widgetAt(page, first)],
		['column', page.rows[0].columns[0]],
		['row', page.rows[0]],
		['layout', page],
	]) {
		const restored = unpack(encode(raw));
		assert.equal(restored.kind, kind);
		assert.equal(widgetAt(restored.page, first).instance.repeat[0].opaque, 'stored');
		assert.equal(
			restored.page.rows[0].columns.length,
			['widget', 'column'].includes(kind) ? 1 : 2,
		);
	}
});
test('column transfers keep the original width, preserve detached field trees and reject ambiguous shapes', () => {
	const original = page.rows[0].columns[0];
	const column = {
		...original,
		fields: { ...original.fields, style: { padding: '6px', custom: [42] } },
	};
	const first = unpack(encode(column)).page.rows[0].columns[0];
	const second = cloneColumn(first);
	assert.equal(first.fields.weight, 1 / 3);
	assert.notEqual(first.key, second.key);
	assert.notEqual(first.widgets[0].key, second.widgets[0].key);
	assert.notEqual(first.widgets[0].info.widget_id, second.widgets[0].info.widget_id);
	second.fields.style.custom.pop();
	second.widgets[0].instance.repeat[0].opaque = 'changed';
	assert.deepEqual(first.fields.style.custom, [42]);
	assert.equal(first.widgets[0].instance.repeat[0].opaque, 'stored');
	assert.throws(() => unpack({ siteorigin: 'column', version: 1, content: write(page) }));
	assert.throws(() => unpack({ siteorigin: 'column', version: 1, content: write(emptyPage()) }));
});

test('export reader accepts classic JSON and refuses unsupported clipboard documents', () => {
	assert.deepEqual(write(unpack(JSON.stringify(write(page))).page), write(page));
	for (const value of [
		'{}',
		'[]',
		'""',
		'false',
		'{"widgets":[]}',
		{ siteorigin: 'widget', version: 1, content: write(page) },
		{ siteorigin: 'row', version: 3, content: write(page) },
	])
		assert.throws(() => unpack(value));
});

test('Earlier clipboard records recover row labels, custom fields and nested widget instances', () => {
	const widget = {
		class: 'SiteOrigin_Panels_Widgets_Layout',
		values: { panels_data: write(page), foo: { bar: 5 } },
		label: 'Story',
		style: { padding: '8px' },
		raw: false,
		widget_id: 'legacy-id',
		missing: false,
	};
	const legacy = {
		thingType: 'row-model',
		label: 'Estuary • 川',
		color_label: 4,
		style: { bottom_margin: '6px' },
		ratio: 1.5,
		cells: [
			{ grid: 7, index: 0, weight: 0.35, style: { padding: '5%' }, widgets: [] },
			{ grid: 7, index: 1, weight: 0.65, widgets: [widget] },
		],
	};
	const copy = unpack(JSON.stringify(legacy));
	assert.equal(copy.kind, 'row');
	const data = write(copy.page);
	assert.equal(data.grids[0].label, legacy.label);
	assert.equal(data.grids[0].ratio, 1.5);
	assert.equal(data.grid_cells[0].grid, 0);
	assert.equal(data.grid_cells[0].style.padding, '5%');
	assert.equal(data.widgets[0].panels_info.cell, 1);
	assert.equal(data.widgets[0].panels_info.label, 'Story');
	assert.equal(data.widgets[0].panels_info.style.padding, '8px');
	assert.deepEqual(data.widgets[0].panels_data, widget.values.panels_data);
	assert.deepEqual(data.widgets[0].foo, { bar: 5 });
	assert.equal(Object.hasOwn(data.widgets[0].panels_info, 'missing'), false);
	for (const raw of [widget, { ...widget, thingType: 'widget-model' }]) {
		const parsed = unpack(raw);
		assert.equal(parsed.kind, 'widget');
		assert.equal(write(parsed.page).widgets[0].panels_info.cell, 0);
	}
	assert.equal(legacy.cells[0].grid, 7);
});

test('Incomplete older clipboard records never reduce to a partial row', () => {
	const ok = { class: 'WP_Widget_Text', values: { text: 'Keep' } };
	for (const bad of [
		{ thingType: 'row-model', cells: [] },
		{ thingType: 'row-model', cells: [{ widgets: [ok] }, null] },
		{
			thingType: 'row-model',
			cells: [{ widgets: [ok] }, { widgets: [{ ...ok, values: 'broken' }] }],
		},
		{ thingType: 'widget-model', values: {} },
		{ thingType: 'widget-model', class: 'WP_Widget_Text' },
		{ thingType: 'unrecognized', cells: [{ widgets: [ok] }] },
	])
		assert.throws(() => unpack(bad));
});
