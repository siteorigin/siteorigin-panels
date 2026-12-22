import assert from 'node:assert/strict';
import { test } from 'node:test';
import { bindSelection, helpers, model } from '../editor/legacy-model.ts';
import { read } from '../editor/layout.ts';

const { serialize, unserialize } = helpers.serialize;
const languages = { fr: {}, en: { 0: 'Coast' }, ar: [] };
const source = {
	grids: [{ label: 'Tide', color_label: 'green', cells: 2, ratio: 1.5, extension: false }],
	grid_cells: [
		{ grid: 0, weight: 0.4, style: { padding: '5px' } },
		{ grid: 0, weight: 0.6 },
	],
	widgets: [
		{
			title: 'Route',
			languages,
			panels_info: {
				class: 'WP_Widget_Text',
				grid: 0,
				cell: 0,
				cell_index: 0,
				widget_index: 0,
				widget_id: 'north',
				style: { padding: '8px' },
				custom: { skip: 0 },
			},
		},
		{
			builder_id: 'existing',
			panels_data: '{"grids":[],"grid_cells":[],"widgets":[]}',
			panels_info: {
				class: 'SiteOrigin_Panels_Widgets_Layout',
				grid: 0,
				cell: 1,
				widget_id: 'south',
			},
		},
	],
};

test('Temporary builder exports a menu selection without retaining or mutating its owner', () => {
	const original = structuredClone(source);
	const row = {};
	bindSelection(row, () => ({ siteorigin: 'row', content: structuredClone(original) }));
	const value = serialize(row);
	assert.equal(value.label, 'Tide');
	assert.equal(value.cells.length, 2);
	assert.deepEqual(value.cells[0].widgets[0].values.languages, languages);
	const builder = new model.builder();
	const copy = unserialize(value, 'row-model', builder);
	builder.get('rows').add(copy);
	value.cells[0].widgets[0].values.languages.en[0] = 'Earlier source';
	const saved = builder.getPanelsData();
	assert.equal(saved.grids[0].ratio, 1.5);
	assert.equal(saved.grids[0].extension, false);
	assert.deepEqual(
		saved.grid_cells.map((cell) => cell.weight),
		[0.4, 0.6],
	);
	assert.equal(saved.grid_cells[0].style.padding, '5px');
	const [first, second] = saved.widgets;
	assert.deepEqual(first.languages, languages);
	assert.deepEqual(first.panels_info.custom, { skip: 0 });
	assert.equal(first.panels_info.style.padding, '8px');
	assert.notEqual(first.panels_info.widget_id, 'north');
	assert.notEqual(second.panels_info.widget_id, 'south');
	assert.notEqual(second.builder_id, 'existing');
	assert.equal(second.panels_data, source.widgets[1].panels_data);
	assert.deepEqual(saved, builder.getPanelsData(), 'Repeated reads use the same identities');
	first.languages.en[0] = 'Later consumer';
	assert.deepEqual(builder.getPanelsData().widgets[0].languages, languages);
	assert.deepEqual(original, source);
});

test('Serialized widget clones can be placed independently into temporary cells', () => {
	const owner = new model.builder();
	owner.loadPanelsData(source);
	const cell = owner.get('rows').at(0).get('cells').at(0);
	const selected = serialize(cell.get('widgets').at(0));
	const builder = new model.builder();
	const target = builder
		.addRow({}, [{ weight: 100, style: {} }])
		.get('cells')
		.at(0);
	const one = unserialize(selected, 'widget-model', target);
	const two = unserialize(selected, 'widget-model', target);
	one.set('label', 'First');
	two.set({ label: 'Second' });
	const members = target.get('widgets');
	members.add(one);
	members.add(two);
	assert.equal(members.length, 2);
	assert.equal(members.at(-1), two);
	const result = builder.getPanelsData();
	assert.equal(result.grid_cells[0].weight, 100);
	assert.deepEqual(
		result.widgets.map((w) => w.panels_info.label),
		['First', 'Second'],
	);
	assert.notEqual(
		result.widgets[0].panels_info.widget_id,
		result.widgets[1].panels_info.widget_id,
	);
	assert.deepEqual(
		result.widgets.map((w) => w.panels_info.id),
		[0, 1],
	);
	assert.equal(result.widgets[1].panels_info.cell_index, 1);
	assert.equal(result.widgets[1].panels_info.widget_index, 1);
	assert.throws(() => members.add(unserialize(selected, 'cell-model')), /collection/);
	assert.throws(() => unserialize({}, 'widget-model'), /widget/);
	assert.throws(() => unserialize({}, 'unregistered'), /model/);
	assert.deepEqual(builder.getPanelsData(), result);
});

test('Historical load positions combine complete documents and a failed load leaves the builder intact', () => {
	const builder = new model.builder();
	const { BEFORE, AFTER, REPLACE } = builder.layoutPosition;
	for (const key of [BEFORE, AFTER, REPLACE]) assert.ok(builder.isValidLayoutPosition(key));
	assert.ok(!builder.isValidLayoutPosition('middle'));
	const add = (label) => ({
		grids: [{ label, cells: 1 }],
		grid_cells: [{ grid: 0, weight: 1 }],
		widgets: [],
	});
	builder.loadPanelsData(source);
	builder.loadPanelsData(add('First'), BEFORE);
	builder.loadPanelsData(add('Last'), AFTER);
	const saved = builder.getPanelsData();
	assert.deepEqual(
		saved.grids.map((row) => row.label),
		['First', 'Tide', 'Last'],
	);
	assert.deepEqual(
		saved.widgets.map((w) => w.panels_info.grid),
		[1, 1],
	);
	assert.equal(read(saved).rows.length, 3);
	assert.throws(() =>
		builder.loadPanelsData({ ...source, widgets: { 1: source.widgets[1] } }, AFTER),
	);
	assert.throws(() =>
		builder.loadPanelsData({ grids: [{ cells: 1 }], grid_cells: [], widgets: [] }),
	);
	assert.deepEqual(builder.getPanelsData(), saved);
	builder.loadPanelsData(add('Only'), REPLACE);
	assert.deepEqual(
		builder.getPanelsData().grids.map((row) => row.label),
		['Only'],
	);
});
