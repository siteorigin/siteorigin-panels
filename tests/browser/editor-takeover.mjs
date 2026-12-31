import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import { readFile } from 'node:fs/promises';
import { cli, localSite } from './editor-cli.mjs';
import {
	clipboardEvent,
	control,
	dialog,
	getBlocks,
	textbox,
	apply,
	post,
	gutenberg,
	menu,
	classic,
	focused,
	layout,
	open,
	saveBlock,
	saveClassic,
} from './editor-page.mjs';
import { seedGuide, walkingGuide } from './editor-pace.mjs';
import { session, url } from './session.mjs';

/** Use real user IDs and take over the disposable draft through core's
 * own lock API. A single-user Classic install decides at page load
 * whether to include the Heartbeat lock controls. */
function competingEditor(t) {
	localSite('');
	const login = 'second-' + randomUUID();
	const user = Number(
		cli(
			'eval',
			`
		$uid = wp_insert_user( [
			'user_login' => '${login}',
			'user_email' => '${login}@example.invalid',
			'user_pass' => wp_generate_password( 36 ),
			'role' => 'editor',
		] );
		if ( is_wp_error( $uid ) ) throw new Exception( 'Editor fixture could not be created' );
		if ( function_exists( 'wp_update_user_counts' ) ) wp_update_user_counts();
		echo $uid;`,
		),
	);
	assert.ok(Number.isSafeInteger(user) && user > 0);
	let pageId;
	t.after(() =>
		cli(
			'eval',
			`
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$user = get_userdata( ${user} );
		if ( $user && $user->user_login === '${login}' ) {
			$id = ${pageId || 0};
			if ( $id && (int) wp_check_post_lock( $id ) === (int) $user->ID ) delete_post_meta( $id, '_edit_lock' );
			wp_delete_user( $user->ID, get_current_user_id() );
			if ( function_exists( 'wp_update_user_counts' ) ) wp_update_user_counts();
		}`,
		),
	);
	return {
		holds(id) {
			assert.equal(pageId, id);
			return cli('eval', `echo (int) wp_check_post_lock( ${id} );`) === String(user);
		},
		// In older core an author's autosave always updates their own draft
		// in place. The author taking back a shared draft tests actual
		// revision creation across all supported WordPress versions.
		assign(id) {
			assert.ok(Number.isSafeInteger(id) && id > 0);
			assert.equal(
				cli('eval', `echo wp_update_post( [ 'ID' => ${id}, 'post_author' => ${user} ] );`),
				String(id),
			);
		},
		take(id) {
			assert.ok(Number.isSafeInteger(id) && id > 0);
			pageId = id;
			assert.equal(
				cli(
					'eval',
					`
			require_once ABSPATH . 'wp-admin/includes/post.php';
			wp_set_current_user( ${user} );
			echo wp_set_post_lock( ${id} )[1];`,
				),
				String(user),
			);
		},
	};
}

const late = 'After the editor took over';
const saveNow = (page) => dialog(page).getByRole('checkbox', { name: 'Save all changes now' });

async function delayValidation(page, board, lock) {
	await board.locator('.sop-add-widget').first().click();
	await dialog(page).locator('[data-so-widget="WP_Widget_Categories"]').click();
	await textbox(page, 'Title:').fill(late);
	await saveNow(page).check();
	const path = /siteorigin-panels(?:%2f|\/)v3(?:%2f|\/)widget\b/i;
	let release;
	const held = new Promise((resolve) => (release = resolve));
	await page.route(
		path,
		async (route) => {
			const response = await route.fetch();
			await held;
			await route.fulfill({ response });
		},
		{ times: 1 },
	);
	try {
		await Promise.all([page.waitForRequest(path), apply(page)]);
		await control(dialog(page), 'Stop waiting').waitFor();
		await lock();
	} finally {
		release();
	}
}

