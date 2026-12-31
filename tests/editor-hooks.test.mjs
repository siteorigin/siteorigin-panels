import { test } from 'node:test';
import assert from 'node:assert/strict';
import { guardBackspace, keepDialog } from '../editor/focus.ts';
import { announce, editorFilter } from '../editor/hooks.ts';

test('Only an unmodified Backspace on a Layout button suppresses browser navigation', () => {
	function key(extra = {}, button = true) {
		const result = [];
		guardBackspace({
			key: 'Backspace',
			target: { matches: () => button },
			nativeEvent: {},
			preventDefault: () => result.push('prevent'),
			stopPropagation: () => result.push('stop'),
			...extra,
		});
		return result;
	}
	assert.deepEqual(key(), ['prevent', 'stop']);
	assert.deepEqual(key({}, false), []);
	assert.deepEqual(key({ key: 'Enter' }), []);
	assert.deepEqual(key({ nativeEvent: { isComposing: true } }), []);
	for (const name of ['altKey', 'ctrlKey', 'metaKey', 'shiftKey', 'defaultPrevented'])
		assert.deepEqual(key({ [name]: true }), []);
});

test('Dialogs follow the registered palette keys after local shortcuts and composition', (t) => {
	const previous = globalThis.wp;
	t.after(() => {
		if (previous === undefined) delete globalThis.wp;
		else globalThis.wp = previous;
	});
	function type(key, props = {}, handled = false) {
		const calls = [];
		keepDialog({
			nativeEvent: { key, metaKey: true, ...props },
			defaultPrevented: handled,
			stopPropagation: () => calls.push('stop'),
			preventDefault: () => calls.push('prevent'),
		});
		return calls;
	}
	globalThis.wp = {};
	assert.deepEqual(type('k'), []);
	const mapping = [{ modifier: 'primary', character: 'k' }];
	wp.commands = { useCommand() {} };
	wp.keycodes = { isKeyboardEvent: { primary: (e, key) => e.metaKey && e.key === key } };
	wp.data = {
		select: (store) =>
			store === 'core/keyboard-shortcuts' && {
				getAllShortcutKeyCombinations: (name) => (name === 'core/commands' ? mapping : []),
			},
	};
	assert.deepEqual(type('k'), ['prevent', 'stop']);
	assert.deepEqual(type('k', { metaKey: false, ctrlKey: true }), []);
	assert.deepEqual(type('k', { isComposing: true }), []);
	assert.deepEqual(type('k', { keyCode: 229 }), []);
	assert.deepEqual(type('k', {}, true), []);
	mapping[0].character = 'j';
	assert.deepEqual(type('k'), []);
	assert.deepEqual(type('j'), ['prevent', 'stop']);
});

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
