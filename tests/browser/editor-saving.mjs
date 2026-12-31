import assert from 'node:assert/strict';
import { test } from 'node:test';
import { reauthenticate, refreshEditor, session, skip } from './session.mjs';
import { composingInput, keepControl } from './editor-ime.mjs';
import { walkingGuide } from './editor-pace.mjs';
import {
	control,
	dialog,
	textbox,
	apply,
	form,
	layout,
	menu,
	open,
	draft,
	classicSaveReady,
	saveClassic,
	addText,
	gutenberg,
	post,
	insert,
	saveBlock,
	stayOnPage,
	whileValidating,
} from './editor-page.mjs';

const saveMode = (page) => dialog(page).getByRole('checkbox', { name: 'Save all changes now' });
test(
	'Classic heartbeat renews the right form after a new login without changing an untouched tab',
	{ skip, timeout: 60000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await control(board, 'One column').click();
		await addText(page, board, 'Cloud bank', 'First draft');
		const id = await saveClassic(page);
		await board.waitFor();
		await page.evaluate(() => wp.heartbeat.interval(120));

		const other = await page.context().newPage();
		await draft(other);
		await other.evaluate(() => wp.heartbeat.interval(120));
		const secondId = Number(await other.locator('#post_ID').inputValue());
		assert.notEqual(id, secondId);
		await page.bringToFront();
		await addText(page, board, 'Tide', 'Last change');
		await classicSaveReady(page);
		const changed = await form(page).inputValue();
		const original = await form(other).inputValue();
		await reauthenticate(page);

		for (const [tab, postId] of [
			[page, id],
			[other, secondId],
		]) {
			await tab.bringToFront();
			const result = await refreshEditor(tab, { postId });
			assert.deepEqual(result, {
				expired: true,
				core: true,
				builder: true,
				sameVersion: true,
			});
		}
		assert.equal(await form(other).isDisabled(), true);
		assert.equal(await form(other).inputValue(), original);
		await page.bringToFront();
		assert.equal(await form(page).inputValue(), changed);
		assert.equal(await saveClassic(page), id);
		await board.waitFor();
		assert.deepEqual(
			(await layout(page)).widgets.map((widget) => widget.text),
			['First draft', 'Last change'],
		);
		assert.equal((await post(page, id)).status, 'draft');
	},
);

test(
	'Classic keeps pending layout edits after an account change until the original session returns',
	{ skip, timeout: 60000 },
	async (t) => {
		const page = await session(t);
		await page.clock.install();
		const board = await draft(page);
		await control(board, 'One column').click();
		await addText(page, board, 'Cloud bank', 'First draft');
		const postId = await saveClassic(page);
		await board.waitFor();
		await page.evaluate(() => {
			wp.heartbeat.interval(120);
			// Exercise the different-account response on installations where
			// the browser suite cannot create a second WordPress user.
			wp.hooks.addAction(
				'heartbeat.send',
				'siteorigin-panels/test-switch',
				(packet) => {
					const refresh = packet['wp-refresh-post-nonces'];
					if (refresh?.so_panels_user)
						refresh.so_panels_user = Number(refresh.so_panels_user) + 1;
				},
				100,
			);
		});
		await reauthenticate(page);
		assert.deepEqual(await refreshEditor(page, { postId, automatic: true }), {
			expired: true,
			core: true,
			builder: false,
			sameVersion: true,
		});
		const warning = page
			.getByRole('alert')
			.filter({ hasText: /account that opened this page/ });
		assert.ok(await form(page).isDisabled());
		assert.equal(await warning.count(), 0);
		const canSubmit = () =>
			page.evaluate(() => {
				const form = document.querySelector('#post');
				let reached = false;
				const intercept = (event) => {
					reached = true;
					event.preventDefault();
					event.stopImmediatePropagation();
				};
				form.addEventListener('submit', intercept, true);
				try {
					form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
				} finally {
					form.removeEventListener('submit', intercept, true);
				}
				return reached;
			});
		assert.equal(
			await canSubmit(),
			true,
			'An unchanged builder field leaves the WordPress form alone',
		);
		const writes = [];
		page.on('request', (request) => {
			if (
				request.method() === 'POST' &&
				(request.url().includes('/post.php') ||
					decodeURIComponent(request.url()).includes(recoveryRoute))
			)
				writes.push(new URL(request.url()).pathname);
		});
		await addText(page, board, 'Tide', 'Last change');
		await warning.waitFor();
		await page.clock.fastForward(5500);
		assert.equal(await canSubmit(), false);
		await page.locator('#save-post').press('Enter');
		assert.ok(await warning.evaluate((node) => node.parentElement === document.activeElement));
		await control(board, 'Live editor').click();
		await control(dialog(page), 'Save changes').click();
		await dialog(page).locator(':focus > [role="alert"]').waitFor();
		await dialog(page).getByText('Close', { exact: true }).click();
		await classicSaveReady(page);
		assert.deepEqual(
			writes,
			[],
			'No page submission or recovery write while another editor is signed in',
		);
		assert.equal((await layout(page)).widgets.length, 2);
		await page.evaluate(() =>
			wp.hooks.removeAction('heartbeat.send', 'siteorigin-panels/test-switch'),
		);
		await reauthenticate(page);
		assert.deepEqual(await refreshEditor(page, { postId, automatic: true }), {
			expired: true,
			core: true,
			builder: true,
			sameVersion: true,
		});
		await warning.waitFor({ state: 'hidden' });
		await recoveryToken(page).waitFor({ state: 'attached' });
		assert.equal(await saveClassic(page), postId);
		await board.waitFor();
		assert.deepEqual(
			(await layout(page)).widgets.map((widget) => widget.text),
			['First draft', 'Last change'],
		);
	},
);

