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
	gutenberg,
	layout,
	post,
	saveBlock,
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

export async function checkBrowserBackup(t) {
	localSite('');
	const page = await session(t, { viewport: { width: 680, height: 820 } });
	const id = await seedGuide(page, true, walkingGuide(18));
	assert.ok(Number.isSafeInteger(id) && id > 0);
	t.after(() => cli('post', 'delete', String(id), '--force'));
	const read = () =>
		page.evaluate(() =>
			wp.data
				.select('core/block-editor')
				.getBlocks()
				.map(({ name, attributes }) => ({
					name,
					content:
						attributes.panelsData ??
						attributes.widgetData ??
						attributes.content?.toString(),
				})),
		);
	const board = await gutenberg(page, id);
	await board.waitFor();
	const before = await read();
	// WordPress 7.2's backup view can flag the second Layout because its
	// browser serializer surrounds the saved fallback with line breaks.
	// Check actual saved bytes, including the neighbor's portable copy.
	const neighbors = async () => {
		const { raw } = (await post(page, id)).content;
		const first = raw.indexOf('<!-- wp:siteorigin-panels/layout-block');
		const next = raw.indexOf('<!-- wp:heading', first);
		const delimiter = '<!-- /wp:siteorigin-panels/layout-block -->';
		const last = raw.lastIndexOf(delimiter);
		assert.ok(first > 0 && next > first && last > next);
		assert.ok(raw.slice(next, last).includes('"nearby"'));
		// A fresh Widgets Bundle block may realign default attribute keys
		// with its schema order on first save. Compare its complete data.
		return [
			raw.slice(0, first),
			raw.slice(next, last + delimiter.length),
			await page.evaluate(
				(tail) => wp.blockSerializationDefaultParser.parse(tail),
				raw.slice(last + delimiter.length),
			),
		];
	};
	const savedNeighbors = await neighbors();
	assert.equal(before[1].content.widgets.length, 72);
	const card = board.locator('.sop-card-main').first();
	if (await board.locator('.sop-preview-edit').count())
		await board.locator('.sop-preview-edit').press('Enter');
	await card.click();
	await textbox(page, 'Title').fill('Birds at daybreak');
	await dialog(page).getByRole('checkbox', { name: 'Save all changes now' }).check();
	await page.context().setOffline(true);
	await apply(page);
	await board
		.getByRole('alert')
		.filter({ hasText: /WordPress could not save this post/ })
		.waitFor();
	await card.filter({ hasText: 'Birds at daybreak' }).waitFor();
	assert.equal(await board.getByText('Changes saved.', { exact: true }).count(), 0);
	// Core owns the session backup and chooses how to present it. Exercise
	// its normal local autosave action, without writing browser storage.
	await page.evaluate(() => wp.data.dispatch('core/editor').autosave({ local: true }));
	await page.context().setOffline(false);
	await page.reload({ waitUntil: 'domcontentloaded' });
	const backup = page.getByRole('button', { name: /^(View|Restore) the backup$/ });
	await backup.waitFor();
	assert.ok(!(await post(page, id)).content.raw.includes('Birds at daybreak'));
	const review = /View/.test(await backup.innerText());
	await backup.click();
	if (review) {
		await control(page, 'Restore').click();
	}
	await page.waitForFunction(
		() =>
			wp.data.select('core/block-editor').getBlocks()[1]?.attributes.panelsData?.widgets?.[0]
				?.title === 'Birds at daybreak',
	);
	assert.equal(
		await page.evaluate(() => wp.data.select('core/editor').isEditedPostDirty()),
		true,
	);
	assert.ok(!(await post(page, id)).content.raw.includes('Birds at daybreak'));
	const check = async () => {
		const blocks = await read();
		assert.deepEqual(blocks.slice(2), before.slice(2));
		assert.deepEqual(blocks[0], before[0]);
		const widgets = blocks[1].content.widgets;
		assert.equal(widgets[0].title, 'Birds at daybreak');
		assert.deepEqual(widgets[0].languages, { fr: {}, en: { 0: 'Trail 1' }, ar: [] });
		assert.deepEqual(widgets.slice(1), before[1].content.widgets.slice(1));
	};
	await check();
	assert.equal(await saveBlock(page), id);
	await gutenberg(page, id);
	await board.waitFor();
	await check();
	assert.deepEqual(await neighbors(), savedNeighbors);
	assert.equal(await backup.count(), 0);
}