async function backup(page, modal, count, expected = late) {
	const button = control(modal, 'Download edited layout');
	await button.waitFor();
	await page.evaluate(() =>
		wp.hooks.addFilter(
			'siteorigin.panels.documentVisibilityRules',
			'siteorigin-panels/test-locked',
			() => [{ disable_logged_out: true }],
		),
	);
	let downloaded = false;
	const track = () => {
		downloaded = true;
	};
	page.on('download', track);
	async function confirm(accept) {
		const answer = page.waitForEvent('dialog').then(async (question) => {
			assert.match(question.message(), /visibility rules/);
			if (accept) await question.accept();
			else await question.dismiss();
		});
		await Promise.all([button.press('Enter'), answer]);
	}
	await confirm(false);
	assert.equal(downloaded, false);
	page.off('download', track);
	const [file] = await Promise.all([page.waitForEvent('download'), confirm(true)]);
	const buffer = await readFile(await file.path());
	const source = JSON.parse(buffer.toString('utf8'));
	assert.equal(source.widgets.length, count);
	assert.ok(source.widgets.some((widget) => widget.title === expected));
	assert.deepEqual(source.widgets[0].languages, { fr: {}, en: { 0: 'Trail 1' }, ar: [] });
	return buffer;
}

async function restoreFile(page, board, buffer, appended) {
	await menu(board, 'More layout actions', 'Layouts and import');
	const modal = dialog(page);
	await control(modal, 'Import file').click();
	await modal
		.locator('input[type="file"]')
		.setInputFiles({ name: 'recovered.json', mimeType: 'application/json', buffer });
	if (appended) {
		await control(modal, 'Insert after').click();
		await control(modal, 'Insert').click();
	} else {
		await control(modal, 'Replace').click();
		await modal.getByRole('checkbox', { name: /Replace the current layout/ }).check();
		await control(modal, 'Replace layout').click();
	}
	await board
		.locator('.sop-card-main')
		.filter({ hasText: appended || late })
		.waitFor();
}

async function boardMode(board) {
	await board.waitFor();
	if (await board.locator('.sop-preview-edit').count())
		await board.locator('.sop-preview-edit').press('Enter');
}

function publicationState(id, status) {
	assert.ok(['future', 'pending'].includes(status));
	const actual = cli(
		'eval',
		`
		add_filter( 'wp_insert_post_data', static function( $fields ) {
			if ( $fields['post_status'] === 'publish' ) $fields['post_status'] = 'draft';
			return $fields;
		}, PHP_INT_MAX );
		$state = [ 'ID' => ${id}, 'post_status' => '${status}' ];
		if ( $state['post_status'] === 'future' ) {
			// Core ignores a date set on an undated draft without edit_date.
			$state['edit_date'] = true;
			$state['post_date_gmt'] = gmdate( 'Y-m-d H:i:s', time() + 35 * DAY_IN_SECONDS );
			$state['post_date'] = get_date_from_gmt( $state['post_date_gmt'] );
		}
		$id = wp_update_post( $state, true );
		if ( is_wp_error( $id ) ) throw new Exception( $id->get_error_message() );
		echo get_post_status( $id );`,
	);
	assert.equal(actual, status);
}

export async function checkScheduledSave(t, status) {
	localSite('');
	const page = await session(t);
	const id = await seedGuide(page, true, walkingGuide(4));
	assert.ok(Number.isSafeInteger(id) && id > 0);
	t.after(() => cli('post', 'delete', String(id), '--force'));
	publicationState(id, status);
	const board = await gutenberg(page, id);
	await boardMode(board);
	const before = await post(page, id);
	assert.equal(before.status, status);
	const path = '/wp/v2/pages/' + id;
	const matches = (request) => {
		const url = new URL(request.url());
		const route = url.searchParams.get('rest_route') || url.pathname;
		return ['PUT', 'POST', 'PATCH'].includes(request.method()) && route.endsWith(path);
	};
	const edit = async (index, title, commit) => {
		const card = board.locator('.sop-card-main').nth(index);
		await card.click();
		await textbox(page, 'Title').fill(title);
		await saveNow(page).setChecked(commit);
		await apply(page);
		await card.filter({ hasText: title }).waitFor();
	};
	await edit(1, 'North gate', false);
	const [response] = await Promise.all([
		page.waitForResponse(
			(result) =>
				decodeURIComponent(result.url()).includes(path + '/autosaves') &&
				result.request().method() === 'POST',
		),
		page.evaluate(() => wp.data.dispatch('core/editor').autosave()),
	]);
	const revision = await response.json();
	assert.ok(response.ok() && revision.id && revision.id !== id);
	assert.equal(revision.siteoriginDocumentVersion, undefined);
	assert.match(revision.content.raw, /North gate/);
	assert.match(revision.content.raw, /Also nearby/);
	assert.match(revision.content.raw, /"fr":\{\}/);
	assert.equal((await post(page, id)).content.raw, before.content.raw);

	await edit(2, 'South gate', true);
	await board.getByText('Changes saved.', { exact: true }).waitFor();
	const saved = await post(page, id);
	assert.equal(saved.status, status);
	if (status === 'future') assert.equal(saved.date_gmt, before.date_gmt);
	assert.match(saved.content.raw, /North gate/);
	assert.match(saved.content.raw, /South gate/);

	// Changing only the date can make WordPress publish a scheduled
	// page. Catch a regression before any such request hits the site.
	const writes = [];
	await page.route('**/*', async (route) => {
		if (!matches(route.request())) return route.fallback();
		writes.push(route.request().method());
		return route.fulfill({
			status: 422,
			json: { code: 'review_publication', message: 'Review the date.' },
		});
	});
	const days = status === 'future' ? -7 : 42;
	const date = new Date(Date.now() + days * 86400000).toISOString().slice(0, 19);
	await page.evaluate(
		(fields) => wp.data.dispatch('core/editor').editPost(fields),
		status === 'future' ? { date } : { date, status: 'future' },
	);
	await edit(3, 'West gate', true);
	const alert = board.getByRole('alert');
	await alert.waitFor();
	assert.deepEqual(writes, []);
	assert.match(await alert.innerText(), /Review the publication date or status in WordPress/);
	assert.equal(await board.getByText('Changes saved.', { exact: true }).count(), 0);
	assert.equal(
		await page.evaluate(() => wp.data.select('core/editor').isEditedPostDirty()),
		true,
	);
	assert.equal(
		await page.evaluate(() => wp.data.select('core/editor').getEditedPostAttribute('date')),
		date,
	);
	const intact = await post(page, id);
	assert.equal(intact.status, status);
	assert.equal(intact.date_gmt, saved.date_gmt);
	assert.equal(intact.content.raw, saved.content.raw);
}