async function persisted(page, text) {
	await page.waitForFunction((text) => {
		const editor = wp.data.select('core/editor');
		return (
			!editor.isSavingPost() &&
			editor.didPostSaveRequestSucceed() &&
			editor.getCurrentPost()?.content?.includes(text)
		);
	}, text);
}

test(
	'Gutenberg inline save is opt-in, follows the current editor and includes the latest edit',
	{ skip, timeout: 80000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		await insert(page);
		await control(board, 'Add row').first().click();
		assert.equal(await saveMode(page).isChecked(), false);
		await textbox(page, 'Row label').fill('Landing page');
		await saveMode(page).press('Space');
		await control(dialog(page), 'Apply and save').click();
		await persisted(page, 'Landing page');
		const postId = await page.evaluate(() => wp.data.select('core/editor').getCurrentPostId());
		assert.equal((await post(page, postId)).status, 'draft');
		await board.locator('.sop-add-widget').first().click();
		await dialog(page).locator('[data-so-widget="WP_Widget_Text"]').click();
		assert.equal(await saveMode(page).isChecked(), true);
		await textbox(page, 'Title').fill('Morning light');
		await textbox(page, 'Text').fill('Welcome to our first page.');
		await control(dialog(page), 'Apply and save').click();
		await persisted(page, 'Morning light');
		await control(board, 'Live editor').click();
		await dialog(page).locator('.sop-card-main').first().click();
		await saveMode(page).uncheck();
		await textbox(page, 'Title').fill('Evening light');
		await apply(page);
		await control(dialog(page), 'Save changes').click();
		await persisted(page, 'Evening light');
		const saved = await post(page, postId);
		assert.equal(saved.status, 'draft');
		assert.match(saved.content.raw, /Evening light/);
		await gutenberg(page, postId);
		await board.waitFor();
		if (await board.locator('.sop-preview-edit').count())
			await board.locator('.sop-preview-edit').click();
		await board.locator('.sop-card-main').first().click();
		assert.equal(await saveMode(page).isChecked(), false);
		assert.equal(await textbox(page, 'Title').inputValue(), 'Evening light');
	},
);

