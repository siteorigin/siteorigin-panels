import { test } from 'node:test';
import assert from 'node:assert/strict';
import { orderedCopy } from '../editor/block-copy.ts';
import { copyOrder, menuAttributes } from '../editor/copy-order.ts';
import { markers } from '../editor/audience.ts';

const name = 'siteorigin-panels/layout-block';
const text = String.raw`Crossing \"<a href="/?next=3&via=4">日本語</a> -- \\\\ \u002d -->`;
const order = { grids: ['coast', '7'], grid_cells: ['bay', '0'], widgets: ['pier', '8'] };
function document() {
	return {
		grids: { 7: { cells: 1, label: 'Cliffs' }, coast: { cells: 1, label: 'Quay' } },
		grid_cells: { 0: { grid: 7, weight: 1 }, bay: { grid: 'coast', weight: 1 } },
		widgets: {
			8: { title: 'North', panels_info: { class: 'WP_Widget_Text', grid: 7, cell: 0 } },
			pier: { text, info: { class: 'WP_Widget_Text', grid: 'coast', cell: 0 } },
		},
		extension: { numbers: { 0: 'Quay' }, empty: {}, list: [] },
	};
}
const marker = (attrs, end = ' /-->') =>
	'<!-- wp:' +
	name +
	' ' +
	JSON.stringify(attrs)
		.replaceAll('<', '\\u003c')
		.replaceAll('>', '\\u003e')
		.replaceAll('--', '\\u002d\\u002d') +
	end;
const layouts = (markup) =>
	[...markers(markup)]
		.filter((part) => part.name === name && !part.closing)
		.map((part) => JSON.parse(part.header));
const paragraph =
	'<!-- wp:paragraph {"metadata":{"name":"Rope\\u0022"}} -->\n<p>Ship &amp; sail</p>\n<!-- /wp:paragraph -->';
const classic = { builder_id: 'pier', panelsData: document(), metadata: { name: text } };

test('A native copy orders legacy collections without rewriting a neighbour or static markup', () => {
	const prior = structuredClone(classic);
	const expected = {
		...classic,
		panelsData: {
			...classic.panelsData,
			grids: [classic.panelsData.grids.coast, classic.panelsData.grids[7]],
			grid_cells: [
				{ grid: 0, weight: 1 },
				{ grid: 1, weight: 1 },
			],
			widgets: [
				{ text, info: { class: 'WP_Widget_Text', grid: 0, cell: 0 } },
				{ title: 'North', panels_info: { class: 'WP_Widget_Text', grid: 1, cell: 0 } },
			],
		},
	};
	const plain = { panelsData: expected.panelsData };
	const before = paragraph + '\n<!-- wp:group -->\n<div>' + marker(plain) + '\n';
	const after =
		'\n<p class="so-content">Text</p>\n<!-- /wp:' +
		name +
		' --></div>\n<!-- /wp:group -->\n' +
		paragraph;
	const raw = before + marker(classic, ' -->') + after;
	const ordered = orderedCopy(raw, [{ attributes: plain }, { attributes: classic, order }]);
	assert.ok(ordered.startsWith(before));
	assert.ok(ordered.endsWith(after));
	const changed = [...markers(ordered)].filter((part) => part.name === name)[1];
	assert.doesNotMatch(changed.header, /--|[<>&]/);
	assert.deepEqual(layouts(ordered), [plain, expected]);
	assert.deepEqual(classic, prior);
});

test('Repeated identical maps use their own occurrence order, including nested JSON and anonymous copies', () => {
	const child = JSON.stringify(JSON.stringify(document()));
	const layout = {
		grids: [{ cells: 1 }],
		grid_cells: [{ weight: 1, grid: 0 }],
		widgets: [
			{
				panels_data: child,
				panels_info: { class: 'SiteOrigin_Panels_Widgets_Layout', grid: 0, cell: 0 },
			},
		],
	};
	const attrs = { panelsData: JSON.stringify(layout) };
	const nested = (value) => ({ attributes: attrs, order: { nested: { 0: value } } });
	const other = { grids: ['7', 'coast'], grid_cells: ['0', 'bay'], widgets: ['8', 'pier'] };
	const items = layouts(
		orderedCopy(marker(attrs) + paragraph + marker(attrs), [nested(order), nested(other)]),
	);
	assert.equal(items.length, 2);
	const read = ({ panelsData }) =>
		JSON.parse(JSON.parse(JSON.parse(panelsData).widgets[0].panels_data));
	assert.equal(read(items[0]).widgets[0].text, text);
	assert.equal(read(items[1]).widgets[0].title, 'North');
	assert.deepEqual(read(items[1]).extension, document().extension);
});

