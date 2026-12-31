import assert from 'node:assert/strict';
import { test } from 'node:test';
import { verifyCalls } from '../tools/ci/hooks.mjs';

test('Require every historical dispatch, including its kind and all earlier arguments', () => {
	const contract = { action: { start: 0 }, filter: { options: 2 } };
	const start = { action: { start: 0 } };
	const options = { filter: { options: 3, unrelated: 0 } };
	assert.equal(verifyCalls(contract, [start, options]), 2);
	assert.throws(() => verifyCalls(contract, [start]), /No Page Builder dispatch for options/);
	assert.throws(() => verifyCalls(contract, [{ filter: { start: 0 } }]), /Changed hook type/);
	for (const count of [1, '2', null])
		assert.throws(
			() => verifyCalls(contract, [start, options, { filter: { options: count } }]),
			/expected at least 2/,
		);
});

test('A sanitizer, its bulk variant and the corresponding form field are three filters', () => {
	const field = 'siteorigin_panels_style_field_';
	const contract = {
		filter: {
			[field + '{type}']: 5,
			[field + 'sanitize_{type}']: 5,
			[field + 'sanitize_all_{type}']: 5,
			'origin_widget_presets_{widget}_{style}': 1,
			'siteorigin_panels_load_layout_{id}': 1,
		},
	};
	const report = {
		filter: {
			[field + 'sanitize_color']: 5,
			[field + 'sanitize_all_color']: 5,
			origin_widget_presets_button_alpine: 1,
			'siteorigin_panels_load_layout_river-walk': 1,
		},
	};
	assert.throws(() => verifyCalls(contract, [report]), /style_field_\{type\}/);
	report.filter[field + 'color'] = 5;
	assert.equal(verifyCalls(contract, [report]), 5);
});
