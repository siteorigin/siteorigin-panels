import assert from 'node:assert/strict';
import { test } from 'node:test';
import { needsSaveReview, postSaveResult } from '../editor/block-save.ts';

const page = {
	getCurrentPostType: () => 'page',
	getCurrentPostId: () => 5,
};
const current = { kind: 'postType', name: 'page', key: '5' };
const part = { kind: 'postType', name: 'wp_template_part', key: 'theme//shore' };
const variable = { kind: 'root', name: 'site' };

test('A manual save rejection overrides a previous successful entity request', () => {
	const editor = { didPostSaveRequestSucceed: () => true, isEditedPostDirty: () => false };
	for (const id of ['editor-save', 'SAVE_POST_NOTICE_ID']) {
		const notices = [{ id, status: 'error' }];
		assert.equal(postSaveResult(editor, notices), 'failed');
		assert.equal(
			postSaveResult({ ...editor, isEditedPostDirty: () => true }, notices),
			'failed',
		);
		notices[0].status = 'success';
		assert.equal(postSaveResult(editor, notices), 'saved');
		assert.equal(
			postSaveResult({ ...editor, didPostSaveRequestSucceed: () => false }, notices),
			'failed',
		);
	}
	assert.equal(
		postSaveResult(editor, [
			{ id: 'editor-autosave', status: 'error' },
			{ id: 'extension', status: 'error' },
		]),
		'saved',
	);
});

test('Only a complete request with no outstanding post edits confirms a save', () => {
	const success = [{ id: 'editor-save', status: 'success' }];
	const clean = { isEditedPostDirty: () => false };
	assert.equal(postSaveResult(clean, success), 'saved');
	assert.equal(postSaveResult(clean), 'pending');
	assert.equal(postSaveResult({}, success), 'pending');
	assert.equal(postSaveResult({ ...clean, isSavingPost: () => true }, success), 'pending');
	assert.equal(
		postSaveResult(
			{ isEditedPostDirty: () => true, didPostSaveRequestSucceed: () => true },
			success,
		),
		'pending',
	);
});

test('Inline Save leaves pending and in-flight document choices to the WordPress review', () => {
	for (const [flag, list] of [
		['hasNonPostEntityChanges', '__experimentalGetDirtyEntityRecords'],
		['isSavingNonPostEntityChanges', '__experimentalGetEntitiesBeingSaved'],
	]) {
		const editor = { ...page, [flag]: () => true };
		const review = (...other) =>
			needsSaveReview(editor, { [list]: () => [current, ...other] }, {});
		assert.equal(review(), false);
		assert.equal(review(variable, { kind: 'root', name: 'user' }), false);
		assert.equal(review(variable, part), true);
		assert.equal(review({ kind: 'root', name: 'globalStyles' }), true);
		assert.equal(review({ ...current, name: 'wp_block' }), true);
		assert.equal(needsSaveReview(editor, {}, {}), true, 'Older stores return only a flag');
	}
});

test('Ignore a cached auto-draft without fetching other documents', () => {
	const live = { ...page, hasNonPostEntityChanges: () => true };
	const core = {
		__experimentalGetDirtyEntityRecords: () => [current, { ...current, key: 72 }],
		hasFinishedResolution: (name, args) => {
			assert.equal(name, 'getEntityRecord');
			assert.deepEqual(args, ['postType', 'page', 72]);
			return true;
		},
		getEntityRecord: () => ({ status: 'auto-draft' }),
	};
	assert.equal(needsSaveReview(live, core, {}), false);
	core.getEntityRecord = () => ({ status: 'draft' });
	assert.equal(needsSaveReview(live, core, {}), true);
	core.hasFinishedResolution = () => false;
	core.getEntityRecord = () => assert.fail('Do not fetch another document');
	assert.equal(needsSaveReview(live, core, {}), true);
});

test('Inline Save includes pending referenced patterns before their edit response arrives', () => {
	const core = {
		hasEditsForEntityRecord: (kind, name, key) => {
			assert.deepEqual([kind, name], ['postType', 'wp_block']);
			return key === 72;
		},
	};
	const blocks = {
		getClientIdsWithDescendants: () => ['photo', 'pattern'],
		getBlockName: (id) => (id === 'pattern' ? 'core/block' : 'core/image'),
		getBlockAttributes: () => ({ ref: 72 }),
	};
	assert.equal(needsSaveReview(page, core, blocks), true);
	blocks.getBlocksByName = () => [];
	assert.equal(needsSaveReview(page, core, blocks), false);
	blocks.getBlocksByName = () => ['pattern'];
	assert.equal(needsSaveReview(page, core, blocks), true);
	blocks.getBlockAttributes = () => ({ ref: 85 });
	assert.equal(needsSaveReview(page, core, blocks), false);
	assert.equal(needsSaveReview(page, {}, {}), false);
});
