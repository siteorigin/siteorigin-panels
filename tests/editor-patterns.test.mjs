import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
	canvasOrders,
	entityOrders,
	leavesPatternRule,
	orderForBlock,
	ownedLayout,
	pageContentRoot,
	publicPattern,
} from '../editor/block-order.ts';
import {
	commit,
	current,
	findSnapshot,
	jump,
	MAX_ENTRIES,
	receiveOrder,
	start,
} from '../editor/history.ts';
import {
	previewLayout,
	readStored,
	widgetAt,
	widgetEdit,
	widgetMove,
	write,
} from '../editor/layout.ts';
import { patternContent } from '../editor/analysis-patterns.ts';
import { layouts, parts } from '../editor/analysis.ts';
import { inMode, layoutEditingMode, permissions, readOnly } from '../editor/supports.ts';

test('External Undo compares adjacent pages first and validates hints even after trimming', () => {
	const step = (revision) => readStored({ grids: [], grid_cells: [], widgets: [], revision });
	let history = start(step(0));
	for (let i = 1; i < MAX_ENTRIES; i++) history = commit(history, step(i), 'Edit');
	const removed = history.entries[1].id;
	const shifted = history.entries[2].id;
	history = commit(history, step(MAX_ENTRIES), 'Edit');
	assert.equal(history.entries.length, MAX_ENTRIES);
	const visited = [];
	const locate = (number, hint) => {
		visited.length = 0;
		return findSnapshot(
			history,
			(page) => {
				const { revision } = write(page);
				visited.push(revision);
				return revision === number;
			},
			hint,
		);
	};
	assert.equal(locate(MAX_ENTRIES - 1), history.cursor - 1);
	assert.deepEqual(visited, [MAX_ENTRIES - 1]);
	assert.equal(locate(2, shifted), 1);
	assert.deepEqual(visited, [2], 'A surviving snapshot moved when an earlier one was removed');
	assert.equal(locate(2, removed), 1);
	assert.equal(visited[0], MAX_ENTRIES - 1, 'A removed entry must not act on a reused index');
	assert.equal(locate(0, history.entries[0].id), 0);
	assert.deepEqual(visited, [0]);
	assert.equal(locate(-1, history.entries[history.cursor - 1].id), -1);
	assert.equal(visited.length, MAX_ENTRIES);
	assert.equal(new Set(visited).size, MAX_ENTRIES);
	history = commit(
		commit(commit(start(step(1)), step(2), 'Edit'), step(1), 'Revert'),
		step(2),
		'Repeat',
	);
	assert.equal(locate(1), 2, 'A copied value must not jump to a distant equal original');
	history = jump(history, 2);
	assert.equal(
		locate(2, history.entries[3].id),
		3,
		'Redo can restore a later occurrence of identical settings',
	);
	assert.deepEqual(visited, [2]);
});

test('Only successive steps of one active resize report a merged edit to Gutenberg', () => {
	const step = (revision) => readStored({ grids: [], grid_cells: [], widgets: [], revision });
	const resize = (previous, time, group = 'resize-0') =>
		commit(previous, step(time), 'Resize', group, time);
	const first = resize(start(step(0)), 100);
	const second = resize(first, 200);
	assert.ok(!first.merged);
	assert.ok(second.merged);
	assert.equal(second.cursor, first.cursor);
	assert.ok(!jump(second, 0).merged);
	assert.ok(!resize(second, 950).merged);
	assert.ok(!resize(second, 250, 'resize-1').merged);
	const third = resize(second, 300, 'resize-2');
	assert.ok(!resize(jump(third, second.cursor), 350).merged);
});

