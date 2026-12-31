import assert from 'node:assert/strict';
import { createHash, randomUUID } from 'node:crypto';
import { test } from 'node:test';
import {
	guardPostVersion,
	hasVersionConflict,
	needsPublicationReview,
	needsSaveReview,
	postSaveResult,
} from '../editor/block-save.ts';

const page = {
	getCurrentPostType: () => 'page',
	getCurrentPostId: () => 5,
};
const current = { kind: 'postType', name: 'page', key: '5' };
const part = { kind: 'postType', name: 'wp_template_part', key: 'theme//shore' };
const variable = { kind: 'root', name: 'site' };

test('Inline save keeps the current schedule but leaves publication and date changes to WordPress', () => {
	function editor(status, changed = {}, scheduled = status === 'future') {
		const post = { status, date: '2027-02-01T12:00:00', date_gmt: '2027-02-01T10:00:00' };
		return {
			getCurrentPost: () => post,
			getEditedPostAttribute: (key) => ({ ...post, ...changed })[key],
			isEditedPostBeingScheduled: () => scheduled,
		};
	}
	for (const status of ['draft', 'pending', 'private', 'future', 'publish'])
		assert.equal(needsPublicationReview(editor(status)), false);
	for (const status of ['publish', 'future', 'private'])
		assert.equal(needsPublicationReview(editor('draft', { status })), true);
	assert.equal(needsPublicationReview(editor('pending', { status: 'future' })), true);
	assert.equal(needsPublicationReview(editor('future', { status: 'draft' })), true);
	assert.equal(needsPublicationReview(editor('future', { date: '2027-02-05T12:00:00' })), true);
	assert.equal(
		needsPublicationReview(editor('future', { date_gmt: '2027-02-05T10:00:00' })),
		true,
	);
	assert.equal(needsPublicationReview(editor('future', { date: null }, false)), true);
	assert.equal(needsPublicationReview(editor('future', {}, false)), true);
	assert.equal(needsPublicationReview(editor('publish', {}, true)), true);
});

test('A post version is scoped to this editor, content, route, account and save attempt', async () => {
	const path = '/wp/v2/day-trips/5';
	let active = true;
	const guard = guardPostVersion(5, path, 3, '1'.repeat(64), () => active);
	const request = { path, method: 'PUT', data: { content: 'A revised route.' } };
	const pass = async (options) => {
		await guard(options, async (next) => {
			assert.equal(next, options);
			return {};
		});
	};
	for (const changes of [
		{ url: 'https://example.com/wp-json' + path },
		{ path: path + '0' },
		{ path: '/wp/v2/block-renderer' },
		{ path: '/siteorigin-panels/v3/preview' },
		{ path: path + '/revisions' },
		{ method: 'GET' },
		{ data: { title: 'New title' } },
		{ data: { id: 6, content: 'Other page' } },
	])
		await pass({ ...request, ...changes });
	active = false;
	await pass(request);
	active = true;
	const expected = { 'X-SiteOrigin-Layout-Base': '5:3:' + '1'.repeat(64) };
	const headers = { 'X-Request': 'current' };
	await guard({ ...request, headers }, async (next) => {
		assert.deepEqual(next.headers, { ...expected, ...headers });
		return { id: 5 };
	});
	assert.deepEqual(headers, { 'X-Request': 'current' });
	await guard({ ...request, method: 'POST', path: path + '/autosaves' }, async (next) => {
		assert.deepEqual(next.headers, expected);
		return { id: 8, siteoriginDocumentVersion: '2'.repeat(64) };
	});
	await assert.rejects(
		guard(request, async (next) => {
			assert.deepEqual(next.headers, expected);
			throw new Error('Save conflict');
		}),
		/Save conflict/,
	);
	await guard(request, async (next) => {
		assert.deepEqual(next.headers, expected);
		return { id: 5, siteoriginDocumentVersion: 'missing' };
	});
});

