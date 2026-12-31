import assert from 'node:assert/strict';
import test from 'node:test';
import { comparedContent, revisionIndex, revisionOrder } from '../editor/revision-order.ts';

const name = 'siteorigin-panels/layout-block';
const comment = (header) => '<!-- wp:' + name + ' ' + header + ' /-->';
const fixture = String.raw`{"grids":{"café":{"cells":1},"4":{"cells":1}},"grid_cells":{"west":{"grid":"café"},"0":{"grid":4}},"widgets":{"\u00e9":{"title":"He said \"go\".","panels_info":{"class":"WP_Widget_Text","grid":"café","cell":0}},"37":{"panels_info":{"class":"WP_Widget_Text","grid":4,"cell":0}}}}`;
const order = { grids: ['café', '4'], grid_cells: ['west', '0'], widgets: ['é', '37'] };

test('Revision previews use only the exact occurrence and preserve keys in quoted and nested layouts', () => {
	const label = 'A title containing "map": {"4": 0} and 🪺';
	const second = '{"builder_id":"coast","panelsData":' + fixture + '}';
	const attrs = JSON.parse(second);
	const first = JSON.stringify(attrs);
	const body =
		comment(first) + '<!-- wp:paragraph --><p>Sea</p><!-- /wp:paragraph -->' + comment(second);
	assert.deepEqual(revisionOrder(body, 0, attrs), {
		grids: ['4', 'café'],
		grid_cells: ['0', 'west'],
		widgets: ['37', 'é'],
	});
	assert.deepEqual(revisionOrder(body, 1, attrs), order);
	assert.equal(revisionOrder(body, 2, attrs), undefined);
	assert.equal(revisionOrder(body, 1, { ...attrs, builder_id: 'other' }), undefined);
	const changed = structuredClone(attrs);
	changed.panelsData.widgets[37].title = 'Later';
	assert.equal(revisionOrder(body, 1, changed), undefined);
	for (const inner of [
		fixture,
		JSON.stringify(fixture),
		JSON.stringify(JSON.stringify(fixture)),
	]) {
		const header =
			'{"panelsData":{"grids":[{"cells":1}],"grid_cells":[{"grid":0}],"widgets":{"child":{"info":{"class":"siteorigin_panels_widgets_layout"},"panels_data":' +
			inner +
			'},"0":{"label":' +
			JSON.stringify(label) +
			'}}}}';
		assert.deepEqual(revisionOrder(comment(header), 0, JSON.parse(header)), {
			widgets: ['child', '0'],
			nested: { child: order },
		});
	}
	for (const encoded of [
		fixture,
		JSON.stringify(fixture),
		JSON.stringify(JSON.stringify(fixture)),
	]) {
		const header = JSON.stringify({ panelsData: encoded });
		assert.deepEqual(revisionOrder(comment(header), 0, JSON.parse(header)), order);
	}
});

test('Browser backups prefer a complete order recorded before serialization and ignore malformed hints', () => {
	const attrs = { panelsData: JSON.parse(fixture) };
	const raw = (soLayoutOrder) => comment(JSON.stringify({ ...attrs, soLayoutOrder }));
	assert.deepEqual(revisionOrder(raw(order), 0, attrs), order);
	const standard = revisionOrder(raw(undefined), 0, attrs);
	assert.deepEqual(revisionOrder(raw({ ...order, widgets: ['37', '37'] }), 0, attrs), standard);
	assert.equal(revisionOrder(comment('{bad}'), 0, attrs), undefined);
	const unsafe = '{"panelsData":' + fixture.replace('"west"', '"constructor"') + '}';
	assert.equal(revisionOrder(comment(unsafe), 0, JSON.parse(unsafe)), undefined);
});

test('Revision comparison counts only matching-side page layouts, excluding child entities', () => {
	const ids = ['pattern', 'inner', 'removed', 'paragraph', 'both', 'new', 'target'];
	const blocks = {
		getClientIdsWithDescendants: () => ids,
		getBlockName: (id) =>
			id === 'pattern' ? 'core/block' : id === 'paragraph' ? 'core/paragraph' : name,
		getBlockParents: (id) => (id === 'inner' ? ['pattern'] : []),
		getBlockAttributes: (id) => ({
			__revisionDiffStatus: { status: { removed: 'removed', new: 'added' }[id] },
		}),
	};
	assert.equal(revisionIndex(blocks, 'both', false), 0);
	assert.equal(revisionIndex(blocks, 'both', true), 1);
	assert.equal(revisionIndex(blocks, 'target', false), 2);
	assert.equal(revisionIndex(blocks, 'target', true), 2);
	assert.equal(revisionIndex(blocks, 'inner', true), -1);
});

test('Comparison reads earlier content from completed queries for the same post only', () => {
	const current = { id: 9, content: { raw: 'Current page' } };
	const query = { page: 1, per_page: 2, orderby: 'date', order: 'desc', context: 'edit' };
	const make = (id, filters) => ['postType', 'page', id, { ...query, ...filters }];
	const valid = make(9);
	const next = make(9, { page: 2 });
	const finished = { status: 'finished' };
	const loaded = new Map([
		[valid, finished],
		[make(9, { context: 'view' }), finished],
		[make(15), finished],
		[make(9, { page: 3 }), { status: 'resolving' }],
	]);
	const items = (id) => ({ id, content: { raw: 'Revision ' + id } });
	const calls = [];
	const core = {
		getCachedResolvers: () => ({ getRevisions: loaded }),
		hasFinishedResolution: (_name, key) => loaded.get(key) === finished,
		getRevisions: (...args) => {
			calls.push(args);
			return args[3].page === 1 ? [items(17), items(16)] : [items(14)];
		},
	};
	assert.equal(comparedContent(core, current, 'page', 9), 'Current page');
	assert.equal(comparedContent(core, current, 'post', 17), undefined);
	assert.equal(comparedContent(core, current, 'page', 17), 'Revision 16');
	assert.equal(comparedContent(core, current, 'page', 16), undefined);
	assert.deepEqual(calls, [valid, valid]);
	loaded.set(next, finished);
	assert.equal(comparedContent(core, current, 'page', 16), 'Revision 14');
	assert.equal(
		comparedContent({ ...core, hasFinishedResolution: () => false }, current, 'page', 17),
		undefined,
	);
	assert.deepEqual(calls, [valid, valid, valid, next]);
});
