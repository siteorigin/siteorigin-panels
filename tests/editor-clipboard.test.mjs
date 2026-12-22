import assert from 'node:assert/strict';
import { test } from 'node:test';
import { emptyPage, newRow, rowInsert } from '../editor/layout.ts';
import { encode, MAX_BYTES, unpack } from '../editor/transfer.ts';

// Exercise both clipboard destinations without using a real browser clipboard.
function browser(t) {
	const device = [];
	const tab = new Map();
	const options = {
		ajaxUrl: '/coast/wp-admin/admin-ajax.php',
		legacyOptions: { user: 23 },
	};
	const environment = {
		window: { SiteOriginPanelsConfig: options },
		location: { href: 'https://test.invalid/coast/wp-admin/post.php' },
		navigator: { clipboard: { writeText: async (text) => device.push(text.length) } },
		sessionStorage: {
			getItem: (key) => tab.get(key) ?? null,
			setItem: (key, value) => tab.set(key, value),
			removeItem: (key) => tab.delete(key),
		},
	};
	for (const [key, value] of Object.entries(environment)) {
		const previous = Object.getOwnPropertyDescriptor(globalThis, key);
		Object.defineProperty(globalThis, key, { value, configurable: true });
		t.after(() => {
			if (previous) Object.defineProperty(globalThis, key, previous);
			else delete globalThis[key];
		});
	}
	return { device, tab, options };
}

test('A refused copy keeps the last usable item in the editor, the tab and the device', async (t) => {
	const { device, tab, options } = browser(t);
	const { copied, copy, discardCopied, stageTransfer } = await import('../editor/clipboard.ts');
	const page = rowInsert(emptyPage(), 0, newRow());
	const value = encode(page);
	assert.equal(await copy(page), 'system');
	assert.equal(copied(), value);
	const previous = new Map(tab);

	// The editor counts UTF-16 code units. The clipboard limit is in bytes.
	const large = { ...page, extra: { notes: '潮'.repeat(Math.ceil(MAX_BYTES / 3)) } };
	const text = encode(large);
	assert.ok(text.length < MAX_BYTES);
	assert.throws(() => stageTransfer(text), /size/);
	await assert.rejects(copy(large), /size/);
	assert.throws(() => unpack(text), /size/);
	await assert.rejects(copy(emptyPage()), /clipboard/);
	assert.ok(copied() === value);
	assert.deepEqual(tab, previous);
	assert.deepEqual(device, [value.length]);

	options.ajaxUrl = '/moor/wp-admin/admin-ajax.php';
	assert.equal(copied(), '');
	options.ajaxUrl = '/coast/wp-admin/admin-ajax.php';
	options.legacyOptions.user = 24;
	assert.equal(copied(), '');
	options.legacyOptions.user = 23;
	assert.equal(copied(), value);
	discardCopied();
	assert.equal(copied(), '');
	assert.equal(tab.size, 0);
	assert.deepEqual(device, [value.length]);
});