test('An editor entity save advances only the active post and exact content under review', async () => {
	const path = '/wp/v2/pages/5';
	const body = '<!-- wp:siteorigin-panels/layout-block {"panelsData":{}} /-->';
	const record = { content: body };
	const current = (field, pending) => field === 'content' && pending === record.content;
	const guard = guardPostVersion(5, path, 7, '1'.repeat(64), current);
	const request = { path, method: 'PUT', data: { id: 5, content: body } };
	for (const input of [
		{ ...request, path: path + '/autosaves' },
		{ ...request, path: path + '0' },
		{ ...request, data: { content: body } },
		{ ...request, data: { id: 4, content: body } },
		{ ...request, data: { id: 5, content: 'An independent change' } },
		{ ...request, data: { id: 5, content: { raw: body } } },
	]) {
		await guard(input, async (actual) => {
			assert.equal(actual, input);
			return { id: 5 };
		});
	}
	const field = 'X-SiteOrigin-Layout-Base';
	await guard(request, async (actual) => {
		assert.equal(actual.data, request.data);
		assert.equal(actual.headers[field], '5:7:' + '1'.repeat(64));
		return { id: 5, siteoriginDocumentVersion: '2'.repeat(64) };
	});
	record.content = '';
	await guard({ ...request, data: { id: 5, content: '' } }, async (actual) => {
		assert.equal(actual.headers[field], '5:7:' + '2'.repeat(64));
		return { id: 5 };
	});
});

test('Only an active Layout entity save can advance the version from visibility metadata', async () => {
	const path = '/wp/v2/pages/5';
	const meta = {
		toggle_visibility: { target: 'content', action: 'disable_logged_out' },
		custom_body_class: { body_classes: 'estuary' },
	};
	const request = { path, method: 'PUT', data: { id: 5, siteorigin_premium_meta: meta } };
	let saving = false;
	const editing = (field, record) =>
		saving && field === 'siteorigin_premium_meta' && record === meta;
	const guard = guardPostVersion(5, path, 7, '1'.repeat(64), editing);
	const native = guardPostVersion(5, path, 7, '1'.repeat(64), editing, undefined, true);
	const unchanged = async (check, input) => {
		await check(input, async (actual) => {
			assert.equal(actual, input);
			return { id: 5 };
		});
	};
	await unchanged(guard, request);
	saving = true;
	await unchanged(native, request);
	for (const edit of [
		{ path: path + '/autosaves' },
		{ path: path + '0' },
		{ data: { siteorigin_premium_meta: meta } },
		{ data: { ...request.data, id: 9 } },
		{ data: { ...request.data, content: { raw: 'Unsupported' } } },
		{ data: { ...request.data, siteorigin_premium_meta: { ...meta } } },
	])
		await unchanged(guard, { ...request, ...edit });
	const any = guardPostVersion(5, path, 7, '1'.repeat(64), () => true);
	for (const entry of [{}, { custom_body_class: meta.custom_body_class }, Object.create(meta)])
		await unchanged(any, { ...request, data: { id: 5, siteorigin_premium_meta: entry } });

	const field = 'X-SiteOrigin-Layout-Base';
	for (const [i, data] of [request.data, { ...request.data, content: 'Same post' }].entries()) {
		const reply = await guard({ ...request, data }, async (actual) => {
			assert.equal(actual.data, data);
			assert.equal(actual.headers[field], '5:7:' + String(i + 1).repeat(64));
			return { id: 5, siteoriginDocumentVersion: String(i + 2).repeat(64), ...data };
		});
		assert.deepEqual(reply, data);
	}
});

test('A direct password edit advances only the Layout tab that submitted it', async () => {
	const path = '/wp/v2/pages/5';
	const field = 'X-SiteOrigin-Layout-Base';
	let pending = randomUUID();
	const editing = (name, value) => name === 'password' && value === pending;
	const guard = guardPostVersion(5, path, 7, '1'.repeat(64), editing);
	const native = guardPostVersion(5, path, 7, '1'.repeat(64), editing, undefined, true);
	const request = { path, method: 'PUT', data: { id: 5, password: pending } };
	for (const [check, input] of [
		[native, request],
		[guard, { ...request, path: path + '/autosaves' }],
		[guard, { ...request, data: { id: 5, password: randomUUID() } }],
		[guard, { ...request, data: { id: 5, content: pending } }],
		[guard, { ...request, data: Object.create(request.data) }],
		[guard, { ...request, data: { password: pending } }],
	]) {
		await check(input, async (actual) => {
			assert.ok(actual === input);
			return { id: 5 };
		});
	}
	for (const [i, password] of [pending, randomUUID(), ''].entries()) {
		pending = password;
		const data = { id: 5, password, excerpt: 'Harbour guide' };
		const result = await guard({ ...request, data }, async (actual) => {
			assert.ok(actual.data === data);
			assert.ok(actual.headers[field] === '5:7:' + String(i + 1).repeat(64));
			return { id: 5, siteoriginDocumentVersion: String(i + 2).repeat(64) };
		});
		assert.deepEqual(result, { id: 5 });
	}
});