test('Late PHP order updates the original snapshots while preserving a dialog edit', () => {
	const item = (text) => ({ text, panels_info: { grid: 0, cell: 0, class: 'WP_Widget_Text' } });
	const source = {
		grids: [{ cells: 1 }],
		grid_cells: [{ grid: 0, weight: 1 }],
		widgets: { 0: item('Cliffs'), 1: item('Ridge'), 2: item('Beach') },
	};
	const order = { widgets: ['2', '1', '0'] };
	const original = readStored(source);
	const first = { row: 0, column: 0, position: 0 };
	const last = { ...first, position: 2 };
	const page = widgetEdit(original, first, {
		...widgetAt(original, first),
		instance: { text: 'Summit' },
	});
	const before = start(original);
	const applied = receiveOrder(commit(before, page, 'Edit'), source, order);
	assert.equal(applied.cursor, 1);
	assert.equal(applied.entries.length, 2);
	assert.equal(widgetAt(current(applied), last).key, widgetAt(original, first).key);
	assert.deepEqual(write(current(applied)).widgets, [
		item('Beach'),
		item('Ridge'),
		item('Summit'),
	]);
	const previous = current(jump(applied, 0));
	assert.deepEqual(previewLayout(previous).widgets, [
		item('Beach'),
		item('Ridge'),
		item('Cliffs'),
	]);
	assert.deepEqual(write(previous), source);
	const explicit = { ...source, widgets: Object.values(source.widgets) };
	const list = start(readStored(explicit));
	assert.equal(receiveOrder(list, explicit, order), list);
	assert.equal(receiveOrder(before, source, { widgets: ['2', '7', '0'] }), before);
	const moved = widgetMove(original, first, last);
	assert.equal(current(receiveOrder(start(moved), source, order)), moved);
	const replacement = readStored(structuredClone(source));
	const imported = commit(before, replacement, 'Replace');
	assert.equal(current(receiveOrder(imported, source, order, original)), replacement);
});

test('Gutenberg editing modes inherit edit locks without elevating pane permissions', () => {
	const attributes = new Map([
		['child', { lock: { move: true, remove: true } }],
		['group', { templateLock: 'all' }],
	]);
	const blocks = {
		getBlockParents: () => ['group'],
		getBlockAttributes: (id) => attributes.get(id),
		getTemplateLock: (id) => attributes.get(id)?.templateLock,
	};
	const mode = (overrides = {}) => layoutEditingMode({ ...blocks, ...overrides }, 'child');
	assert.equal(mode(), 'default');
	assert.equal(mode({ canEditBlock: (id) => id !== 'group' }), 'disabled');
	assert.equal(mode({ getBlockEditingMode: () => 'contentOnly' }), 'contentOnly');
	assert.equal(mode({ getBlockEditingMode: () => 'disabled' }), 'disabled');
	attributes.set('group', { templateLock: 'contentOnly' });
	assert.equal(mode(), 'disabled');
	assert.equal(mode({ getBlockEditingMode: () => 'default' }), 'default');
	attributes.set('group', { lock: { edit: true } });
	assert.equal(mode({ getBlockEditingMode: () => 'default' }), 'disabled');
	attributes.set('group', {});
	attributes.set('child', {
		metadata: { bindings: { panelsData: { source: 'custom/source' } } },
	});
	assert.equal(mode(), 'disabled');
	attributes.set('child', { metadata: { bindings: { content: { source: 'custom/source' } } } });
	assert.equal(mode(), 'default');
	const settings = permissions({ liveEditor: false, history: false });
	assert.equal(inMode(settings, 'default'), settings);
	assert.deepEqual(inMode(settings, 'contentOnly'), { ...readOnly, editWidget: true });
	assert.deepEqual(inMode(settings, 'disabled'), readOnly);
	assert.deepEqual(inMode(readOnly, 'contentOnly'), readOnly);
});