// Keyboard recovery starts in WordPress's own conflict notice. The first
// Layout on the page is untouched. Keep focus and the file with the second.
export async function checkConflictKeys(t) {
	localSite('');
	const page = await session(t, {
		viewport: { width: 1400, height: 800 },
		reducedMotion: 'reduce',
	});
	const source = walkingGuide(3);
	source.grids[0].label = 'Foreland';
	const id = await seedGuide(page, true, source);
	assert.ok(Number.isSafeInteger(id) && id > 0);
	t.after(() => cli('post', 'delete', String(id), '--force'));
	await gutenberg(page, id);
	const canvas = (await page.locator('iframe[name="editor-canvas"]').count())
		? page.frameLocator('iframe[name="editor-canvas"]').first()
		: page;
	const current = canvas.locator('[data-so-layout-owner]').last();
	const board = current.locator('[data-so-editor="block"]').first();
	await boardMode(board);

	// A separate API write is independent of the editor, even at the same URL.
	const raw = (await post(page, id)).content.raw.replace('An introduction.', 'New directions.');
	await page.evaluate(
		({ id, content }) =>
			wp.apiFetch({ path: '/wp/v2/pages/' + id, method: 'PUT', data: { id, content } }),
		{ id, content: raw },
	);
	const saved = (await post(page, id)).content.raw;
	assert.match(saved, /New directions/);
	const card = board.locator('.sop-card-main').first();
	await card.press('Enter');
	const local = 'Last departure';
	await textbox(page, 'Title').fill(local);
	await saveNow(page).check();
	await apply(page);
	await card.filter({ hasText: local }).waitFor();

	const action = control(page, 'Go to layout download');
	await action.waitFor();
	await action.press('Enter');
	const download = control(board, 'Download edited layout');
	await focused(download);
	const view = await download.evaluate((element) => {
		const label = element.ownerDocument.getElementById(
			element.getAttribute('aria-describedby'),
		);
		const rect = element.getBoundingClientRect();
		return {
			description: label?.textContent,
			visible: rect.top >= 0 && rect.bottom <= element.ownerDocument.defaultView.innerHeight,
		};
	});
	assert.ok(view.visible);
	assert.ok(view.description);
	assert.doesNotMatch(view.description, /Foreland/);
	const before = await getBlocks(page);
	for (const type of ['copy', 'cut', 'paste']) {
		const slot = await clipboardEvent(download, type, { 'text/plain': 'Local note' });
		assert.equal(slot.plain, 'Local note');
		assert.equal(slot.html, '');
	}
	for (const key of ['Backspace', 'Delete', 'ControlOrMeta+Shift+d']) {
		await page.keyboard.press(key);
		await focused(download);
	}
	assert.deepEqual(await getBlocks(page), before);

	// Live Editor traps keyboard focus. Its collapsed and expanded panes
	// must each offer the local download without leaving the dialog.
	await control(board, 'Live editor').press('Enter');
	const live = dialog(page);
	await control(live, 'Download edited layout').waitFor();
	await control(live, 'Toggle editing panel').press('Enter');
	const json = await backup(page, live, walkingGuide(2).widgets.length, local);
	assert.equal(JSON.parse(json.toString('utf8')).widgets[0].title, local);
	await control(live, 'Close').last().press('Enter');
	await download.waitFor();
	assert.deepEqual(await getBlocks(page), before);
	assert.equal((await post(page, id)).content.raw, saved);
}

