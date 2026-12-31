import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
	collect,
	emptyFormMemory,
	listedControls,
	pathFor,
	readForm,
	widgetOptionsName,
} from '../editor/controls.ts';

const prefix = 'widget-repeater[991]';
test('Unchanged widget textareas retain line endings while neighboring controls can change', () => {
	const original = {
		notes: 'Up\r\nthe river.\rOn foot.\n',
		stops: ['Hill\r\nStation', 'Blue\rLake'],
		repeater: [{ text: 'Far\r\nBank', extension: {} }],
		input: 'Old\r\nValue',
	};
	const field = (path, value, tagName = 'TEXTAREA') => ({
		name: prefix + path,
		tagName,
		value,
		type: tagName.toLowerCase(),
		dataset: {},
		matches: () => false,
	});
	const inputs = [
		field('[notes]', 'Up\nthe river.\nOn foot.\n'),
		field('[stops][]', 'Hill\nStation'),
		field('[stops][]', 'Blue\nLake'),
		field('[repeater][0][text]', 'Far\nBank'),
		field('[input]', 'Old\nValue', 'INPUT'),
	];
	const read = () => readForm({ querySelectorAll: () => inputs }, prefix, original);
	const expected = { ...original, input: 'Old\nValue' };
	assert.deepEqual(read(), expected);
	inputs[2].value = 'South\nGate';
	inputs[3].value = '';
	assert.deepEqual(read(), {
		...expected,
		stops: ['Hill\r\nStation', 'South\nGate'],
		repeater: [{ text: '', extension: {} }],
	});
	assert.equal(original.repeater[0].text, 'Far\r\nBank');
});

test('Removing the final list item clears only lists the widget actually displayed', () => {
	const field = (path, disabled = false) => ({
		name: prefix + path,
		value: 'summit',
		type: 'text',
		dataset: {},
		matches: () => disabled,
	});
	const form = (...entries) => ({ querySelectorAll: () => entries });
	const original = {
		icons: ['first', 'second'],
		hidden: ['preserve'],
		locked: ['kept'],
		repeater: [{ links: ['per-row'] }],
	};
	const lists = listedControls(
		form(
			field('[icons][]'),
			field('[icons][]'),
			field('[locked][]', true),
			field('[repeater][0][links][]'),
		),
		prefix,
	);
	const read = (...fields) => readForm(form(...fields), prefix, original, '', lists);
	assert.deepEqual(read(field('[icons][]', true)), original);
	assert.deepEqual(read(field('[icons][]')), { ...original, icons: ['summit'] });
	assert.deepEqual(read(), { ...original, icons: [] });
	assert.deepEqual(read(field('[icons]')), { ...original, icons: 'summit' });
	assert.deepEqual(original.icons, ['first', 'second']);
});
test('Widget Options shares only the marked settings group for this exact form number', () => {
	const marker = { name: 'widgets[991][siteorigin]', value: '1', type: 'hidden' };
	const map = widgetOptionsName(prefix, 'repeater', [marker]);
	assert.equal(widgetOptionsName(prefix, 'other', [marker]), undefined);
	assert.equal(widgetOptionsName(prefix, 'repeater', []), undefined);
	assert.equal(widgetOptionsName(prefix, 'repeater', [{ ...marker, value: '0' }]), undefined);
	assert.equal(widgetOptionsName(prefix, 'repeater', [{ ...marker, type: 'text' }]), undefined);
	assert.equal(widgetOptionsName('widget-repeater[12]', 'repeater', [marker]), undefined);
	const group = 'widgets[991][extended_widget_opts]';
	assert.equal(
		map(group + '[devices][mobile]'),
		prefix + '[extended_widget_opts][devices][mobile]',
	);
	for (const name of [
		'widgets[991][title]',
		'widgets[991][extended_widget_opts_name]',
		'widgets[12][extended_widget_opts][devices]',
		marker.name,
	])
		assert.equal(pathFor(map(name), prefix), null);
});
test('widget form fields use only their own exact prefix and structural names', () => {
	assert.deepEqual(pathFor(prefix + '[tabs][1][content]', prefix), ['tabs', '1', 'content']);
	assert.deepEqual(pathFor(prefix + '[selected][]', prefix), ['selected', '']);
	for (const key of [
		'',
		'other[1]',
		prefix + 'zz',
		prefix + '[foo]bar',
		prefix + '[__proto__]',
		prefix + '[prototype][x]',
	])
		assert.equal(pathFor(key, prefix), null);
});
test('checkboxes, radios, repeated field groups and missing inputs follow PHP form semantics', () => {
	const original = {
		flag: true,
		options: ['removed'],
		opaque: { ok: true },
		tabs: [{ text: 'old 1' }, { text: 'old 2' }, { text: 'removed' }],
	};
	const actual = collect(original, prefix, [
		{ name: prefix + '[flag]' },
		{ name: prefix + '[choice]', value: 'yes' },
		{ name: prefix + '[choice]' },
		{ name: prefix + '[options][]', value: 'A' },
		{ name: prefix + '[options][]' },
		{ name: prefix + '[options][]', value: 'B' },
		{ name: prefix + '[tabs][0][text]', value: 'First' },
		{ name: prefix + '[tabs][1][text]', value: 'Second' },
		{ name: prefix + '[tabs][1][colors][]', value: 'red' },
		{ name: prefix + '[tabs][1][colors][]', value: 'blue' },
		{ name: 'other-widget[1][opaque]', value: 'ignored' },
	]);
	assert.deepEqual(actual, {
		choice: 'yes',
		options: ['A', 'B'],
		opaque: { ok: true },
		tabs: [{ text: 'First' }, { text: 'Second', colors: ['red', 'blue'] }],
	});
	assert.equal(original.tabs.length, 3);
});
test('hidden empty values and unchecked fields do not overwrite a checked option', () => {
	const entries = [
		{ name: prefix + '[enabled]', value: '0' },
		{ name: prefix + '[enabled]', value: '1' },
		{ name: prefix + '[enabled]' },
		{ name: prefix + '[tags][]' },
	];
	assert.deepEqual(collect({ tags: ['prior'] }, prefix, entries), { enabled: '1', tags: [] });
});