const layoutName = 'siteorigin-panels/layout-block';
test('Independent Layout IDs can share one settings object without sharing its occurrence order', () => {
	const data = { widgets: { coast: {}, 0: {}, 7: {} } };
	const entries = [
		{ builderId: 'pier', order: { widgets: ['coast', '7', '0'] } },
		{ builderId: 'ridge', order: { widgets: ['7', 'coast', '0'] } },
	];
	const blocks = {
		getClientIdsWithDescendants: () => ['ridge', 'pier', 'another'],
		getBlockName: () => layoutName,
		getBlock: (builder_id) => ({ attributes: { builder_id, panelsData: data } }),
	};
	assert.equal(orderForBlock(entries, blocks, 'pier'), entries[0].order);
	assert.equal(orderForBlock(entries, blocks, 'ridge'), entries[1].order);
	assert.equal(orderForBlock(entries, blocks, 'another'), undefined);
	assert.equal(orderForBlock(entries, blocks, 'pier'), entries[0].order);
});

test('Layout order belongs only to the currently edited entity and skips controlled descendants', () => {
	const initial = { postId: 42, layoutOrders: [{ order: { widgets: ['coast', '7', '0'] } }] };
	const page = { getCurrentPostId: () => 42 };
	assert.equal(entityOrders(page, initial), initial.layoutOrders);
	assert.equal(entityOrders({ getCurrentPostId: () => 41 }, initial), undefined);
	const template = { getCurrentPostId: () => 'ipsum//page' };
	assert.equal(entityOrders(template, initial), undefined);
	const records = [
		{ order: { widgets: ['0', '7', 'coast'] } },
		{ order: { widgets: ['7', 'coast', '0'] } },
	];
	const active = entityOrders(
		{ ...template, getCurrentPost: () => ({ siteoriginLayoutOrders: records }) },
		initial,
	);
	assert.equal(active, records);
	const widgets = { coast: {}, 7: {}, 0: {} };
	const document = {
		getClientIdsWithDescendants: () => ['child', 'first', 'pattern', 'second'],
		getBlockName: (id) => (id === 'source' ? 'core/block' : layoutName),
		getBlockParents: (id) => (id === 'child' ? ['part'] : id === 'pattern' ? ['source'] : []),
		areInnerBlocksControlled: (id) => id === 'part',
		getBlock: () => ({ attributes: { panelsData: { widgets } } }),
	};
	assert.equal(orderForBlock(active, document, 'child'), undefined);
	assert.equal(orderForBlock(active, document, 'pattern'), undefined);
	assert.equal(orderForBlock(active, document, 'first'), records[0].order);
	assert.equal(orderForBlock(active, document, 'second'), records[1].order);
});

const pattern = (ref, clientId) => ({
	name: 'core/block',
	clientId,
	attributes: { ref },
	markup: '<!-- wp:block {"ref":' + ref + '} /-->',
});
function board(clientId) {
	const widget = (text) => ({ text, panels_info: { grid: 0, cell: 0, class: 'WP_Widget_Text' } });
	const attributes = {
		builder_id: 'route',
		panelsData: {
			grids: [{ cells: 1 }],
			grid_cells: [{ grid: 0, weight: 1 }],
			widgets: { north: widget('north'), 7: widget('seven'), 0: widget('zero') },
		},
	};
	return {
		name: layoutName,
		clientId,
		attributes,
		markup: '<!-- wp:' + layoutName + ' ' + JSON.stringify(attributes) + ' /-->',
	};
}
const paragraph = (markup) => ({ name: 'core/paragraph', markup, attributes: {} });
const serialize = (items) => items.map((item) => item.markup).join('');

test('The page projection excludes Query previews and separate controlled sources', () => {
	const parents = {
		listItem: ['query', 'collection'],
		preview: ['part'],
		nested: ['other'],
		page: ['group'],
		direct: ['group', 'page'],
		notice: ['group', 'page', 'related'],
		aside: ['group', 'part'],
		header: [],
	};
	const names = {
		query: 'core/query',
		collection: 'core/post-template',
		part: 'core/template-part',
		group: 'core/group',
		related: 'core/block',
	};
	const slots = ['listItem', 'preview', 'nested', 'page'];
	const store = {
		getBlocksByName: () => slots,
		getBlockParents: (id) => parents[id],
		getBlockName: (id) => names[id] || (slots.includes(id) ? 'core/post-content' : layoutName),
		areInnerBlocksControlled: (id) => id === 'other',
	};
	const root = pageContentRoot(store);
	assert.equal(root, 'page');
	assert.equal(ownedLayout(store, 'direct', root), true);
	assert.equal(ownedLayout(store, 'direct'), false);
	assert.equal(ownedLayout(store, 'notice', root), false);
	assert.equal(ownedLayout(store, 'aside', root), false);
	assert.equal(ownedLayout(store, 'header', root), false);
	assert.equal(ownedLayout(store, 'header'), true);
	delete store.getBlocksByName;
	store.getClientIdsWithDescendants = () => Object.keys(parents);
	assert.equal(pageContentRoot(store), root);
	slots.pop();
	assert.equal(pageContentRoot(store), undefined);
});