test(
	'Gutenberg keeps rejected saves and edits made during a slow Live Editor save pending',
	{ skip, timeout: 90000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		await insert(page, { panelsData: walkingGuide(2) });
		await board.waitFor();
		if (await board.locator('.sop-preview-edit').count())
			await board.locator('.sop-preview-edit').press('Enter');
		const card = board.locator('.sop-card-main').first();
		const success = (root) => root.getByText('Changes saved.', { exact: true });
		const dirty = () => page.evaluate(() => wp.data.select('core/editor').isEditedPostDirty());
		const edit = async (title, save) => {
			await card.click();
			await textbox(page, 'Title').fill(title);
			await saveMode(page).setChecked(save);
			await apply(page);
			await card.filter({ hasText: title }).waitFor();
		};
		const failure = async (root) => {
			await root
				.getByRole('alert')
				.filter({ hasText: /WordPress could not save this post/ })
				.waitFor();
			assert.equal(await success(root).count(), 0);
			assert.equal(await dirty(), true);
		};
		// This hook does not exist in older versions of WordPress. Observe
		// the first real save rather than relying on a version comparison.
		await page.evaluate(() => {
			window.sopWorkflowAttempts = 0;
			wp.hooks.addFilter(
				'editor.preSavePost',
				'siteorigin-panels/test-workflow',
				async (edits, options) => {
					if (
						!options?.isAutosave &&
						!options?.isPreview &&
						++window.sopWorkflowAttempts === 2
					)
						throw new Error('Another review is required.');
					return edits;
				},
			);
		});
		await Promise.all([success(board).waitFor(), edit('First version', true)]);
		const id = await page.evaluate(() => wp.data.select('core/editor').getCurrentPostId());
		const savedWidgets = async () =>
			page.evaluate(
				(content) =>
					wp.blocks
						.parse(content)
						.find((block) => block.name === 'siteorigin-panels/layout-block').attributes
						.panelsData.widgets,
				(await post(page, id)).content.raw,
			);
		assert.equal((await savedWidgets())[0].title, 'First version');
		if (await page.evaluate(() => window.sopWorkflowAttempts === 1)) {
			// A veto leaves the entity store reporting the previous request's
			// success. This attempt still failed, and the edit must remain.
			await edit('Pending review', true);
			await failure(board);
			assert.equal(await page.evaluate(() => window.sopWorkflowAttempts), 2);
			assert.equal((await savedWidgets())[0].title, 'First version');
			assert.match(await card.innerText(), /Pending review/);
			t.diagnostic(
				'Confirmed a rejected editor.preSavePost after an earlier successful save.',
			);
		}
		await page.evaluate(() =>
			wp.hooks.removeFilter('editor.preSavePost', 'siteorigin-panels/test-workflow'),
		);

		const endpoint = (url) =>
			(url.searchParams.get('rest_route') || url.pathname)
				.replace(/\/$/, '')
				.endsWith('/wp/v2/pages/' + id);
		const received = Promise.withResolvers();
		const release = Promise.withResolvers();
		let attempts = 0;
		await page.route(endpoint, async (route) => {
			if (!['POST', 'PUT', 'PATCH'].includes(route.request().method()))
				return route.fallback();
			attempts++;
			if (attempts === 1)
				return route.fulfill({
					status: 503,
					json: { code: 'unavailable', message: 'Retry later.', data: { status: 503 } },
				});
			if (attempts === 2) {
				try {
					const response = await route.fetch();
					received.resolve(response.ok());
					await release.promise;
					return route.fulfill({ response });
				} catch (error) {
					received.reject(error);
					return route.abort();
				}
			}
			return route.fallback();
		});
		await edit('Walk before sunset', false);
		await control(board, 'Live editor').click();
		const live = dialog(page);
		const save = control(live, 'Save changes');
		await save.click();
		await failure(live);
		assert.equal(attempts, 1);
		assert.equal((await savedWidgets())[0].title, 'First version');
		const cards = live.locator('.sop-card');
		try {
			const [ok] = await Promise.all([received.promise, save.click()]);
			assert.equal(ok, true);
			assert.equal(await success(live).count(), 0);
			assert.equal(await live.getByText(/WordPress could not save this post/).count(), 0);
			await menu(cards.first(), 'Text actions', 'Duplicate');
			await cards.nth(8).waitFor();
		} finally {
			release.resolve();
		}
		await live
			.getByRole('alert')
			.filter({ hasText: /still has unsaved changes/ })
			.waitFor();
		assert.equal(await success(live).count(), 0);
		assert.equal(await dirty(), true);
		assert.equal(await cards.count(), 9);
		const earlier = await savedWidgets();
		assert.equal(earlier.length, 8);
		assert.equal(earlier[0].title, 'Walk before sunset');
		assert.equal(attempts, 2);
		await Promise.all([success(live).waitFor(), save.click()]);
		assert.equal(attempts, 3);
		assert.equal(await dirty(), false);
		assert.equal((await savedWidgets()).length, 9);
		await control(live, 'Close').last().click();
		await gutenberg(page, id);
		await board.waitFor();
		if (await board.locator('.sop-preview-edit').count())
			await board.locator('.sop-preview-edit').press('Enter');
		await board.locator('.sop-card-main').nth(8).waitFor();
		assert.equal(
			await board.locator('.sop-card-main').filter({ hasText: 'Walk before sunset' }).count(),
			2,
		);
	},
);

