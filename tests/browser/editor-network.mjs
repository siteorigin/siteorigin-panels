import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { cli, localSite } from './editor-cli.mjs';
import {
	apply,
	classic,
	classicSaveReady,
	control,
	dialog,
	focused,
	layout,
	post,
	saveClassic,
	textbox,
} from './editor-page.mjs';
import { seedGuide, walkingGuide } from './editor-pace.mjs';
import { session } from './session.mjs';

const route = '/siteorigin-panels/v3/autosave';
const autosave = (request) => decodeURIComponent(request.url()).includes(route);
const token = 'input[name="so_panels_autosave_token"]';

async function guide(t, width) {
	localSite('');
	const page = await session(t, { viewport: { width, height: 740 } });
	await page.clock.install();
	const id = await seedGuide(page, false, walkingGuide(18));
	assert.ok(Number.isSafeInteger(id) && id > 0);
	t.after(() => cli('post', 'delete', String(id), '--force'));
	const board = classic(page);
	const first = board.locator('.sop-card-main').first();
	await first.waitFor();
	const copy = () =>
		page.evaluate(async (path) => (await wp.apiFetch({ path })).draft, route + '?postId=' + id);
	async function edit(title) {
		await first.click();
		await textbox(page, 'Title').fill(title);
		await apply(page);
		await first.filter({ hasText: title }).waitFor();
	}
	await edit('Swifts');
	await page.clock.fastForward(5300);
	await page.locator(token).waitFor({ state: 'attached' });
	const earlier = await copy();
	assert.equal(earlier.panelsData.widgets[0].title, 'Swifts');
	return { page, id, first, board, copy, edit, earlier };
}

async function download(page, name, title, confirm = false) {
	const button = control(classic(page), name);
	const answer =
		confirm &&
		page.waitForEvent('dialog').then(async (notice) => {
			await notice.accept();
			assert.match(notice.message(), /visibility rules/);
		});
	const [file] = await Promise.all([
		page.waitForEvent('download'),
		button.press('Enter'),
		answer,
	]);
	const data = JSON.parse(await readFile(await file.path(), 'utf8'));
	assert.equal(data.widgets.length, 72);
	assert.equal(data.widgets[0].title, title);
	assert.deepEqual(data.widgets[0].languages, { fr: {}, en: { 0: 'Trail 1' }, ar: [] });
	assert.equal(data.widgets[71].title, 'Walk 72');
}