test('Locked template canvases use the template order while post analysis keeps page order', () => {
	const page = [{ builderId: 'route', order: { widgets: ['0', 'north', '7'] } }];
	const template = [{ builderId: 'route', order: { widgets: ['north', '0', '7'] } }];
	const initial = { postId: 91, layoutOrders: page };
	const editor = {
		getCurrentPostId: () => 91,
		getCurrentTemplateId: () => 'theme//map',
		getRenderingMode: () => 'template-locked',
	};
	let available = false;
	const core = {
		hasEntityRecord: (...key) => {
			assert.deepEqual(key, ['postType', 'wp_template', 'theme//map']);
			return available;
		},
		getEditedEntityRecord: () => {
			assert.ok(available);
			return { siteoriginLayoutOrders: template };
		},
	};
	assert.equal(canvasOrders(editor, initial, core), undefined);
	available = true;
	assert.equal(canvasOrders(editor, initial, core), template);
	assert.equal(entityOrders(editor, initial), page);
	editor.getRenderingMode = () => 'post-only';
	assert.equal(canvasOrders(editor, initial, core), page);
});

test('A slug-only template part uses loaded records even before hasEntityRecord was available', () => {
	const part = { builderId: 'route', order: { widgets: ['north', '7', '0'] } };
	const blocks = {
		getClientIdsWithDescendants: () => ['header', 'layout'],
		getBlockParents: () => ['header'],
		getBlockName: (id) => (id === 'header' ? 'core/template-part' : layoutName),
		getBlock: (id) => (id === 'header' ? { attributes: { slug: 'bay' } } : board(id)),
	};
	const ready = new Set();
	let themes = 0;
	let records = 0;
	const entities = {
		hasFinishedResolution(name, key) {
			if (name === 'getCurrentTheme') assert.deepEqual(key, []);
			else assert.deepEqual(key.slice(0, 3), ['postType', 'wp_template_part', 'child//bay']);
			return ready.has(name);
		},
		getCurrentTheme() {
			themes++;
			return { stylesheet: 'child' };
		},
		getEditedEntityRecord() {
			records++;
			return { siteoriginLayoutOrders: [part] };
		},
		getEntityRecord() {
			assert.fail('Reading layout order started a view request');
		},
	};
	const lookup = () => orderForBlock([], blocks, 'layout', undefined, entities);
	assert.equal(lookup(), undefined);
	assert.equal(themes, 0);
	ready.add('getCurrentTheme');
	assert.equal(lookup(), undefined);
	assert.equal(records, 0);
	ready.add('getEditedEntityRecord');
	assert.equal(lookup(), part.order);
	assert.equal(records, 1);
	entities.hasEntityRecord = () => false;
	assert.equal(lookup(), undefined);
	assert.equal(records, 1);
});