test('Mismatched, incomplete, unrelated and corrupt clipboard ranges keep their original bytes', () => {
	const single = marker(classic);
	const hint = { attributes: classic, order };
	for (const [raw, selection] of [
		[paragraph, [hint]],
		[single, []],
		[single, [{ attributes: classic }]],
		[single, [hint, hint]],
		[single, [{ ...hint, order: { ...order, widgets: ['8', '8'] } }]],
		[single, [{ ...hint, order: { grids: order.grids } }]],
		[single + single, [hint]],
		[single.replace('North', 'West'), [hint]],
		[single.replace('pier', 'flood'), [hint]],
		[single.replace('{"builder_id"', '{bad:"builder_id"'), [hint]],
		[single.replace('{"grids":', '{"incomplete":'), [hint]],
	]) {
		assert.equal(orderedCopy(raw, selection), raw);
	}
});

test('Block menu markup carries the exact original assignment and imports independent lists', () => {
	const saved = { ...classic, metadata: { ...classic.metadata, blockVisibility: false } };
	const original = structuredClone(saved);
	const source = {
		content: { raw: paragraph + marker(saved) },
		siteoriginLayoutOrders: [{ builderId: 'pier', order }],
	};
	const prepared = menuAttributes(saved, source);
	assert.deepEqual(prepared, { ...original, soLayoutOrder: order });
	assert.notEqual(prepared.soLayoutOrder, order);
	assert.deepEqual(menuAttributes(prepared, source), prepared);
	assert.deepEqual(menuAttributes(saved), original);
	assert.deepEqual(
		menuAttributes({ ...saved, builder_id: 'a' }, source).soLayoutOrder,
		undefined,
	);
	const pasted = menuAttributes(prepared, { content: paragraph });
	assert.deepEqual(pasted.metadata, original.metadata);
	assert.deepEqual(pasted.panelsData.extension, original.panelsData.extension);
	assert.equal(pasted.soLayoutOrder, undefined);
	assert.equal(pasted.panelsData.widgets[0].text, text);
	assert.equal(pasted.panelsData.widgets[1].title, 'North');
	assert.ok(!('panels_info' in pasted.panelsData.widgets[0]));
	assert.deepEqual(menuAttributes(pasted, source), pasted);
	assert.deepEqual(saved, original);
	const keyboard = orderedCopy(marker(prepared), [{ attributes: prepared, order }]);
	assert.deepEqual(layouts(keyboard), [pasted]);
});

test('Repeated maps need the same order or a distinct saved record to identify the menu source', () => {
	const other = { ...order, widgets: ['8', 'pier'] };
	const repeated = (entry, attrs = classic) => ({
		content: marker(classic) + paragraph + marker(attrs),
		siteoriginLayoutOrders: [
			{ builderId: 'pier', order },
			{ builderId: 'pier', order: entry },
		],
	});
	assert.equal(menuAttributes(classic, repeated(other)), classic);
	const changed = structuredClone(classic);
	changed.panelsData.extension.label = 'Different light';
	assert.deepEqual(menuAttributes(changed, repeated(other, changed)).soLayoutOrder, other);
	assert.equal(menuAttributes(changed, repeated(order)), changed);
	assert.deepEqual(menuAttributes(classic, repeated(order)).soLayoutOrder, order);
	const incoming = menuAttributes({ ...classic, soLayoutOrder: other }, repeated(order));
	assert.equal(incoming.panelsData.widgets[0].title, 'North');
	for (const content of ['', '<!-- wp:' + name + ' {broken} /-->', marker(classic)])
		assert.equal(menuAttributes(classic, { ...repeated(order), content }), classic);
});