export async function checkOffline(t) {
	const { page, id, first, board, copy, edit, earlier } = await guide(t, 374);
	const methods = [];
	page.on('request', (request) => {
		if (autosave(request)) methods.push(request.method());
	});
	await page.context().setOffline(true);
	await edit('Kingfishers');
	await page.clock.fastForward(5300);
	await control(board, 'Check again').waitFor();
	assert.equal(await page.evaluate(() => navigator.onLine), false);
	await classicSaveReady(page);
	const cancel = () =>
		page.waitForEvent('dialog').then(async (notice) => {
			await notice.dismiss();
			assert.match(notice.message(), /offline/);
		});
	await Promise.all([cancel(), page.locator('#save-post').click()]);
	await focused(control(board, 'Download edited layout'));
	assert.equal((await layout(page)).widgets[0].title, 'Kingfishers');
	await download(page, 'Download edited layout', 'Kingfishers');
	await control(board, 'Live editor').click();
	const live = dialog(page);
	await control(live, 'Toggle editing panel').click();
	await control(live, 'Download edited layout').waitFor();
	await Promise.all([cancel(), control(live, 'Save changes').press('Enter')]);
	await focused(control(live, 'Download edited layout'));
	const clipped = await live
		.locator('.sop-preview--live')
		.evaluate(
			(node) =>
				node.getBoundingClientRect().bottom -
				node.parentElement.getBoundingClientRect().bottom,
		);
	assert.ok(clipped <= 1, 'The recovery notice must leave the entire preview reachable');
	await live
		.locator('.sop-main-actions')
		.getByRole('button', { name: 'Close', exact: true })
		.click();
	await board.waitFor();
	// An intranet can still be usable. A single approval should let
	// the real click reach the form, even when both events fire.
	await page.evaluate(() => {
		const form = document.getElementById('post');
		form.addEventListener(
			'submit',
			(event) => {
				event.preventDefault();
				form.dataset.attempted = 'yes';
			},
			{ once: true },
		);
	});
	const warnings = [];
	const allow = async (notice) => {
		warnings.push(notice.message());
		await notice.accept();
	};
	page.on('dialog', allow);
	await page.locator('#save-post').click();
	await page.locator('#post[data-attempted="yes"]').waitFor();
	page.off('dialog', allow);
	assert.equal(warnings.length, 1);
	assert.match(warnings[0], /offline/);
	methods.length = 0;
	await page.context().setOffline(false);
	await page.waitForFunction(
		({ token, old }) => {
			const current = document.querySelector(token)?.value;
			return current && current !== old;
		},
		{ token, old: earlier.token },
	);
	// Recheck the server token before writing. There was no manual
	// retry, and the older title should never appear as a restore prompt.
	assert.deepEqual(methods, ['GET', 'POST']);
	assert.equal(await control(board, 'Restore layout').count(), 0);
	assert.equal((await copy()).panelsData.widgets[0].title, 'Kingfishers');
	assert.ok(!(await post(page, id)).content.raw.includes('Kingfishers'));
	await page.reload({ waitUntil: 'domcontentloaded' });
	await control(board, 'Restore layout').click();
	await first.filter({ hasText: 'Kingfishers' }).waitFor();
	assert.deepEqual((await layout(page)).widgets[0].languages, {
		fr: {},
		en: { 0: 'Trail 1' },
		ar: [],
	});
	await saveClassic(page);
	await first.filter({ hasText: 'Kingfishers' }).waitFor();
	assert.equal(await copy(), null);
}

export async function checkInterruptedReply(t) {
	const { page, id, board, copy, edit, earlier } = await guide(t, 1100);
	// The server commits, but the browser never receives the new token.
	// This is indistinguishable from an update in a second editor tab.
	await page.route(
		(url) => decodeURIComponent(url.href).includes(route),
		async (intercept) => {
			assert.equal(intercept.request().method(), 'POST');
			const response = await intercept.fetch();
			assert.ok(response.ok());
			await intercept.abort('connectionclosed');
		},
		{ times: 1 },
	);
	await edit('Sunbirds');
	await page.clock.fastForward(5300);
	const retry = control(board, 'Check again');
	await retry.waitFor();
	assert.equal(await page.locator(token).inputValue(), earlier.token);
	const saved = await copy();
	assert.notEqual(saved.token, earlier.token);
	assert.equal(saved.panelsData.widgets[0].title, 'Sunbirds');
	await edit('Petrels');
	await retry.click();
	await control(board, 'Restore layout').waitFor();
	await page.clock.fastForward(31000);
	assert.equal((await copy()).token, saved.token);
	assert.equal((await layout(page)).widgets[0].title, 'Petrels');
	await page.evaluate(() =>
		wp.hooks.addFilter(
			'siteorigin.panels.documentVisibilityRules',
			'siteorigin-panels/test-interruption',
			() => [{ disable_logged_out: true }],
		),
	);
	await download(page, 'Download copy', 'Sunbirds', true);
	await download(page, 'Download edited layout', 'Petrels', true);
	await control(board, 'Discard copy').click();
	await control(dialog(page), 'Discard copy').click();
	await page.waitForFunction(
		({ token, old }) => {
			const current = document.querySelector(token)?.value;
			return current && current !== old;
		},
		{ token, old: earlier.token },
	);
	assert.equal((await copy()).panelsData.widgets[0].title, 'Petrels');
	assert.ok(!(await post(page, id)).content.raw.includes('Petrels'));
	await page.reload({ waitUntil: 'domcontentloaded' });
	await control(board, 'Restore layout').click();
	assert.equal((await layout(page)).widgets[0].title, 'Petrels');
}