test('Repeated nested patterns use the closest loaded record without resolving another context', () => {
	const order = (keys) => ({ builderId: 'route', order: { widgets: keys } });
	const own = order(['0', 'north', '7']);
	const part = order(['north', '7', '0']);
	const first = order(['7', '0', 'north']);
	const second = order(['north', '0', '7']);
	const parents = {
		header: ['part'],
		first: ['part', 'before', 'group'],
		second: ['part', 'before'],
		repeat: ['after'],
		missing: ['unknown'],
		entry: ['post'],
	};
	const dependencies = {
		part: { name: 'core/template-part', attributes: { theme: 'theme', slug: 'header' } },
		post: { name: 'core/post-content', attributes: {} },
		before: pattern(42, 'before'),
		after: pattern(42, 'after'),
		unknown: pattern(43, 'unknown'),
		group: { name: 'core/group', attributes: {} },
	};
	const blocks = {
		getClientIdsWithDescendants: () => Object.keys(parents),
		getBlockName: (id) => dependencies[id]?.name || layoutName,
		getBlock: (id) => dependencies[id] || board(id),
		getBlockParents: (id) => parents[id],
	};
	const entities = {
		hasEntityRecord: (kind, type, key) =>
			(type === 'wp_template_part' && key === 'theme//header') ||
			(type === 'page' && key === 90),
		getEditedEntityRecord: (kind, type) => {
			assert.ok(['wp_template_part', 'page'].includes(type));
			return { siteoriginLayoutOrders: [type === 'page' ? own : part] };
		},
		hasFinishedResolution: (name, key) => {
			assert.equal(name, 'getEntityRecord');
			return key[2] === 42;
		},
		getEntityRecord(...args) {
			assert.deepEqual(args, ['postType', 'wp_block', 42, { context: 'view' }]);
			return { siteoriginLayoutOrders: [first, second] };
		},
	};
	const lookup = (id, context) => orderForBlock([own], blocks, id, undefined, entities, context);
	assert.equal(lookup('first'), first.order);
	assert.equal(lookup('second'), second.order);
	assert.equal(lookup('repeat'), first.order);
	assert.equal(lookup('header'), part.order);
	assert.equal(lookup('missing'), undefined);
	assert.equal(lookup('entry'), undefined);
	assert.equal(lookup('entry', { postType: 'page', postId: 90 }), own.order);
	const tree = [dependencies.before, board('direct'), dependencies.after];
	const projection = patternContent(
		serialize(tree),
		tree,
		(id) => (id === 'before' ? [board('first'), board('second')] : [board('repeat')]),
		serialize,
		undefined,
		lookup,
	);
	const records = layouts(parts(projection.body, [own], projection.positions));
	assert.deepEqual(
		records.map((record) => record.layout.widgets.map((widget) => widget.text)),
		[
			['seven', 'zero', 'north'],
			['north', 'zero', 'seven'],
			['zero', 'north', 'seven'],
			['seven', 'zero', 'north'],
		],
	);
});

test('Synced patterns expand once per placement, retain native neighbours and stay outside the host order hints', () => {
	const first = pattern(8, 'before');
	const last = pattern(8, 'after');
	const page = [
		paragraph('<p>Opening</p>'),
		first,
		board('own'),
		last,
		paragraph('<p>Closing</p>'),
	];
	const raw = serialize(page);
	const entries = {
		before: [paragraph('<p>First override</p>'), board('a')],
		after: [paragraph('<p>Second override</p>'), board('b')],
	};
	const mapped = patternContent(raw, page, (id) => entries[id], serialize);
	assert.deepEqual(mapped.ids, ['a', 'own', 'b']);
	assert.deepEqual(mapped.positions, [-1, 0, -1]);
	const output = mapped.expand(raw);
	assert.match(output, /Opening.*First override.*Second override.*Closing/);
	assert.equal(mapped.expand('Prefix ' + raw + ' Suffix'), 'Prefix ' + output + ' Suffix');
	assert.equal(mapped.expand(raw.replaceAll(first.markup, raw)), output);
	assert.equal(mapped.expand(raw.replace(first.markup, raw)), output);
	assert.equal(
		mapped.expand(raw + raw),
		raw + raw,
		'Two intentional full repetitions are not a placeholder error',
	);
	const unrelated = raw.replaceAll(first.markup, pattern(12, 'foreign').markup);
	assert.equal(mapped.expand(unrelated), unrelated);
	const orders = [{ builderId: 'route', order: { widgets: ['north', '7', '0'] } }];
	const items = layouts(parts(output, orders, mapped.positions));
	assert.deepEqual(
		items[1].layout.widgets.map((item) => item.text),
		['north', 'seven', 'zero'],
	);
	assert.deepEqual(Object.keys(items[0].layout.widgets), ['0', '7', 'north']);
	assert.deepEqual(items[0], items[2]);
	assert.equal(mapped.current(), true);
	entries.before = [board('changed')];
	assert.equal(mapped.current(), false);
});

