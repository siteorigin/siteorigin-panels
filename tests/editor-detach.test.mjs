import assert from 'node:assert/strict';
import { test } from 'node:test';
import { detachedLayoutChanges } from '../editor/block-detach.ts';

const name = 'siteorigin-panels/layout-block';
const text = (title) => ({
	title,
	text: 'Forecast',
	panels_info: { grid: 0, cell: 0, class: 'WP_Widget_Text' },
});
const data = (widgets) => ({
	grids: [{ cells: 1 }],
	grid_cells: [{ grid: 0, weight: 1 }],
	widgets,
	extension: { empty: {}, flags: { 0: 'Sea' } },
});
const header = data({ north: text('North'), 2: text('South') });
const item = (panelsData = header, attrs = {}) => ({
	name,
	clientId: 'source',
	attributes: { builder_id: 'walk', panelsData, ...attrs },
});
const first = { builderId: 'walk', order: { widgets: ['north', '2'] } };
const published = {
	siteoriginCanDetachLayout: true,
	status: 'publish',
	siteoriginLayoutOrders: [first],
};
const paragraph = {
	name: 'core/paragraph',
	attributes: { content: 'See tide tables' },
	clientId: 'note',
};
function fixture(children = [item()], attributes = {}, entity = published) {
	const ref = {
		block: { clientId: 'pattern', name: 'core/block', attributes: { ref: 19, ...attributes } },
		siblings: ['left', 'pattern', 'right'],
		children,
		parent: '',
	};
	const clone = (source) => ({
		...source,
		clientId: 'copy-' + source.clientId,
		attributes: { ...source.attributes },
		innerBlocks: source.innerBlocks?.map(clone),
	});
	const added = children.map(clone);
	const store = {
		getBlockName: () => null,
		getBlockOrder: () => ['left', ...added.map((child) => child.clientId), 'right'],
		getBlocksByName: () => [],
		getBlock: (id) => added.find((child) => child.clientId === id),
	};
	const core = {
		hasEntityRecord: () => true,
		getEditedEntityRecord: () => entity,
	};
	return { ref, store, added, core, apply: () => detachedLayoutChanges(ref, store, core) };
}
test('Detach targets the exact replacement and leaves both the source and unrelated blocks intact', () => {
	const state = fixture([paragraph, item()]);
	const before = JSON.stringify(state.ref);
	const result = state.apply();
	assert.deepEqual(Object.keys(result.changes), ['copy-source']);
	const attrs = result.changes['copy-source'];
	assert.deepEqual(
		attrs.panelsData.widgets.map((w) => w.title),
		['North', 'South'],
	);
	assert.deepEqual(attrs.panelsData.extension, header.extension);
	assert.equal(JSON.stringify(state.ref), before);
	assert.equal(state.added[1].attributes.panelsData, header);
	state.added[1].attributes.panelsData = structuredClone(header);
	assert.equal(state.apply(), undefined, 'a different object should not trigger a repair');
	delete state.store.getBlocksByName;
	assert.ok(state.apply().changes, 'WordPress 5.9 converts by parsing the record again');
	state.added[1].attributes.panelsData.widgets.north.title = 'New text';
	assert.equal(state.apply(), undefined);
	state.added[1].attributes.panelsData = header;
	state.store.getBlockOrder = () => ['right', 'copy-note', 'copy-source', 'left'];
	assert.equal(state.apply(), undefined, 'unrelated reorder');
	assert.equal(fixture([paragraph]).apply(), undefined);
});
test('Grouped copies preserve nested JSON encodings and authoritative numeric key order', () => {
	const nested = data([
		{
			panels_data: JSON.stringify(header),
			panels_info: { grid: 0, cell: 0, class: 'SiteOrigin_Panels_Widgets_Layout' },
		},
	]);
	const group = {
		name: 'core/group',
		clientId: 'g',
		attributes: {},
		innerBlocks: [item(nested)],
	};
	const state = fixture(
		[group],
		{},
		{
			...published,
			siteoriginLayoutOrders: [{ builderId: 'walk', order: { nested: { 0: first.order } } }],
		},
	);
	const widgets = state.apply().changes['copy-source'].panelsData.widgets;
	assert.ok(Array.isArray(widgets));
	assert.deepEqual(
		JSON.parse(widgets[0].panels_data).widgets.map((w) => w.title),
		['North', 'South'],
	);
	assert.equal(nested.widgets[0].panels_data, JSON.stringify(header));
});
test('Unavailable source permission, stale key hints and restricted posts keep the reference', () => {
	for (const extra of [
		{ siteoriginCanDetachLayout: false },
		{ siteoriginCanDetachLayout: undefined },
		{ status: 'draft' },
		{ password: 'required' },
		{ siteoriginLayoutOrders: undefined },
		{ siteoriginLayoutOrders: [{ builderId: 'walk', order: { widgets: ['north', 'north'] } }] },
	]) {
		const state = fixture([item()], {}, { ...published, ...extra });
		assert.equal(state.apply().restore, state.ref.block);
	}
	const unrelated = fixture([paragraph], {}, { siteoriginCanDetachLayout: false });
	assert.equal(unrelated.apply(), undefined);
});
test('Detach checks pending source edits before WordPress has finished loading the editable record', () => {
	const state = fixture();
	const { core } = state;
	core.hasEntityRecord = () => false;
	core.hasFinishedResolution = (method, args) =>
		method === 'getEntityRecord' && args[3]?.context === 'view';
	core.getEntityRecord = () => published;
	core.getEditedEntityRecord = () => assert.fail('Loading a new record would be too late');
	for (const change of [{ status: 'draft' }, { status: 'private' }, { password: 'required' }]) {
		core.getEntityRecordEdits = (...key) => {
			assert.deepEqual(key, ['postType', 'wp_block', 19]);
			return change;
		};
		assert.equal(state.apply().restore, state.ref.block);
	}
	core.getEntityRecordEdits = () => ({ title: 'Pending title' });
	assert.ok(state.apply().changes, 'Unrelated edits keep normal Detach available');
	core.getEntityRecordEdits = () => undefined;
	core.hasEntityRecord = () => true;
	for (const restriction of [
		{ status: 'draft' },
		{ password: 'changed' },
		{ siteoriginCanDetachLayout: false },
		{ siteoriginPatternPublic: false },
		{ siteoriginCanDetachWidgets: false },
	]) {
		const restricted = { ...published, ...restriction };
		core.getEditedEntityRecord = () => published;
		core.getEntityRecord = () => restricted;
		assert.equal(state.apply().restore, state.ref.block);
		core.getEditedEntityRecord = () => restricted;
		core.getEntityRecord = () => published;
		assert.equal(state.apply().restore, state.ref.block);
	}
});
test('A sole Layout inherits the viewer rules without overwriting its own settings', () => {
	const rule = {
		toggle_user_role: { enabled: true, roles: ['editor'], toggle_display: 'show' },
		disable_tablet: true,
	};
	const attrs = {
		metadata: { name: 'Forecast' },
		siteoriginPremium: { animation_type: 'fadeIn' },
	};
	const source = {
		siteoriginPremium: { ...rule, animation_type: 'pulse' },
		metadata: { blockVisibility: false },
	};
	const state = fixture([item(data([text('Sailing')]), attrs)], source);
	const result = state.apply().changes['copy-source'];
	assert.deepEqual(result.siteoriginPremium, { ...rule, animation_type: 'fadeIn' });
	assert.deepEqual(result.metadata, { name: 'Forecast', blockVisibility: false });
	assert.equal(Object.hasOwn(result, 'panelsData'), false);
	assert.equal(Object.hasOwn(result, 'soFallback'), true);
	assert.equal(result.soFallback, undefined);
	Object.assign(state.added[0].attributes, result);
	assert.equal(state.apply(), undefined, 'Redo already retained the restriction');
	const mixed = fixture([item(), paragraph], source);
	assert.equal(mixed.apply().restore, mixed.ref.block);
	const overlap = fixture(
		[item(header, { siteoriginPremium: { disable_logged_in: true } })],
		source,
	);
	assert.equal(overlap.apply().restore, overlap.ref.block);
});
test('Template parts retain keyed ordering without requesting permission for a different pattern', () => {
	const setup = fixture([item(JSON.stringify(header))], {}, { siteoriginLayoutOrders: [first] });
	setup.ref.block.name = 'core/template-part';
	setup.ref.block.attributes = { theme: 'block', slug: 'coast' };
	const result = setup.apply();
	assert.deepEqual(
		JSON.parse(result.changes['copy-source'].panelsData).widgets.map((widget) => widget.title),
		['North', 'South'],
	);
	const draft = fixture([item(data([text('Draft details')]))], {}, { status: 'draft' });
	draft.ref.block.name = 'core/template-part';
	draft.ref.block.attributes = setup.ref.block.attributes;
	assert.equal(draft.apply().restore, draft.ref.block);
	setup.core.getEntityRecordEdits = (...key) => {
		assert.deepEqual(key, ['postType', 'wp_template_part', 'block//coast']);
		return { status: 'draft' };
	};
	assert.equal(setup.apply().restore, setup.ref.block);
	setup.ref.block.attributes = { slug: 'missing-theme' };
	assert.equal(setup.apply().restore, setup.ref.block);
});

