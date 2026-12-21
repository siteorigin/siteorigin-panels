import assert from 'node:assert/strict';
import { test } from 'node:test';
import { weights } from '../editor/layout.ts';
import { initialRow, configuredPresets, colorKey, swatches } from '../editor/presets.ts';

test('Default columns retain independent styles while invalid presets have a safe fallback', () => {
	const source = [{ weight: '20', style: { padding: '4px' } }, { weight: 35 }, { weight: 45 }];
	const one = initialRow(source);
	const two = initialRow(source);
	assert.deepEqual(weights(one), [0.2, 0.35, 0.45]);
	one.columns[0].fields.style.padding = '8px';
	assert.equal(two.columns[0].fields.style.padding, '4px');
	assert.equal(source[0].style.padding, '4px');
	assert.notEqual(two.columns[0].key, one.columns[0].key);
	for (const item of [
		[],
		{},
		[0, 1],
		[NaN, 1],
		[{ weight: Infinity }, 1],
		[false, true],
		Array(33).fill(1),
	]) {
		assert.deepEqual(weights(initialRow(item)), [0.5, 0.5]);
	}
});

test('Filtered widths retain order, names and precise proportions while omitting malformed pairs', () => {
	const base = [{ label: 'Equal', values: [1, 1], ratio: 1, reverse: false }];
	const groups = {
		2: [
			[50, 50],
			[1, 1],
			[61.8, 38.2],
			[0, 1],
			[1, 2, 3],
			[2, -1],
			['oops', '1'],
		],
	};
	const layouts = {
		news: { title: 'Side rail', columns: [{ weight: 2 }, { weight: 3 }] },
		a: [0.5, 0.5],
	};
	const entries = configuredPresets(2, groups, layouts, base);
	assert.deepEqual(
		entries.map((item) => item.label),
		['Equal', '61.8 · 38.2', 'Side rail'],
	);
	assert.deepEqual(entries[2].values, [0.4, 0.6]);
	assert.deepEqual(configuredPresets(2, {}, [], base), []);
	assert.deepEqual(configuredPresets(2, undefined, undefined, base), base);
});

test('Color labels resolve stored numeric and named choices both ways while preserving no color', () => {
	const prefs = { default: 'lake', migrations: { 1: 'lake', 2: 'meadow' } };
	assert.equal(colorKey(undefined, { lake: '#369' }, prefs), 'lake');
	assert.equal(colorKey('', { lake: '#369' }, prefs), '');
	assert.equal(colorKey(2, { meadow: '#396' }, prefs), 'meadow');
	assert.equal(colorKey('meadow', { 2: '#396' }, prefs), '2');
	assert.equal(colorKey('unknown', { lake: '#369' }, prefs), '');
	assert.equal(colorKey('constructor', { lake: '#369' }, prefs), '');
});

test('Color swatches accept theme entries and associative PHP arrays without repeating or loading URLs', () => {
	const options = {
		3: '#AABBCC',
		4: '#aabbcc',
		7: { color: '#456', name: 'Deep water' },
		8: 'rgba(32,87,96,.55)',
		9: 'url(https://example.test/ignored)',
		10: '',
		11: true,
	};
	assert.deepEqual(swatches(options), [
		{ name: '#AABBCC', color: '#AABBCC' },
		{ name: 'Deep water', color: '#456' },
		{ name: 'rgba(32,87,96,.55)', color: 'rgba(32,87,96,.55)' },
	]);
	assert.deepEqual(swatches(false), []);
});
