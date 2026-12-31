import assert from 'node:assert/strict';
import { test } from 'node:test';
import { styleImage } from '../editor/style-image.ts';

test('Styles distinguish a marked image from a library attachment and its separate fallback', () => {
	const fallback = '/uploads/cache.png';
	for (const source of [
		'/uploads/June%20walk.jpg',
		'//cdn.example.test/tide.jpg',
		'https://example.test/path?v=1',
	]) {
		const external = source + '#640x480';
		assert.deepEqual(styleImage(external, fallback), {
			attachment: 0,
			external,
			fallback,
			present: true,
		});
	}
	assert.deepEqual(styleImage('0032', fallback), {
		attachment: 32,
		external: '',
		fallback,
		present: true,
	});
	assert.equal(styleImage('0', fallback).present, true);
});

test('Missing media and non-URL style inputs never select accidental attachment IDs', () => {
	const empty = { attachment: 0, external: '', fallback: '', present: false };
	for (const id of [
		null,
		false,
		true,
		'0',
		-2,
		'0x100',
		[2],
		1.2,
		Number.MAX_SAFE_INTEGER + 12,
		{},
		'22#5x10',
		'/file.jpg#00x2',
		'javascript:alert(1)#1x1',
		'ftp://cdn.example.test/x.png#2x4',
		'//name:pass@cdn.example.test/x.png#2x4',
	]) {
		assert.deepEqual(styleImage(id, 'false'), empty);
	}
	for (const missing of [0, '0', 'false', false, null])
		assert.deepEqual(styleImage(0, missing), empty);
});