test(
	'Classic inline save never falls back to Publish when the draft control is disabled',
	{ skip, timeout: 70000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		const id = Number(await page.locator('#post_ID').inputValue());
		await control(board, 'One column').click();
		await board.locator('.sop-add-widget').first().click();
		await dialog(page).locator('[data-so-widget="WP_Widget_Text"]').click();
		await textbox(page, 'Title').fill('A private draft');
		await textbox(page, 'Text').fill('Still editing.');
		await saveMode(page).check();
		// Let core release its own temporary lock before simulating one
		// owned by a plugin. Its enable event would remove our test class.
		await classicSaveReady(page);
		await page.evaluate(() => {
			window.attemptedPublish = false;
			document.getElementById('publish').addEventListener(
				'click',
				(e) => {
					e.preventDefault();
					window.attemptedPublish = true;
				},
				{ capture: true },
			);
			document.getElementById('save-post').disabled = true;
		});
		await control(dialog(page), 'Apply and save').click();
		await board.getByRole('alert').waitFor();
		assert.equal(await page.evaluate(() => window.attemptedPublish), false);
		assert.equal((await layout(page)).widgets[0].title, 'A private draft');
		await page.evaluate(() => {
			const save = document.getElementById('save-post');
			save.disabled = false;
			window.blockedDrafts = 0;
			save.addEventListener('click', (event) => {
				if (save.matches('.disabled, [aria-disabled="true"]')) {
					event.preventDefault();
					window.blockedDrafts++;
				}
			});
		});
		for (const mode of ['class', 'aria']) {
			await board.locator('.sop-card-main').first().click();
			await textbox(page, 'Title').fill('Unsaved ' + mode);
			await page.evaluate((mode) => {
				const button = document.getElementById('save-post');
				button.classList.toggle('disabled', mode === 'class');
				button.setAttribute('aria-disabled', String(mode === 'aria'));
			}, mode);
			await control(dialog(page), 'Apply and save').click();
			await board.getByRole('alert').waitFor();
			assert.equal((await layout(page)).widgets[0].title, 'Unsaved ' + mode);
			assert.equal(await page.evaluate(() => window.blockedDrafts), 0);
			assert.equal(await page.evaluate(() => window.attemptedPublish), false);
		}
		await page.locator('#save-post').evaluate((el) => el.removeAttribute('aria-disabled'));
		await board.locator('.sop-card-main').first().click();
		await textbox(page, 'Title').fill('A new draft');
		await Promise.all([
			page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
			control(dialog(page), 'Apply and save').click(),
		]);
		await board.waitFor();
		assert.equal((await post(page, id)).status, 'draft');
		assert.equal((await layout(page)).widgets[0].title, 'A new draft');
	},
);

const recoveryRoute = '/siteorigin-panels/v3/autosave';
const recoveryToken = (page) => page.locator('input[name="so_panels_autosave_token"]');
const recoveryCopy = (page, id) =>
	page.evaluate(
		async ({ route, id }) => (await wp.apiFetch({ path: route + '?postId=' + id })).draft,
		{ route: recoveryRoute, id },
	);

