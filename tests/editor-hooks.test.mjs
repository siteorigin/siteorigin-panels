import { test } from 'node:test';
import assert from 'node:assert/strict';
import { announce, editorFilter } from '../editor/hooks.ts';

test('Editor hooks keep validation refusals distinct from missing listeners and thrown errors', (t) => {
	const prior = globalThis.wp;
	t.after(() => {
		if (prior === undefined) delete globalThis.wp;
		else globalThis.wp = prior;
	});
	const widget = { instance: { id: 9 } };
	const reports = [];
	globalThis.wp = {};
	assert.deepEqual(editorFilter('beforeApplyWidget', widget), { ok: true, value: widget });
	const refusal = Error('Check the widget');
	globalThis.wp.hooks = {
		applyFilters(event, data, original, isNew) {
			assert.equal(event, 'siteorigin.panels.beforeApplyWidget');
			assert.equal(data, widget);
			if (isNew) return false;
			if (original === widget) throw refusal;
			return { ...data, created: false };
		},
		doAction(event, error, name) {
			if (event === 'siteorigin.panels.extensionError') {
				reports.push([name, error]);
				throw Error('The reporter failed');
			}
			if (event === 'siteorigin.panels.changed') throw Error('Failed update');
		},
	};
	assert.deepEqual(editorFilter('beforeApplyWidget', widget, null, true), {
		ok: true,
		value: false,
	});
	assert.deepEqual(editorFilter('beforeApplyWidget', widget, null, false), {
		ok: true,
		value: { ...widget, created: false },
	});
	assert.deepEqual(editorFilter('beforeApplyWidget', widget, widget, false), {
		ok: false,
		error: refusal,
	});
	announce('changed', widget);
	assert.deepEqual(
		reports.map(([name, error]) => [name, error.message]),
		[
			['beforeApplyWidget', 'Check the widget'],
			['changed', 'Failed update'],
		],
	);
});