test('Only a compatible device rule can move onto the existing child', () => {
	const device = { mobile: false };
	const source = { metadata: { blockVisibility: device } };
	const compact = data([text('Ferry route')]);
	const state = fixture([item(compact, { metadata: { name: 'Departure' } })], source);
	const attrs = state.apply().changes['copy-source'];
	assert.deepEqual(attrs.metadata, { name: 'Departure', blockVisibility: device });
	assert.equal(attrs.panelsData, undefined);
	const conflict = fixture([item(compact, { metadata: { blockVisibility: false } })], source);
	assert.equal(conflict.apply().restore, conflict.ref.block);
	const unchanged = fixture([item(compact)], { metadata: { blockVisibility: true } });
	assert.equal(unchanged.apply(), undefined);
	const groups = fixture(
		[{ name: 'core/group', clientId: 'group', attributes: {}, innerBlocks: [item(compact)] }],
		source,
	);
	assert.equal(groups.apply().restore, groups.ref.block);
});

test('A nested pattern can detach as a reference only if both levels are public', () => {
	const inner = {
		clientId: 'inner',
		name: 'core/block',
		attributes: { ref: 7 },
		innerBlocks: [],
	};
	const guarded = fixture([inner], { siteoriginPremium: { disable_logged_out: true } });
	assert.equal(guarded.apply(), undefined, 'ignore an unrelated reference without a Layout');
	guarded.ref.nested = true;
	assert.equal(guarded.apply().restore, guarded.ref.block);
	guarded.added[0].attributes.ref = 8;
	assert.equal(
		guarded.apply(),
		undefined,
		'do not interfere with deliberate pattern replacement',
	);
	const open = fixture([inner]);
	open.ref.nested = true;
	assert.equal(open.apply(), undefined);
	const restricted = fixture([inner], {}, { ...published, siteoriginCanDetachLayout: false });
	restricted.ref.nested = true;
	assert.equal(restricted.apply().restore, restricted.ref.block);
});