test(
	'Classic keeps recovery active when a later submit handler cancels Save Draft',
	{ skip, timeout: 70000 },
	async (t) => {
		const page = await session(t);
		await page.clock.install();
		const board = await draft(page);
		await control(board, 'One column').click();
		await addText(page, board, 'Cove', 'Watch the tide.');
		const id = await saveClassic(page);
		const card = board.locator('.sop-card-main');
		await card.click();
		await textbox(page, 'Title').fill('Beach');
		await apply(page);
		await classicSaveReady(page);
		await page.evaluate(() => {
			window.addEventListener(
				'submit',
				(event) => {
					if (event.target.id !== 'post') return;
					event.preventDefault();
					event.target.dataset.canceled = 'yes';
				},
				{ once: true },
			);
		});
		// Use a real click. Manually dispatching the event would run every
		// listener in the same script, masking an early microtask.
		await page.locator('#save-post').click();
		await page.locator('form#post[data-canceled="yes"]').waitFor();
		await page.clock.fastForward(5300);
		await recoveryToken(page).waitFor({ state: 'attached' });
		const earlier = await recoveryCopy(page, id);
		assert.equal(earlier.panelsData.widgets[0].title, 'Beach');
		await card.click();
		await textbox(page, 'Title').fill('Bluff');
		await apply(page);
		await page.clock.fastForward(5300);
		await page.waitForFunction(
			(token) => document.querySelector('[name="so_panels_autosave_token"]')?.value !== token,
			earlier.token,
		);
		assert.equal((await recoveryCopy(page, id)).panelsData.widgets[0].title, 'Bluff');
		assert.ok(!(await post(page, id)).content.raw.includes('Bluff'));
		await page.reload({ waitUntil: 'domcontentloaded' });
		await control(board, 'Restore layout').click();
		assert.equal((await layout(page)).widgets[0].title, 'Bluff');
	},
);

test(
	'Classic recovery restores an unsaved layout only on request and saves a draft without publishing',
	{ skip, timeout: 80000 },
	async (t) => {
		const page = await session(t);
		await page.clock.install();
		const requests = [];
		const accounts = [];
		page.on('request', (request) => {
			if (!decodeURIComponent(request.url()).includes(recoveryRoute)) return;
			requests.push(request.method());
			accounts.push(
				request.method() === 'GET'
					? Number(new URL(request.url()).searchParams.get('editorUser'))
					: request.postDataJSON().editorUser,
			);
		});
		const board = await draft(page);
		await control(board, 'One column').click();
		await addText(page, board, 'Clouds', 'Things to watch for.');
		const id = await saveClassic(page);
		await board.getByText('Clouds', { exact: true }).waitFor();
		await page.clock.fastForward(6100);
		assert.ok(
			!requests.includes('POST'),
			'Loading and saving immediately does not create extra recovery points',
		);
		await board.locator('.sop-card-main').click();
		await textbox(page, 'Title').fill('Changing tides');
		await apply(page);
		await page.clock.fastForward(5200);
		await recoveryToken(page).waitFor({ state: 'attached' });
		const account = await page.evaluate(() =>
			Number(SiteOriginPanelsConfig.legacyOptions.user),
		);
		assert.ok(account && requests.includes('GET') && requests.includes('POST'));
		assert.ok(
			accounts.every((id) => id === account),
			'Recovery requests stay with the opening account',
		);
		const copy = await recoveryCopy(page, id);
		assert.equal(copy.panelsData.widgets[0].title, 'Changing tides');
		assert.equal(copy.token, await recoveryToken(page).inputValue());
		assert.equal(copy.stale, false);
		const original = await post(page, id);
		assert.equal(original.status, 'draft');
		assert.ok(!original.content.raw.includes('Changing tides'));
		await open(page, 'post.php?post=' + id + '&action=edit&siteorigin_panels=1');
		await control(board, 'Restore layout').waitFor();
		assert.equal(await recoveryToken(page).count(), 0);
		assert.equal(await form(page).isDisabled(), true);
		assert.equal((await layout(page)).widgets[0].title, 'Clouds');
		await control(board, 'Restore layout').click();
		await board.getByText('Changing tides', { exact: true }).waitFor();
		assert.equal(await recoveryToken(page).inputValue(), copy.token);
		assert.equal(await form(page).isEnabled(), true);
		await control(board, 'Undo').click();
		assert.equal((await layout(page)).widgets[0].title, 'Clouds');
		await control(board, 'Redo').click();
		assert.equal((await layout(page)).widgets[0].title, 'Changing tides');
		await saveClassic(page);
		await board.getByText('Changing tides', { exact: true }).waitFor();
		assert.equal(await recoveryCopy(page, id), null);
		assert.equal((await post(page, id)).status, 'draft');
		assert.ok((await post(page, id)).content.raw.includes('Changing tides'));
		const before = requests.length;
		const block = await gutenberg(page);
		await insert(page);
		await control(block, 'One column').click();
		await page.clock.fastForward(6500);
		assert.equal(requests.length, before, 'The block editor owns its own autosaves');
	},
);

