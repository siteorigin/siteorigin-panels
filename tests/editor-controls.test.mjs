import assert from 'node:assert/strict';
import { test } from 'node:test';
import { choiceIndex } from '../editor/widget-catalog.ts';
import { holdSave } from '../editor/validation.ts';

test('In-progress widget validation never queues a save during character composition', (t) => {
	const host = globalThis.window;
	t.after(() => {
		if (host === undefined) delete globalThis.window;
		else globalThis.window = host;
	});
	globalThis.window = new EventTarget();
	const press = (modifiers = {}) =>
		window.dispatchEvent(
			Object.assign(new Event('keydown', { cancelable: true }), {
				key: 's',
				ctrlKey: true,
				...modifiers,
			}),
		);
	const controller = new AbortController();
	const release = holdSave(controller.signal);
	assert.equal(press({ isComposing: true }), true);
	assert.equal(press({ keyCode: 229 }), true);
	assert.equal(press({ shiftKey: true }), true);
	assert.equal(press({ altKey: true }), true);
	assert.equal(release(), false);
	const complete = holdSave(controller.signal);
	assert.equal(press(), false);
	assert.equal(complete(), true);
	assert.equal(complete(), false);
	const aborted = holdSave(controller.signal);
	assert.equal(press(), false);
	controller.abort();
	assert.equal(aborted(), false);
	assert.equal(press(), true);
});

test('Widget arrows follow the displayed columns, including a shorter final row', () => {
	for (const rtl of [false, true]) {
		const next = rtl ? 'ArrowLeft' : 'ArrowRight';
		const previous = rtl ? 'ArrowRight' : 'ArrowLeft';
		for (let width = 1; width <= 6; width++) {
			for (let count = 1; count <= 42; count++) {
				const items = Array.from({ length: count }, (_, i) => i);
				const rows = [];
				while (items.length) rows.push(items.splice(0, width));
				for (const [r, row] of rows.entries()) {
					for (const [c, index] of row.entries()) {
						const go = (key) => choiceIndex(key, index, count, width, rtl);
						assert.equal(go(next), row[c + 1] ?? index);
						assert.equal(go(previous), row[c - 1] ?? index);
						assert.equal(go('ArrowUp'), rows[r - 1]?.[c] ?? -1);
						assert.equal(
							go('ArrowDown'),
							rows[r + 1]?.[c] ?? rows[r + 1]?.at(-1) ?? index,
						);
						assert.equal(go('Home'), 0);
						assert.equal(go('End'), count - 1);
						assert.equal(go('Tab'), undefined);
					}
				}
			}
		}
	}
	assert.equal(choiceIndex('Home', 0, 0, 1, false), undefined);
	assert.equal(choiceIndex('ArrowDown', 0, 2, 0, true), undefined);
});