export async function checkTwoTabs(t) {
	localSite('');
	const first = await session(t);
	const source = walkingGuide(18);
	const id = await seedGuide(first, true, source);
	assert.ok(Number.isSafeInteger(id) && id > 0);
	t.after(() => cli('post', 'delete', String(id), '--force'));
	const second = await first.context().newPage();
	const problems = [];
	second.on('pageerror', (error) => problems.push(error.message));
	await second.setViewportSize({ width: 390, height: 844 });
	const a = await gutenberg(first, id);
	await boardMode(a);
	const b = await gutenberg(second, id);
	await boardMode(b);
	const write = async (page, autosave, run) => {
		const path = '/wp/v2/pages/' + id + (autosave ? '/autosaves' : '');
		const [response] = await Promise.all([
			page.waitForResponse((result) => {
				const route = new URL(result.url());
				return (
					['PUT', 'POST', 'PATCH'].includes(result.request().method()) &&
					(route.searchParams.get('rest_route') || route.pathname).endsWith(path)
				);
			}),
			run(),
		]);
		const data = await response.json();
		if (page === first) {
			assert.equal(response.ok(), true);
			assert.equal(data.id, id);
			assert.match(data.siteoriginDocumentVersion, /^[a-f0-9]{64}$/);
		} else {
			assert.equal(response.status(), 409);
			assert.equal(data.code, 'so_layout_changed');
			assert.equal(data.siteoriginDocumentVersion, undefined);
		}
	};
	const edit = async (page, board, index, title, commit) => {
		await page.bringToFront();
		const widget = board.locator('.sop-card-main').nth(index);
		await widget.click();
		await textbox(page, 'Title').fill(title);
		await saveNow(page).setChecked(commit);
		if (commit) await write(page, false, () => apply(page));
		else await apply(page);
		await widget.filter({ hasText: title }).waitFor();
	};
	const autosave = (page) =>
		write(page, true, () => page.evaluate(() => wp.data.dispatch('core/editor').autosave()));

	// The author's autosave updates the draft itself. A legitimate
	// follow-up write in that tab must use the new version.
	await edit(first, a, 0, 'Old lighthouse', false);
	await autosave(first);
	await edit(first, a, 2, 'Survey station', true);
	await a.getByText('Changes saved.', { exact: true }).waitFor();
	const original = (await post(first, id)).content.raw;
	assert.match(original, /Old lighthouse/);
	assert.match(original, /Survey station/);

	// The second tab has no competing user lock. Its next edit is to a
	// different widget, but a full post save would discard both changes.
	const local = 'Island shelter';
	await edit(second, b, 1, local, true);
	const conflict = /Download your edited layouts/;
	await b.getByRole('alert').filter({ hasText: conflict }).waitFor();
	assert.equal(await b.getByText('Changes saved.', { exact: true }).count(), 0);
	await autosave(second);
	await write(second, false, () =>
		second.evaluate(() => wp.data.dispatch('core/editor').savePost()),
	);
	await second.waitForFunction(() => {
		const editor = wp.data.select('core/editor');
		return (
			!editor.isSavingPost() &&
			editor.isEditedPostDirty() &&
			!editor.didPostSaveRequestSucceed() &&
			!editor.isPostLocked?.()
		);
	});
	assert.ok(
		await second.evaluate(() =>
			wp.data
				.select('core/notices')
				.getNotices()
				.some(({ id }) => String(id).startsWith('siteorigin-layout-version-')),
		),
	);
	assert.equal((await post(first, id)).content.raw, original);
	const wrapper = b.locator('xpath=ancestor::*[@data-block][1]');
	const file = await backup(second, wrapper, source.widgets.length, local);
	const recovered = JSON.parse(file.toString('utf8'));
	assert.equal(recovered.widgets[0].title, 'Walk 1');
	assert.equal(recovered.widgets[1].title, local);
	assert.equal((await post(first, id)).content.raw, original);

	// Append to the current copy only after an explicit file selection.
	await first.bringToFront();
	await restoreFile(first, a, file, local);
	await write(first, false, () => saveBlock(first));
	await gutenberg(first, id);
	await boardMode(a);
	const titles = await first.evaluate(() =>
		wp.data
			.select('core/block-editor')
			.getBlocks()[1]
			.attributes.panelsData.widgets.map((item) => item.title),
	);
	assert.equal(titles.length, source.widgets.length * 2);
	assert.equal(titles[0], 'Old lighthouse');
	assert.equal(titles[2], 'Survey station');
	assert.equal(titles[source.widgets.length + 1], local);
	assert.deepEqual(problems, []);
}

