import assert from 'node:assert/strict';
import { test } from 'node:test';
import { attachmentId, galleryIds } from '../editor/media-ids.ts';

test('Media controls accept padded decimal IDs and never infer them from unrelated values', () => {
	for (const id of [24, '24', '0024']) assert.equal(attachmentId(id), 24);
	for (const id of [
		null,
		true,
		0,
		'0',
		-1,
		27.5,
		'1e2',
		'0x12',
		[12],
		{ id: 12 },
		'12#640x480',
		Number.MAX_SAFE_INTEGER + 1,
	]) {
		assert.equal(attachmentId(id), 0);
	}
});

test('Gallery IDs follow the surviving WordPress order across sparse maps and strings', () => {
	const source = Object.freeze({ 0: '011', 2: 7, 18994: 32 });
	const named = Object.assign(Object.create({ inherited: 89 }), { west: 11, north: 7, east: 32 });
	for (const ids of [
		source,
		named,
		'11 011, 007\n32',
		[11, 11, 7, '32'],
		[null, 11, true, 7, '1e2', [87], 32],
	]) {
		assert.deepEqual(galleryIds(ids), [11, 7, 32]);
	}
	assert.deepEqual(galleryIds(28), [28]);
	assert.deepEqual(galleryIds(undefined), []);
	assert.deepEqual(Object.keys(source), ['0', '2', '18994']);
});