test('Only active controlled lists expand and recursive references stop before reading the same pattern', () => {
	const ref = pattern(5, 'parent');
	const sub = pattern(9, 'sub');
	const loop = pattern(5, 'loop');
	const source = [ref, board('end')];
	const state = { parent: [board('first'), sub], sub: [loop, board('second')] };
	const visited = [];
	const mapped = patternContent(
		serialize(source),
		source,
		(id) => {
			visited.push(id);
			return state[id];
		},
		serialize,
	);
	assert.deepEqual(visited, ['parent', 'sub']);
	assert.deepEqual(mapped.ids, ['first', 'second', 'end']);
	assert.equal(layouts(parts(mapped.body)).length, 3);
	const changed = serialize([pattern(404, 'unused'), board('end')]);
	assert.equal(
		patternContent(changed, source, (id) => state[id], serialize),
		undefined,
	);
	assert.equal(
		patternContent(
			serialize(source),
			source,
			() => {
				throw Error('Unavailable');
			},
			serialize,
		),
		undefined,
	);
	const partial = '<!-- wp:block {bad} /-->' + source[1].markup;
	assert.equal(
		patternContent(partial, source, () => [], serialize),
		undefined,
	);
});

test('Hidden pattern references never ask for children and a marker inside an opaque fallback stays untouched', () => {
	const ref = pattern(7, 'private');
	const auth = { siteoriginPremium: { disable_logged_out: true } };
	const shared = { ...ref, attributes: { ...ref.attributes, ...auth } };
	const own = board('page');
	const fallback =
		own.markup.replace(' /-->', ' -->') + ref.markup + '<!-- /wp:' + layoutName + ' -->';
	const underGroup = { name: 'core/group', attributes: auth, innerBlocks: [ref] };
	const tree = [shared, own, underGroup];
	const source =
		shared.markup +
		fallback +
		'<!-- wp:group ' +
		JSON.stringify(auth) +
		' -->' +
		ref.markup +
		'<!-- /wp:group -->';
	const mapped = patternContent(
		source,
		tree,
		() => assert.fail('Restricted child list accessed'),
		serialize,
	);
	assert.deepEqual(mapped.ids, ['page']);
	assert.equal(
		mapped.body,
		fallback + '<!-- wp:group ' + JSON.stringify(auth) + ' --><!-- /wp:group -->',
	);
	assert.equal(layouts(parts(mapped.body)).length, 1);
});

test('Core Hide is honored on both sides of a synced pattern reference, including its ancestor', () => {
	const hidden = { metadata: { blockVisibility: false } };
	const visible = { metadata: { blockVisibility: { viewport: { mobile: false } } } };
	const ref = (id, attrs, saved = attrs) => {
		const block = pattern(42, id);
		block.attributes = { ...block.attributes, ...attrs };
		block.markup = '<!-- wp:block ' + JSON.stringify({ ref: 42, ...saved }) + ' /-->';
		return block;
	};
	const group = (id, attrs, saved = attrs) => {
		const child = ref(id, {});
		return {
			name: 'core/group',
			attributes: attrs,
			innerBlocks: [child],
			markup:
				'<!-- wp:group ' +
				JSON.stringify(saved) +
				' -->' +
				child.markup +
				'<!-- /wp:group -->',
		};
	};
	const stray = group('hidden-old-ancestor', {}, hidden);
	stray.markup = stray.markup.replace('<!-- wp:block ', '<!-- /wp:separator --><!-- wp:block ');
	const tree = [
		ref('hidden-live', hidden, {}),
		ref('hidden-saved', {}, hidden),
		group('hidden-ancestor', hidden),
		group('hidden-saved-ancestor', {}, hidden),
		stray,
		group('public', visible),
		ref('public-instance', visible),
		board('last'),
	];
	const seen = [];
	const result = patternContent(
		serialize(tree),
		tree,
		(id) => {
			seen.push(id);
			return [board(id)];
		},
		serialize,
	);
	assert.deepEqual(seen, ['public', 'public-instance']);
	assert.deepEqual(result.ids, ['public', 'public-instance', 'last']);
	assert.equal(layouts(parts(result.body)).length, 3);
});