test('An owner autosave advances the page base, an older response cannot rewind it', async () => {
	const path = '/wp/v2/pages/5';
	const guard = guardPostVersion(5, path, 3, '1'.repeat(64), () => true);
	const request = { path, method: 'PUT', data: { id: 5, content: 'One' } };
	let complete;
	const earlier = guard(request, () => new Promise((done) => (complete = done)));
	const current = await guard(
		{ ...request, method: 'POST', path: path + '/autosaves' },
		async () => ({ id: 5, title: 'Two', siteoriginDocumentVersion: '2'.repeat(64) }),
	);
	assert.deepEqual(current, { id: 5, title: 'Two' });
	complete({ id: 5, siteoriginDocumentVersion: '3'.repeat(64) });
	await earlier;
	await guard({ ...request, data: { content: '' } }, async (next) => {
		assert.deepEqual(next.headers, { 'X-SiteOrigin-Layout-Base': '5:3:' + '2'.repeat(64) });
		return { id: 5 };
	});
});

test('A native page waits for an actual Layout before marking writes and remains guarded after removal', async () => {
	const path = '/wp/v2/pages/5';
	let saving = true;
	const guard = guardPostVersion(5, path, 7, '1'.repeat(64), () => saving, undefined, true);
	const request = { path, method: 'PUT', data: { content: '<p>North</p>' } };
	const body =
		'<!-- wp:group -->\n<!--\nwp:siteorigin-panels/layout-block /-->\n<!-- /wp:group -->';
	const withLayout = { ...request, data: { content: body } };
	for (const content of [
		'',
		'<!-- wp:paragraph --><p>wp:siteorigin-panels/layout-block</p><!-- /wp:paragraph -->',
		'<!-- wp:siteorigin-panels/layout-block-new /-->',
		'<!-- wp:block {"ref":34} /-->',
	]) {
		const plain = { ...request, data: { content } };
		await guard(plain, async (sent) => {
			assert.equal(sent, plain);
			return { id: 87, content: { raw: content } };
		});
	}
	saving = false;
	await guard(withLayout, async (sent) => {
		assert.equal(sent, withLayout);
		return { id: 5, content: { raw: body } };
	});
	saving = true;
	const key = 'X-SiteOrigin-Layout-Base';
	for (const answer of [
		{ id: 5 },
		{ id: 42, siteoriginDocumentVersion: '3'.repeat(64) },
		{ id: 5, siteoriginDocumentVersion: 'invalid' },
		{ id: 5, siteoriginDocumentVersion: '2'.repeat(64) },
	])
		await guard(withLayout, async (sent) => {
			assert.equal(sent.headers[key], '5:7:' + '1'.repeat(64));
			return answer;
		});
	await guard(request, async (sent) => {
		assert.equal(sent.headers[key], '5:7:' + '2'.repeat(64));
		return { id: 5 };
	});
});

test('First insertion compares the server-confirmed native body and ignores a failed or late native edit', async () => {
	const path = '/wp/v2/pages/5';
	const guard = guardPostVersion(5, path, 7, '1'.repeat(64), () => true, undefined, true);
	const plain = { path, method: 'PUT', data: { content: '<p>Before normalisation</p>' } };
	const submitted = '<!-- wp:siteorigin-panels/layout-block /-->';
	const withLayout = { ...plain, data: { content: submitted } };
	let finish;
	const late = guard(plain, () => new Promise((done) => (finish = done)));
	const raw = '<p>Décembre ☃</p>\r\n<p>Après-midi</p>';
	const saved = { id: 5, content: { raw } };
	const response = await guard(
		{ ...plain, path: path + '/autosaves', method: 'POST' },
		async (sent) => {
			assert.equal(sent.headers, undefined);
			return saved;
		},
	);
	assert.equal(response, saved);
	finish({ id: 5, content: { raw: 'Earlier response' } });
	await late;
	await assert.rejects(
		guard(plain, async () => {
			throw Error('No connection');
		}),
		/No connection/,
	);
	const expected = '5:7:native:' + createHash('sha256').update(raw).digest('hex');
	const result = await guard(withLayout, async (sent) => {
		assert.equal(sent.headers['X-SiteOrigin-Layout-Base'], expected);
		assert.equal(sent.data, withLayout.data);
		return { id: 5, siteoriginDocumentVersion: '2'.repeat(64) };
	});
	assert.deepEqual(result, { id: 5 });
	await guard(plain, async (sent) => {
		assert.equal(sent.headers['X-SiteOrigin-Layout-Base'], '5:7:' + '2'.repeat(64));
		return { id: 5 };
	});
});