test('editing a pane label preserves its disabled layout and extension metadata', () => {
	const layout = {
		grids: [{ cells: 1 }],
		grid_cells: [{ grid: 0 }],
		widgets: [{ text: 'Saved' }],
	};
	const original = {
		panes: [
			{
				title: 'First',
				layout,
				settings: { accent: 'blue', enabled: true, options: ['one', 'two'] },
			},
			{ title: 'Removed', layout },
		],
	};
	const updated = collect(original, prefix, [
		{ name: prefix + '[panes][0][title]', value: 'Edited' },
		{ name: prefix + '[panes][0][settings][enabled]' },
		{ name: prefix + '[panes][0][settings][options][]', value: 'one' },
	]);
	assert.deepEqual(updated, {
		panes: [{ title: 'Edited', layout, settings: { accent: 'blue', options: ['one'] } }],
	});
	assert.equal(original.panes.length, 2);
	assert.equal(original.panes[0].settings.enabled, true);
});

test('An explicit empty repeater starts a fresh list while keeping hidden parts of surviving rows', () => {
	const original = {
		acf: {
			field_choices: ['1'],
			field_tours: {
				'row-0': { field_title: 'First', field_disabled: 'Preserved' },
				'row-1': { field_title: 'Deleted' },
			},
		},
	};
	const result = collect(original, prefix, [
		{ name: prefix + '[acf][field_choices]', value: '' },
		{ name: prefix + '[acf][field_choices][]', value: '0' },
		{ name: prefix + '[acf][field_choices][]' },
		{ name: prefix + '[acf][field_tours]', value: '' },
		{ name: prefix + '[acf][field_tours][row-0][field_title]', value: 'Changed' },
	]);
	assert.deepEqual(result.acf, {
		field_choices: ['0'],
		field_tours: { 'row-0': { field_title: 'Changed', field_disabled: 'Preserved' } },
	});
	assert.ok(original.acf.field_tours['row-1']);
});

test('Legacy multiple selectors without [] keep every selected option, including zero', () => {
	const select = (path, ...choices) => ({
		tagName: 'SELECT',
		name: prefix + path,
		multiple: true,
		selectedOptions: choices.map((value) => ({ value })),
		matches: () => false,
	});
	const original = { tides: ['other'], services: ['early'], hidden: 0 };
	const read = (...fields) => readForm({ querySelectorAll: () => fields }, prefix, original);
	assert.deepEqual(
		read(select('[tides]', '0', 'high'), select('[services][]', 'early', 'late')),
		{ tides: ['0', 'high'], services: ['early', 'late'], hidden: 0 },
	);
	assert.deepEqual(read(select('[tides]', 'low'), select('[services][]', 'late')), {
		tides: 'low',
		services: ['late'],
		hidden: 0,
	});
	assert.deepEqual(read(select('[tides]'), select('[services][]')), {
		services: [],
		hidden: 0,
	});
});

test('Empty checked values and filtered checkbox and radio groups respect selection', () => {
	const choice = (type, path, checked, value, filter) => ({
		tagName: 'INPUT',
		name: prefix + path,
		dataset: { panelsFilter: filter },
		type,
		value,
		checked,
		matches: () => false,
	});
	const fields = [
		choice('checkbox', '[return]', true, ''),
		choice('checkbox', '[fare]', true, '0'),
		choice('checkbox', '[alerts]', false, 'true', 'json_parse'),
		choice('radio', '[route]', true, '{"number":0}', 'json_parse'),
		choice('radio', '[route]', false, '{"number":4}', 'json_parse'),
		choice('radio', '[seat]', true, ''),
	];
	assert.deepEqual(readForm({ querySelectorAll: () => fields }, prefix, { alerts: true }), {
		return: true,
		fare: '0',
		route: { number: 0 },
		seat: '',
	});
});

test('Empty field checks expire on document switches and never replay a late response', () => {
	let now = 1;
	const memory = emptyFormMemory(() => now);
	const text = { title: 'Coast' };
	const ask = (postId = 10, widget = 'Text', value = text) =>
		memory.request(postId, widget, value);
	const interrupted = ask();
	assert.ok(ask(), 'A failed request must not suppress Retry');
	interrupted();
	assert.equal(ask(), undefined);
	assert.ok(ask(10, 'Calendar'));
	assert.ok(ask(10, 'Text', { ...text }));
	assert.ok(ask(20));
	assert.ok(ask(10), 'Returning to the first post gets a fresh result');
	const arrive = ask();
	memory.clear();
	arrive();
	assert.ok(ask(), 'A change while loading invalidates even a matching response');
	ask()();
	assert.equal(ask(), undefined);
	now += 30_000;
	assert.ok(ask());
});
