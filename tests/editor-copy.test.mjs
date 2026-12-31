import { test } from 'node:test';
import assert from 'node:assert/strict';
import { orderedCopy } from '../editor/block-copy.ts';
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
		[single + single, [hint]],
		[single.replace('North', 'West'), [hint]],
		[single.replace('pier', 'flood'), [hint]],
		[single.replace('{"builder_id"', '{bad:"builder_id"'), [hint]],
		[single.replace('{"grids":', '{"incomplete":'), [hint]],
	]) {
		assert.equal(orderedCopy(raw, selection), raw);
	}
});