test('Pattern overrides affect only supported bound fields in this instance and never mutate the source', () => {
	const ref = pattern(7, 'current');
	ref.attributes.content = {
		Intro: { content: 'Custom title', className: 'injected' },
		Photo: { alt: 'New alt', url: 'wrong' },
	};
	const source = [
		{
			name: 'core/heading',
			attributes: {
				content: 'Original',
				className: 'base',
				metadata: {
					name: 'Intro',
					bindings: { __default: { source: 'core/pattern-overrides' } },
				},
			},
		},
		{
			name: 'core/image',
			attributes: {
				alt: 'Original',
				url: 'original.jpg',
				metadata: {
					name: 'Photo',
					bindings: {
						alt: { source: 'core/pattern-overrides' },
						url: { source: 'core/post-meta' },
					},
				},
			},
		},
		{ name: 'core/paragraph', attributes: { content: 'Local', metadata: { name: 'Intro' } } },
	];
	const before = structuredClone(source);
	const result = patternContent(
		ref.markup,
		[ref],
		() => source,
		(items) =>
			items
				.map(({ attributes }) =>
					[attributes.content, attributes.className, attributes.alt, attributes.url]
						.filter(Boolean)
						.join(' '),
				)
				.join('/'),
	);
	assert.equal(result.body, 'Custom title base/New alt original.jpg/Local');
	assert.deepEqual(source, before);
});

test('A public pattern may include public text around a post-restricted reference', () => {
	const parent = pattern(10, 'public');
	const child = pattern(20, 'nested');
	const omitted = pattern(20, 'direct');
	const own = board('page');
	const tree = [parent, own, omitted];
	const contents = [paragraph('<p>Public guide</p>'), child, board('local')];
	const approved = new Set([10]);
	const reads = [];
	const raw = serialize(tree);
	const result = patternContent(
		raw,
		tree,
		(id) => {
			assert.equal(id, 'public', 'A restricted source must not enter serialization');
			return contents;
		},
		serialize,
		undefined,
		undefined,
		(ref) => {
			reads.push(ref);
			return approved.has(ref);
		},
	);
	assert.deepEqual(reads, [10, 20]);
	assert.deepEqual(result.ids, ['local', 'page']);
	assert.deepEqual(result.positions, [-1, 0]);
	assert.equal(result.body, serialize([contents[0], contents[2], own]));
	assert.equal(result.expand(raw), result.body);
	assert.equal(result.current(), true);
	approved.add(20);
	assert.equal(result.current(), false, 'Delayed access data can arrive without a block edit');
	const visible = patternContent(
		raw,
		tree,
		(id) => (id === 'public' ? contents : [board(id)]),
		serialize,
		undefined,
		undefined,
		(ref) => approved.has(ref),
	);
	assert.deepEqual(visible.ids, ['nested', 'local', 'page', 'direct']);
	approved.delete(10);
	assert.equal(visible.current(), false);
});

test('A withheld Layout-only pattern leaves ordinary native content available', () => {
	const hidden = pattern(20, 'protected');
	const visible = paragraph('<p>Public introduction</p>');
	const tree = [visible, hidden];
	const raw = serialize(tree);
	const projection = patternContent(
		raw,
		tree,
		() => assert.fail('Private children read'),
		serialize,
		undefined,
		undefined,
		() => false,
	);
	assert.deepEqual(projection.ids, []);
	assert.equal(projection.expand(raw), visible.markup);
	assert.equal(projection.withheld, true);
	assert.equal(projection.current(), true);
});