export async function checkPostLock(t, shared = false, status = 'draft') {
	const author = competingEditor(t);
	const page = await session(t, {
		viewport: shared ? { width: 680, height: 900 } : { width: 1440, height: 1000 },
	});
	const data = walkingGuide(18);
	const id = await seedGuide(page, true, data);
	assert.ok(Number.isSafeInteger(id) && id > 0);
	t.after(() => cli('post', 'delete', String(id), '--force'));
	if (status === 'future') publicationState(id, status);
	if (shared) author.assign(id);
	const board = await gutenberg(page, id);
	await boardMode(board);
	const initial = await post(page, id);
	const before = initial.content.raw;
	// Heartbeat should capture earlier edits in the normal WordPress
	// autosave, never in the parent post or a Classic layout draft.
	await page.evaluate(() =>
		wp.data.dispatch('core/editor').editPost({ title: 'Revision before takeover' }),
	);
	const writes = [];
	page.on('request', (request) => {
		const url = decodeURIComponent(request.url());
		if (
			['POST', 'PUT', 'PATCH', 'DELETE'].includes(request.method()) &&
			(url.includes('/wp/v2/pages/' + id) || url.includes('/siteorigin-panels/v3/autosave'))
		)
			writes.push(url.includes('/autosaves') ? 'revision' : 'parent');
	});
	await delayValidation(page, board, async () => {
		author.take(id);
		await page.evaluate(() => wp.heartbeat.connectNow());
		await page.waitForFunction(() => {
			const editor = wp.data.select('core/editor');
			return editor.isPostLocked() && editor.isPostLockTakeover() && !editor.isSavingPost();
		});
	});
	const actions = page.locator('.editor-post-locked-modal__buttons');
	const modal = actions.locator('..');
	const file = await backup(page, modal, data.widgets.length + 1);
	assert.equal(
		await page.evaluate(() => wp.data.select('core/editor').isEditedPostDirty()),
		true,
	);
	assert.deepEqual(writes, ['revision']);
	assert.equal((await post(page, id)).content.raw, before);
	assert.equal((await post(page, id)).title.raw, 'Coastal guide');
	assert.equal(
		cli('eval', `echo wp_get_post_autosave( ${id}, get_current_user_id() )->post_title;`),
		'Revision before takeover',
	);

	// Reopening a locked page offers the native Take over action.
	await gutenberg(page, id);
	const take = actions.getByRole('link', { name: /take over/i });
	await take.waitFor();
	assert.equal(await page.locator('.sop-lock-recovery').count(), 0);
	assert.equal((await post(page, id)).content.raw, before);
	await Promise.all([
		page.waitForEvent('framenavigated', (frame) => frame === page.mainFrame()),
		take.click(),
	]);
	await page.waitForFunction(
		() => window.wp?.data?.select('core/editor')?.isPostLocked?.() === false,
	);
	await boardMode(board);
	assert.deepEqual(writes, ['revision']);
	await restoreFile(page, board, file);
	await board.locator('.sop-card-main').first().click();
	await textbox(page, 'Title').fill('Back in the editor');
	await saveNow(page).check();
	await control(dialog(page), 'Apply and save').click();
	await page.waitForFunction(() => {
		const editor = wp.data.select('core/editor');
		return (
			!editor.isSavingPost() &&
			editor.didPostSaveRequestSucceed() &&
			editor.getCurrentPost().content.includes('Back in the editor')
		);
	});
	const result = await post(page, id);
	assert.equal(result.status, status);
	if (status === 'future') assert.equal(result.date_gmt, initial.date_gmt);
	assert.match(result.content.raw, /After the editor took over/);
	assert.match(result.content.raw, /Also nearby/);
	assert.match(result.content.raw, /Back in the editor/);
}

