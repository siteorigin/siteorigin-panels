import assert from 'node:assert/strict';
import { cli, mountFixture } from './editor-cli.mjs';
import { session } from './session.mjs';
import {
	apply,
	control,
	dialog,
	getBlocks,
	gutenberg,
	insert,
	saveBlock,
	textbox,
} from './editor-page.mjs';

async function checkFrame(host, title, editable) {
	const element = host.locator('iframe.sop-frame');
	const frame = host.frameLocator('iframe.sop-frame');
	await frame.getByText(title, { exact: true }).waitFor();
	// Read through the containing editor as an actual extension would. An
	// automation driver can still inspect a frame the editor cannot access.
	const state = await element.evaluate((iframe) => {
		const doc = iframe.contentDocument;
		const link = doc?.querySelector('main[data-so-preview] a');
		return {
			host: iframe.ownerDocument.defaultView.crossOriginIsolated,
			frame: doc?.defaultView.crossOriginIsolated,
			active: doc?.querySelectorAll('[data-so-edit]').length,
			sandbox: iframe.getAttribute('sandbox'),
			focus: link?.tabIndex,
			target: link?.getAttribute('target'),
		};
	});
	assert.deepEqual(state, {
		host: true,
		frame: true,
		active: editable ? 1 : 0,
		sandbox: 'allow-same-origin',
		focus: -1,
		target: null,
	});
	return frame;
}

export async function checkIsolation(t) {
	mountFixture(
		t,
		'so-panels-editor-isolation.php',
		new URL('./editor-isolation.php', import.meta.url),
	);
	const page = await session(t);
	const [board, request] = await Promise.all([
		gutenberg(page),
		page.waitForResponse(
			(res) => res.request().isNavigationRequest() && res.url().includes('/post-new.php?'),
		),
	]);
	assert.equal(request.headers()['document-isolation-policy'], 'isolate-and-credentialless');
	assert.equal(await page.evaluate(() => window.crossOriginIsolated), true);
	const created = await page.evaluate(() =>
		Number(wp.data.select('core/editor').getCurrentPostId()),
	);
	assert.ok(Number.isInteger(created) && created > 0);
	t.after(() => cli('post', 'delete', String(created), '--force'));
	await page.evaluate(() => {
		window.SiteOriginPanelsConfig.settings['layout-block-default-mode'] = 'preview';
	});
	const original = {
		grids: [{ cells: 1 }],
		grid_cells: [{ grid: 0, weight: 1 }],
		widgets: [
			{
				title: 'Beach route',
				text: '<a href="/walks" target="_blank">Walking map</a>',
				panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0 },
			},
		],
	};
	await insert(page, { panelsData: original });
	const preview = await checkFrame(board, 'Beach route', true);
	await preview.locator('[data-so-edit]').press('Enter');
	await textbox(page, 'Title').fill('North beach');
	await apply(page);
	const modal = dialog(page);
	await modal.waitFor({ state: 'hidden' });
	await checkFrame(board, 'North beach', true);
	await board.locator('.sop-preview-edit').click();

	// A refused preview must still be visible and retryable on an isolated
	// screen. Leave the actual editor and all other WordPress routes alone.
	await page.route(
		/siteorigin-panels(?:%2f|\/)v3(?:%2f|\/)preview\b/i,
		(route) =>
			route.fulfill({
				status: 403,
				json: { message: 'Review this layout.', data: { status: 403 } },
			}),
		{ times: 1 },
	);
	await control(board, 'Live editor').click();
	const live = page.locator('.sop-modal--fullscreen');
	await live
		.getByRole('alert')
		.filter({ hasText: /403.*Review this layout/ })
		.waitFor();
	await control(live, 'Retry').click();
	const current = await checkFrame(live, 'North beach', true);
	await live.locator('.sop-card-main').hover();
	await current.locator('[data-so-highlight]').waitFor();
	await current.locator('[data-so-edit]').click();
	await textbox(page, 'Title').fill('West beach');
	await apply(page);
	await checkFrame(live, 'West beach', true);
	await control(live, 'Close').last().click();
	await live.waitFor({ state: 'hidden' });
	await control(board, 'History').click();
	await checkFrame(modal, 'West beach', false);
	await modal.locator('.sop-history__list button').nth(1).click();
	await checkFrame(modal, 'North beach', false);
	await control(modal, 'Close').last().click();
	const [block] = await getBlocks(page);
	assert.equal(block.attributes.panelsData.widgets[0].title, 'West beach');
	assert.equal(block.attributes.panelsData.widgets[0].text, original.widgets[0].text);
	assert.equal(await saveBlock(page), created);
}