test(
	'Classic recovery warns about stale data, respects cancel and deletes only the chosen copy',
	{ skip, timeout: 70000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await control(board, 'One column').click();
		await addText(page, board, 'Original', 'Save the weather report.');
		const id = await saveClassic(page);
		await board.getByText('Original', { exact: true }).waitFor();
		const remote = await layout(page);
		remote.widgets[0].title = 'Earlier edit';
		// Simulate another tab saving a recovery point after the first one loaded.
		await page.evaluate(
			async ({ path, id, remote }) => {
				await wp.apiFetch({
					path,
					method: 'POST',
					data: {
						postId: id,
						panelsData: remote,
						base: SiteOriginPanelsConfig.documentVersion,
					},
				});
			},
			{ path: recoveryRoute, id, remote },
		);
		await board.locator('.sop-card-main').click();
		await textbox(page, 'Title').fill('Later edition');
		await apply(page);
		await saveClassic(page);
		const banner = board.locator('.sop-recovery');
		await banner.getByText(/page has changed since then/).waitFor();
		assert.equal((await recoveryCopy(page, id)).stale, true);
		await control(banner, 'Restore layout').click();
		await dialog(page)
			.getByText(/may undo newer edits/)
			.waitFor();
		await control(dialog(page), 'Cancel').click();
		assert.equal((await layout(page)).widgets[0].title, 'Later edition');
		await control(banner, 'Discard copy').click();
		await control(dialog(page), 'Cancel').click();
		assert.equal((await recoveryCopy(page, id)).panelsData.widgets[0].title, 'Earlier edit');
		await control(banner, 'Discard copy').click();
		await control(dialog(page), 'Discard copy').click();
		await banner.waitFor({ state: 'detached' });
		assert.equal(await recoveryCopy(page, id), null);
		assert.equal(await form(page).isDisabled(), true);
		assert.equal((await layout(page)).widgets[0].title, 'Later edition');
		assert.equal((await post(page, id)).status, 'draft');
	},
);