test('A pattern needs a public source even while active and resolved records disagree', () => {
	const visible = {
		status: 'publish',
		siteoriginPatternPublic: true,
		siteoriginCanDetachLayout: false,
	};
	const privateCopy = { ...visible, siteoriginPatternPublic: false };
	const eligible = (current, view, contains = true, pending) =>
		publicPattern(
			{
				hasEntityRecord: () => !!current,
				getEditedEntityRecord: () => current,
				hasFinishedResolution: (_name, args) => !!view && args.length === 4,
				getEntityRecord: () => view,
				getEntityRecordEdits: (...key) => {
					assert.deepEqual(key, ['postType', 'wp_block', 23]);
					return pending;
				},
			},
			23,
			contains,
		);
	assert.equal(
		eligible(visible),
		true,
		'Public text outside conditional children remains available',
	);
	assert.equal(eligible(undefined, visible), true);
	assert.equal(eligible(undefined, visible, true, { status: 'draft' }), false);
	assert.equal(eligible(undefined, visible, true, { password: 'temporary' }), false);
	assert.equal(eligible(undefined, visible, true, { title: 'Updated name' }), true);
	assert.equal(eligible(undefined, undefined, false, { status: 'publish' }), false);
	assert.equal(eligible(visible, privateCopy), false);
	assert.equal(eligible(privateCopy, visible), false);
	assert.equal(eligible(visible, { ...visible, status: 'draft' }), false);
	assert.equal(eligible({ ...visible, password: 'protected' }, visible), false);
	assert.equal(eligible({ status: 'publish' }), false);
	assert.equal(
		eligible({ status: 'publish' }, undefined, false),
		true,
		'Ordinary native content',
	);
	assert.equal(
		eligible({ status: 'publish', siteoriginCanDetachWidgets: false }, undefined, false),
		false,
	);
	assert.equal(eligible(undefined), false);
});

test('Clipboard review follows both the active pattern source and its nested references', () => {
	const visible = {
		status: 'publish',
		siteoriginPatternPublic: true,
		siteoriginCanDetachLayout: false,
	};
	const root = {
		getCurrentPostType: () => 'wp_block',
		getCurrentPostId: () => '32',
		getCurrentPost: () => visible,
	};
	const blocks = { getBlockName: () => 'core/group' };
	const hidden = { ...visible, siteoriginPatternPublic: false };
	const leaves = (core, editor = root) => leavesPatternRule(editor, core, blocks, 'layout');
	assert.equal(leaves({}), false, 'An unrelated protected child does not restrict the parent');
	assert.equal(leaves({}, { ...root, getCurrentPost: () => hidden }), true);
	assert.equal(
		leaves({}, { ...root, getCurrentPost: () => ({ ...visible, id: 73 }) }),
		true,
		'A previous pattern cannot authorize the next one',
	);
	assert.equal(leaves({ getEntityRecordEdits: () => ({ status: 'draft' }) }), true);
	assert.equal(leaves({}, { ...root, getCurrentPost: () => undefined }), true);
	assert.equal(
		leaves({}, { ...root, getCurrentPost: () => hidden, getCurrentPostType: () => 'page' }),
		false,
	);
	blocks.getBlockParents = () => ['owner', 'wrapper'];
	blocks.getBlockName = (id) => (id === 'owner' ? 'core/block' : 'core/group');
	blocks.getBlockAttributes = () => ({ ref: 78 });
	const core = {
		hasEntityRecord: () => true,
		getEditedEntityRecord: (_kind, _type, id) => (id === 78 ? hidden : visible),
	};
	assert.equal(leaves(core), true);
	core.getEditedEntityRecord = () => visible;
	assert.equal(leaves(core), false);
});