test('Browser denial of digest access uses exact JSON only on the matching first insertion', async (t) => {
	t.mock.method(crypto.subtle, 'digest', async () => {
		throw Error('Unavailable');
	});
	const path = '/wp/v2/pages/5';
	const guard = guardPostVersion(5, path, 7, '1'.repeat(64), () => true, undefined, true);
	const raw = '<p>Earlier text</p>';
	const plain = { path, method: 'PUT', data: { content: raw } };
	await guard(plain, async (sent) => {
		assert.equal(sent, plain);
		return { id: 5, content: { raw } };
	});
	const data = { content: '<!-- wp:siteorigin-panels/layout-block /-->' };
	const withLayout = { ...plain, data };
	for (const other of [
		{ ...withLayout, path: path + '/revisions' },
		{ ...withLayout, url: 'https://example.invalid/' },
	]) {
		await guard(other, async (sent) => {
			assert.equal(sent, other);
			return { id: 5 };
		});
	}
	await guard(withLayout, async (sent) => {
		assert.equal(sent.headers['X-SiteOrigin-Layout-Base'], '5:7:native:raw');
		assert.deepEqual(sent.data, { ...data, siteoriginNativeBase: raw });
		return { id: 5, siteoriginDocumentVersion: '2'.repeat(64) };
	});
	assert.equal(data.siteoriginNativeBase, undefined);
	await guard(withLayout, async (sent) => {
		assert.equal(sent.headers['X-SiteOrigin-Layout-Base'], '5:7:' + '2'.repeat(64));
		assert.equal(sent.data, data);
		return { id: 5 };
	});
});

test('Retrying a conflict preserves the original base and only a confirmed write clears the warning', async () => {
	const path = '/wp/v2/pages/5';
	const notices = [];
	const guard = guardPostVersion(
		5,
		path,
		3,
		'1'.repeat(64),
		() => true,
		(...args) => notices.push(args),
	);
	const request = { path, method: 'PUT', data: { id: 5, content: 'Current page' } };
	const conflict = { code: 'so_layout_changed', data: { status: 409 } };
	for (let i = 0; i < 2; i++) {
		await assert.rejects(
			guard(request, async (attempt) => {
				assert.equal(attempt.headers['X-SiteOrigin-Layout-Base'], '5:3:' + '1'.repeat(64));
				throw conflict;
			}),
			(error) => error === conflict,
		);
	}
	await guard(request, async () => ({ id: 6, siteoriginDocumentVersion: '2'.repeat(64) }));
	assert.deepEqual(notices, [
		[5, true],
		[5, true],
	]);
	await guard(request, async () => ({ id: 5, siteoriginDocumentVersion: '3'.repeat(64) }));
	assert.deepEqual(notices.at(-1), [5, false]);
});

test('The recovery action belongs to the conflicted post, even while core clears the previous error for a retry', () => {
	let code = 'so_layout_changed';
	let notice;
	const select = (name) =>
		({
			'core/editor': page,
			core: {
				getLastEntitySaveError: (...args) => {
					assert.deepEqual(args, ['postType', 'page', 5]);
					return { code };
				},
			},
			'core/notices': { getNotices: () => [{ id: notice }] },
		})[name];
	assert.equal(hasVersionConflict(select, 5), true);
	assert.equal(hasVersionConflict(select, 6), false);
	code = 'fetch_error';
	assert.equal(hasVersionConflict(select, 5), false);
	notice = 'siteorigin-layout-version-6';
	assert.equal(hasVersionConflict(select, 5), false);
	notice = 'siteorigin-layout-version-5';
	assert.equal(hasVersionConflict(select, 5), true);
});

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