test(
	'Gutenberg waits for widget validation before saving, releases failed and cancelled requests and keeps the local form',
	{ skip, timeout: 70000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		await insert(page);
		await control(board, 'One column').click();
		const id = await saveBlock(page);
		const before = (await post(page, id)).content.raw;
		await board.locator('.sop-add-widget').first().click();
		await dialog(page).locator('[data-so-widget="WP_Widget_Categories"]').click();
		const title = textbox(page, 'Title:');
		await title.fill('Several hiking routes');
		const locked = () =>
			page.evaluate(() => wp.data.select('core/editor').isPostSavingLocked());
		const held = async () => {
			assert.equal(await locked(), true);
			assert.equal(
				await page.evaluate(() => wp.data.select('core/editor').isSavingPost()),
				false,
			);
			assert.equal((await post(page, id)).content.raw, before);
		};
		await whileValidating(page, held, true);
		await dialog(page).getByText('Check the route title.').waitFor();
		assert.equal(await locked(), false);
		assert.equal(await title.inputValue(), 'Several hiking routes');
		assert.equal(await title.evaluate((node) => node === document.activeElement), true);
		await title.fill('A better route');
		await whileValidating(page, async () => {
			await held();
			await control(dialog(page), 'Stop waiting').click();
		});
		assert.equal(await locked(), false);
		assert.equal(await title.inputValue(), 'A better route');
		await title.fill('Coastal routes');
		await whileValidating(page, held);
		await persisted(page, 'Coastal routes');
		assert.equal(await locked(), false);
		const saved = await post(page, id);
		assert.equal(saved.status, 'draft');
		assert.match(saved.content.raw, /Coastal routes/);
		assert.doesNotMatch(saved.content.raw, /Several hiking routes|A better route/);

		// A second approval can precede the normal WP_Widget update. A
		// keyboard save requested during that first step still belongs to
		// this dialog and must wait for both checks.
		await board.locator('.sop-card-main').first().click();
		await title.fill('Windward routes');
		await page.evaluate(() => {
			jQuery(document).one(
				'close_dialog_validation.approval',
				() =>
					new Promise((resolve) => {
						window.approveWidget = resolve;
					}),
			);
		});
		await apply(page);
		await control(dialog(page), 'Stop waiting').waitFor();
		assert.equal(await locked(), true);
		const kept = await control(dialog(page), 'Stop waiting').evaluate((button) =>
			[{ isComposing: true }, { keyCode: 229 }].every((extra) =>
				button.dispatchEvent(
					new KeyboardEvent('keydown', {
						bubbles: true,
						cancelable: true,
						key: 's',
						code: 'KeyS',
						ctrlKey: true,
						...extra,
					}),
				),
			),
		);
		assert.equal(kept, true, 'Character composition keeps its own save key');
		await page.keyboard.press(process.platform === 'darwin' ? 'Meta+s' : 'Control+s');
		assert.equal((await post(page, id)).content.raw, saved.content.raw);
		await page.evaluate(() => window.approveWidget(true));
		await persisted(page, 'Windward routes');
		assert.equal(await locked(), false);
		assert.match((await post(page, id)).content.raw, /Windward routes/);
	},
);