export async function checkClassicLock(t) {
	const author = competingEditor(t);
	const page = await session(t, { viewport: { width: 374, height: 740 } });
	const data = walkingGuide(18);
	const id = await seedGuide(page, false, data);
	const board = classic(page);
	await board.waitFor();
	const before = (await post(page, id)).content.raw;
	const modal = page.locator('#post-lock-dialog .notification-dialog');
	const token = page.locator('[name="so_panels_autosave_token"]');
	const draft = () =>
		page.evaluate(
			async (id) =>
				(await wp.apiFetch({ path: '/siteorigin-panels/v3/autosave?postId=' + id })).draft,
			id,
		);
	await page.locator('#title').fill('Local page title');
	const posts = [];
	page.on('request', (request) => {
		if (request.method() !== 'POST') return;
		const url = decodeURIComponent(request.url());
		if (url.includes('/siteorigin-panels/v3/autosave')) posts.push('private');
		if (url.includes('/wp-admin/post.php')) posts.push('parent');
	});
	await delayValidation(page, board, async () => {
		author.take(id);
		await page.evaluate(() => wp.heartbeat.connectNow());
		await page.locator('#post-lock-dialog.saved').waitFor({ state: 'attached' });
	});
	const button = control(modal, 'Download edited layout');
	await button.waitFor();
	await modal.locator('.wp-tab-first').focus();
	await page.keyboard.press('Tab');
	await focused(button);
	assert.ok(
		await button.evaluate((node) => {
			const rect = node.getBoundingClientRect();
			return rect.left >= 0 && rect.right <= window.innerWidth;
		}),
		'The recovery action stays inside a narrow screen',
	);
	const file = await backup(page, modal, data.widgets.length + 1);
	await token.waitFor({ state: 'attached' });
	const saved = await draft();
	assert.equal(saved.token, await token.inputValue());
	assert.deepEqual(saved.panelsData, await layout(page));
	assert.deepEqual(saved.panelsData, JSON.parse(file.toString('utf8')));
	assert.deepEqual(posts, ['private']);
	assert.equal((await post(page, id)).content.raw, before);
	assert.equal((await post(page, id)).title.raw, 'Builder browser test');

	// A form already submitted by the browser can reach the server after
	// takeover. Send the actual post form with its own session and nonces.
	const form = await page
		.locator('form#post')
		.evaluate((node) =>
			Object.fromEntries(
				[...new FormData(node)].filter(([, value]) => typeof value === 'string'),
			),
		);
	assert.equal(form.action, 'editpost');
	assert.equal(form.post_ID, String(id));
	assert.equal(form.post_title, 'Local page title');
	assert.ok(form._wpnonce && form._sopanels_nonce && form.so_panels_document_version);
	assert.ok(form.panels_data.includes('After the editor took over'));
	assert.ok(author.holds(id));
	const delayed = await page.request.post(url('wp-admin/post.php'), { form, maxRedirects: 0 });
	assert.equal(delayed.status(), 409);
	assert.ok(author.holds(id));
	assert.equal((await post(page, id)).title.raw, 'Builder browser test');
	assert.equal((await post(page, id)).content.raw, before);
	assert.equal((await draft()).token, saved.token);
	// Reopening a locked draft offers WordPress's own Take over link.
	// Only after the author takes control do they restore and commit it.
	await open(page, 'post.php?post=' + id + '&action=edit&siteorigin_panels=1');
	const take = modal.getByRole('link', { name: /take over/i });
	await take.waitFor();
	assert.equal(await modal.locator('.sop-lock-recovery').count(), 0);
	await Promise.all([
		page.waitForEvent('framenavigated', (frame) => frame === page.mainFrame()),
		take.click(),
	]);
	await board.waitFor();
	await control(board, 'Restore layout').click();
	await board.locator('.sop-card-main').filter({ hasText: late }).waitFor();
	assert.deepEqual(posts, ['private']);
	assert.equal(await saveClassic(page), id);
	await board.waitFor();
	assert.equal(await draft(), null);
	assert.equal((await post(page, id)).status, 'draft');
	assert.ok((await layout(page)).widgets.some((widget) => widget.title === late));
}