test('Code editor reparsing keeps an edited map only in its current verified document', () => {
	const source = {
		content: marker(classic) + paragraph,
		siteoriginLayoutOrders: [{ builderId: 'pier', order }],
	};
	const attrs = { ...structuredClone(classic), soLayoutOrder: order };
	attrs.panelsData.widgets.pier.text += ' Evening';
	const draft = { content: marker(attrs) + paragraph.replace('Ship', 'Mast') };
	const incoming = (raw, saved = source, value = attrs) =>
		menuAttributes(value, saved, () => raw);
	assert.deepEqual(incoming(draft), attrs);
	assert.deepEqual(incoming(draft).panelsData.extension, document().extension);
	const ordinary = menuAttributes(attrs, source);
	assert.ok(Array.isArray(ordinary.panelsData.widgets));
	for (const raw of [
		undefined,
		{ content: source.content },
		{ content: marker(classic) + marker(attrs) },
		{ content: marker({ ...attrs, builder_id: 'Elsewhere' }) },
		{ content: '<!-- wp:' + name + ' {broken} /-->' },
	])
		assert.deepEqual(incoming(raw), ordinary);
	assert.deepEqual(incoming(draft, { ...source, content: '' }), ordinary);
	assert.deepEqual(
		incoming(draft, { ...source, content: marker({ ...classic, builder_id: 'other' }) }),
		ordinary,
	);
	const other = { ...attrs, soLayoutOrder: { ...order, widgets: ['8', 'pier'] } };
	assert.deepEqual(incoming({ content: marker(other) }, source, other), menuAttributes(other));
	const stale = structuredClone(classic);
	delete stale.panelsData.widgets.pier;
	assert.deepEqual(incoming(draft, { ...source, content: marker(stale) }), ordinary);
});

test('Only complete unique key lists on all three collections can order imported settings', () => {
	const layout = document();
	assert.deepEqual(copyOrder(layout, order), order);
	for (const broken of [
		null,
		{},
		{ ...order, arbitrary: [] },
		{ ...order, grids: ['coast'] },
		{ ...order, grids: ['coast', 'coast'] },
		{ ...order, widgets: ['pier', 8] },
		{ ...order, widgets: [, '8'] },
		{ ...order, widgets: ['pier', 'other'] },
		{ ...order, grid_cells: undefined },
		{ ...order, grid_cells: ['bay', '0', 'nope'] },
		{ ...order, nested: { pier: order } },
		Object.assign(Object.create({ widgets: order.widgets }), order),
		{ ...order, ...JSON.parse('{"__proto__":{"bad":"unknown"}}') },
	]) {
		assert.equal(copyOrder(layout, broken), undefined);
		assert.deepEqual(menuAttributes({ ...classic, soLayoutOrder: broken }), classic);
	}
	assert.equal(
		copyOrder({ ...layout, widgets: Object.create(layout.widgets) }, order),
		undefined,
	);
	for (const id of ['__proto__', 'constructor', 'prototype']) {
		const widgets = { [id]: layout.widgets.pier, 8: layout.widgets[8] };
		assert.equal(
			copyOrder({ ...layout, widgets }, { ...order, widgets: [id, '8'] }),
			undefined,
		);
	}
	assert.equal(
		copyOrder({ ...layout, widgets: Object.values(layout.widgets) }, order),
		undefined,
	);
	assert.equal(
		copyOrder({ ...layout, widgets: { pier: layout.widgets.pier } }, order),
		undefined,
	);
	assert.equal(
		copyOrder({ ...layout, widgets: { ...layout.widgets, extra: {} } }, order),
		undefined,
	);
});

test('Nested block menus validate hidden widgets and JSON encodings before importing a map', () => {
	const child = JSON.stringify(JSON.stringify(document()));
	const data = {
		grids: [{ cells: 1 }],
		grid_cells: [{ grid: 0, weight: 1 }],
		widgets: [
			{
				info: { class: 'siteorigin_panels_widgets_layout', grid: 0, cell: 0 },
				panels_data: child,
			},
		],
	};
	const attrs = { panelsData: JSON.stringify(data), metadata: { blockVisibility: false } };
	const hint = { nested: { 0: order } };
	const result = menuAttributes({ ...attrs, soLayoutOrder: hint });
	const widget = JSON.parse(result.panelsData).widgets[0];
	assert.deepEqual(widget.info, data.widgets[0].info);
	assert.ok(!('panels_info' in widget));
	assert.equal(JSON.parse(JSON.parse(widget.panels_data)).widgets[0].text, text);
	assert.deepEqual(result.metadata, attrs.metadata);
	for (const nested of [
		{},
		{ 1: order },
		{ 0: order, 1: order },
		{ 0: { ...order, grids: ['7'] } },
		{ 0: { ...order, widgets: ['pier', 'pier'] } },
		Object.create({ 0: order }),
	])
		assert.deepEqual(menuAttributes({ ...attrs, soLayoutOrder: { nested } }), attrs);
	const invalid = { ...data, widgets: [{ ...data.widgets[0], panels_data: 'corrupt' }] };
	assert.equal(copyOrder(invalid, hint), undefined);
	const detached = { ...data, widgets: [{ ...data.widgets[0], panels_data: { widgets: [] } }] };
	assert.equal(copyOrder(detached, hint), undefined);
});