test(
	'Unapplied widget, row and column changes warn before leaving a saved post in either editor',
	{ skip, timeout: 95000 },
	async (t) => {
		const page = await session(t);
		const modal = dialog(page);
		const guarded = () =>
			page.evaluate(
				() => !window.dispatchEvent(new Event('beforeunload', { cancelable: true })),
			);
		const discard = async () => {
			await control(modal, 'Cancel').click();
			await control(modal, 'Discard changes').waitFor();
			assert.equal(await guarded(), true, 'The decision is still pending');
			await control(modal, 'Discard changes').click();
			await modal.waitFor({ state: 'hidden' });
			assert.equal(await guarded(), false, 'Discarding leaves the saved post clean');
		};
		for (const block of [false, true]) {
			let board = block ? await gutenberg(page) : await draft(page);
			if (block) await insert(page);
			await control(board, 'Two columns').click();
			await addText(page, board, 'Old route', 'On foot');
			if (block) {
				board = await gutenberg(page, await saveBlock(page));
				await board.waitFor();
				const edit = board.locator('.sop-preview-edit');
				if (await edit.count()) await edit.click();
			} else await saveClassic(page);
			await board.locator('.sop-card-main').first().click();
			const title = textbox(page, 'Title');
			await title.waitFor();
			assert.equal(await guarded(), false, 'Opening a dialog has not changed the post');
			await title.fill('Unsaved trail');
			await stayOnPage(page);
			assert.equal(await title.inputValue(), 'Unsaved trail');
			await discard();
			await board.getByText('Old route', { exact: true }).first().waitFor();
			await control(board, 'Edit Row 1').click();
			await modal.getByText('Exact widths and ratios', { exact: true }).click();
			const width = modal.locator('.sop-width input').first();
			const divider = modal.getByRole('separator');
			await width.fill('50');
			assert.equal(await guarded(), false, 'Repeating a displayed width keeps the row clean');
			await width.fill('38.75');
			assert.equal(await guarded(), true, 'Protect the exact width before it loses focus');
			await composingInput(width);
			await keepControl(width, [
				{ key: 'Enter', keyCode: 13, ctrlKey: true, altKey: true },
				{ key: 'Enter', keyCode: 13, shiftKey: true },
				{ key: 'Enter', keyCode: 13, handled: true },
				{ key: 'Enter', keyCode: 13, repeat: true },
				{ key: 'Escape', keyCode: 27, altKey: true },
				{ key: 'Escape', keyCode: 27, handled: true },
				{ key: 'Escape', keyCode: 27, repeat: true },
			]);
			assert.equal(await divider.getAttribute('aria-valuenow'), '50');
			await width.press('Escape');
			assert.equal(Number(await width.inputValue()), 50);
			assert.equal(await guarded(), false, 'Escape discarded only the uncommitted width');
			await width.fill('38.75');
			await stayOnPage(page);
			assert.equal(await width.inputValue(), '38.75');
			await width.press('Enter');
			assert.equal(await divider.getAttribute('aria-valuenow'), '38.75');
			await discard();
			await control(board, 'Add row').first().click();
			await textbox(page, 'Row label').fill('Proposed route');
			assert.equal(await guarded(), true);
			await discard();
			await menu(board, 'Row 1, Column 2 actions', 'Column styles');
			await modal.getByRole('searchbox').first().fill('Background color');
			await textbox(page, 'Background color').fill('#225588');
			assert.equal(await guarded(), true);
			await discard();
			if (block) continue;
			await board.locator('.sop-add-widget').last().click();
			await modal.locator('[data-so-widget="SiteOrigin_Panels_Widgets_Layout"]').click();
			const nested = modal.locator('[data-so-editor="field"]').first();
			await control(nested, 'One column').click();
			await nested.locator('.sop-add-widget').click();
			await modal.locator('[data-so-widget="WP_Widget_Text"]').click();
			await textbox(page, 'Title').fill('Inside');
			await control(modal, 'Cancel').click();
			await control(modal, 'Discard changes').click();
			await nested.waitFor();
			assert.equal(await guarded(), true, 'The outer widget still has a pending row');
			await discard();
			await board.locator('.sop-card-main').first().click();
			await title.fill('Applied trail');
			await saveMode(page).check();
			await classicSaveReady(page);
			const prompts = [];
			const leaving = async (prompt) => {
				prompts.push(prompt.type());
				await prompt.accept();
			};
			page.on('dialog', leaving);
			await Promise.all([
				page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
				control(modal, 'Apply and save').click(),
			]);
			page.off('dialog', leaving);
			assert.deepEqual(prompts, [], 'Apply and save must leave without a warning');
			await board.waitFor();
			assert.equal((await layout(page)).widgets[0].title, 'Applied trail');
		}
	},
);

test(
	'Classic warns on navigation after layout edits but undo and successful saves leave cleanly',
	{ skip, timeout: 55000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		const unexpected = [];
		const leave = async (prompt) => {
			unexpected.push(prompt.type());
			await prompt.accept();
		};
		await control(board, 'One column').click();
		page.on('dialog', leave);
		await saveClassic(page);
		page.off('dialog', leave);
		await board.waitFor();
		assert.deepEqual(unexpected, []);
		await addText(page, board, 'Unsaved changes', 'Hold this thought.');
		await stayOnPage(page);
		assert.equal((await layout(page)).widgets[0].title, 'Unsaved changes');
		await control(board, 'Undo').click();
		assert.equal((await layout(page)).widgets.length, 0);
		page.on('dialog', leave);
		await page.reload({ waitUntil: 'domcontentloaded' });
		page.off('dialog', leave);
		await board.waitFor();
		assert.deepEqual(unexpected, []);
		await addText(page, board, 'Pending changes', 'A prevented form submit is not a save.');
		await page.evaluate(() => {
			const form = document.querySelector('[data-so-post]').closest('form');
			form.addEventListener('submit', (event) => event.preventDefault(), { once: true });
			form.requestSubmit();
		});
		await stayOnPage(page);
		assert.equal((await layout(page)).widgets[0].title, 'Pending changes');
	},
);
