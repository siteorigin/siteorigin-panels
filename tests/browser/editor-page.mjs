/** Shared Page Builder user actions. Logged-in sessions are owned by each test. */
import assert from 'node:assert/strict';
import { url } from './session.mjs';

export const blockName = 'siteorigin-panels/layout-block';
export const title = 'Builder browser test';
export const control = (root, name) => root.getByRole('button', { name, exact: true });
export const dialog = (page) => page.locator('.sop-modal').last();
export const textbox = (page, name) => dialog(page).getByRole('textbox', { name, exact: true });
export const apply = (page) => dialog(page).locator('.sop-main-actions .sop-primary').click();
export const form = (page) => page.locator('[data-so-post] > textarea[name="panels_data"]');
export const layout = async (page) => JSON.parse(await form(page).inputValue());
export const classic = (page) => page.locator('[data-so-post] .sop-builder').first();
const newClassic = urlPart('post-new.php?post_type=page&siteorigin_panels=1');
function urlPart(path) {
	return 'wp-admin/' + path;
}
export async function focused(locator) {
	const target = await locator.elementHandle();
	const frame = await target.ownerFrame();
	try {
		await frame.waitForFunction(
			(node) => {
				while (node) {
					if (node.ownerDocument.activeElement !== node) return false;
					node = node.ownerDocument.defaultView?.frameElement;
				}
				return true;
			},
			target,
			{ timeout: 5500 },
		);
	} finally {
		await target.dispose();
	}
}

export async function open(page, path) {
	await page.goto(url(urlPart(path)), { waitUntil: 'domcontentloaded' });
	await page.waitForFunction(() => !!window.SiteOriginPanels);
}

export async function classicEditorReady(page) {
	// WebKit can report an initialized 78px iframe before WordPress's
	// autoresize plugin expands it. A click underneath can otherwise land
	// in the iframe between pointer down and pointer up.
	await page.waitForLoadState('load');
	await page.waitForFunction(() => {
		if (!window.tinymce || !document.querySelector('#wp-content-wrap.tmce-active')) return true;
		const editor = window.tinymce.get('content');
		if (!editor?.initialized) return false;
		const minimum = editor.plugins?.wpautoresize
			? Number(editor.settings?.autoresize_min_height) || 1
			: 1;
		return document.getElementById('content_ifr')?.getBoundingClientRect().height >= minimum;
	});
}

export async function draft(page) {
	await page.goto(url(newClassic), { waitUntil: 'domcontentloaded' });
	const board = classic(page);
	await board.waitFor();
	await page.locator('#title').fill(title);
	assert.equal(await form(page).isDisabled(), true, 'Original textarea stays untouched on load');
	return board;
}
export async function classicSaveReady(page) {
	// Leaving a new title schedules a core autosave. Its CSS-only disabled
	// state can begin between Playwright finding Save Draft and clicking it.
	// A late TinyMCE initialization can also make that title part of core's
	// initial snapshot. In that case core skips the save and keeps auto_draft.
	await page.waitForFunction(() => {
		const button = document.getElementById('save-post');
		if (!button || button.matches(':disabled, .disabled, [aria-disabled="true"]')) return false;
		const title = document.getElementById('title');
		return (
			!window.wp?.autosave?.server ||
			window.wp.autosave.server.postChanged?.() === false ||
			!title?.value ||
			title === document.activeElement ||
			!document.getElementById('auto_draft')?.value ||
			!!document.querySelector('#edit-slug-box > *')
		);
	});
}
export async function saveClassic(page) {
	const postId = Number(await page.locator('#post_ID').inputValue());
	await classicSaveReady(page);
	await Promise.all([
		page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
		page.locator('#save-post').click(),
	]);
	await page.waitForFunction(() => !!window.SiteOriginPanels);
	return postId;
}
export async function addText(page, board, heading, body, index = 0) {
	await board.locator('.sop-add-widget').nth(index).click();
	await dialog(page).locator('[data-so-widget="WP_Widget_Text"]').click();
	await textbox(page, 'Title').fill(heading);
	if (body.includes('<')) await control(dialog(page), 'HTML').click();
	await textbox(page, 'Text').fill(body);
	await apply(page);
}
/** Record clipboard writes without touching the system clipboard. */
export async function isolatedClipboard(page) {
	await page.evaluate(() => {
		window.clipboardItems = ['Notes saved on the device'];
		Object.defineProperty(navigator, 'clipboard', {
			configurable: true,
			value: {
				writeText: async (value) => {
					window.clipboardItems.push(value);
				},
				readText: async () => window.clipboardItems.at(-1),
			},
		});
		SiteOriginPanels.stageTransfer(
			JSON.stringify({
				grids: [{ cells: 1, label: 'Previous copy in this tab' }],
				grid_cells: [{ grid: 0, weight: 1 }],
				widgets: [],
			}),
		);
	});
	return () =>
		page.evaluate(() => ({
			device: window.clipboardItems,
			tab: Object.entries(sessionStorage).filter(([key]) =>
				key.startsWith('siteorigin.panels.clipboard.'),
			),
		}));
}

export async function menu(board, label, item) {
	await control(board, label).click();
	await board.page().getByRole('menuitem', { name: item, exact: true }).click();
}
const guided = new WeakSet();
async function dismissNotices(page) {
	await page.waitForFunction(() => wp.data.select('core/editor')?.getCurrentPostId?.());
	// WordPress shows its welcome guide and page-pattern chooser on a fresh install.
	await page.evaluate(() => {
		const prefs = wp.data.dispatch('core/preferences');
		if (!prefs?.set) return;
		for (const context of ['core', 'core/edit-post']) {
			for (const key of ['welcomeGuide', 'showWelcomeGuide', 'enableChoosePatternModal'])
				prefs.set(context, key, false);
		}
	});
	// The starter dialog may open after the editor canvas is already ready.
	// Close it on demand without intercepting Page Builder or media dialogs.
	if (!guided.has(page)) {
		const starter = page
			.locator(
				'.components-modal__screen-overlay:not(.is-animating-out) .editor-start-page-options__modal .components-modal__header button',
			)
			.first();
		// Third-party meta boxes can remount the chooser after a close.
		// Allow the next action to dismiss the new instance too.
		await page.addLocatorHandler(starter, (button) => button.click(), {
			noWaitAfter: true,
		});
		guided.add(page);
	}
	const close = page
		.locator(
			'.components-modal__screen-overlay:not(:has(.sop-modal, .editor-start-page-options__modal)) .components-modal__header button',
		)
		.first();
	if (await close.isVisible()) await close.click();
}
export async function gutenberg(page, postId, language, type = 'page') {
	const locale = language ? '&new_lang=' + encodeURIComponent(language) : '';
	await open(
		page,
		postId
			? 'post.php?post=' + postId + '&action=edit'
			: 'post-new.php?post_type=' + encodeURIComponent(type) + '&block-editor=1' + locale,
	);
	return blockCanvas(page);
}

/** Exercise the actual conversion redirect. Starting another navigation
 * while Gutenberg boots abandons the page a user will see after saving. */
export async function saveConversion(page, expectedId) {
	const id = await saveClassic(page);
	if (expectedId !== undefined) assert.equal(id, expectedId);
	assert.equal(await page.locator('body.block-editor-page').count(), 1);
	const board = await blockCanvas(page);
	assert.equal(
		await page.evaluate(() => Number(wp.data.select('core/editor').getCurrentPostId())),
		id,
	);
	return board;
}

async function blockCanvas(page) {
	await dismissNotices(page);
	await page.waitForFunction(() => wp.blocks.getBlockType('siteorigin-panels/layout-block'));
	// Block API 3 normally runs inside an iframe. Classic meta boxes can
	// still cause WordPress to render the canvas in the main document.
	await page
		.locator('iframe[name="editor-canvas"], .block-editor-writing-flow')
		.first()
		.waitFor();
	const canvas = (await page.locator('iframe[name="editor-canvas"]').count())
		? page.frameLocator('iframe[name="editor-canvas"]')
		: page;
	return canvas.locator('[data-so-editor="block"]').first();
}
export const getBlocks = (page) =>
	page.evaluate(() => wp.data.select('core/block-editor').getBlocks());
export const post = async (page, id, collection = 'pages') =>
	page.evaluate(
		({ id, collection }) =>
			wp.apiFetch({
				path: '/wp/v2/' + encodeURIComponent(collection) + '/' + id + '?context=edit',
			}),
		{ id, collection },
	);
/** Send the platform event through the active WordPress editor without
 * reading or replacing the device clipboard. Use the control's own realm
 * because the post canvas can be in an iframe. */
export function clipboardEvent(target, type, values = {}) {
	return target.evaluate(
		(node, { type, values }) => {
			const view = node.ownerDocument.defaultView;
			const event = new view.ClipboardEvent(type, {
				bubbles: true,
				cancelable: true,
				clipboardData: new view.DataTransfer(),
			});
			// Firefox gives synthetic clipboard events their own DataTransfer.
			// Seed and read the exact object that the editor receives.
			const data = event.clipboardData;
			for (const [mime, value] of Object.entries(values)) data.setData(mime, value);
			node.dispatchEvent(event);
			return {
				prevented: event.defaultPrevented,
				plain: data.getData('text/plain'),
				html: data.getData('text/html'),
			};
		},
		{ type, values },
	);
}

export async function insert(page, attributes = {}) {
	await page.evaluate(
		({ name, attributes, title }) => {
			wp.data.dispatch('core/editor').editPost({ title });
			wp.data
				.dispatch('core/block-editor')
				.insertBlocks(wp.blocks.createBlock(name, attributes));
		},
		{ name: blockName, attributes, title },
	);
}
export async function saveBlock(page, collection = 'pages') {
	const postId = await page.evaluate(async () => {
		const editor = wp.data.select('core/editor');
		await wp.data.dispatch('core/editor').savePost();
		if (!editor.didPostSaveRequestSucceed()) throw Error('WordPress failed to save this page.');
		return editor.getCurrentPostId();
	});
	assert.equal((await post(page, postId, collection)).status, 'draft');
	return postId;
}

/** Hold a custom WP_Widget response while using the real WordPress save
 * shortcut. Release it even if the test fails or the user cancels. */
export async function whileValidating(page, check, reject = false) {
	const path = /siteorigin-panels(?:%2f|\/)v3(?:%2f|\/)widget\b/i;
	let resume;
	const wait = new Promise((done) => (resume = done));
	await page.route(
		path,
		async (route) => {
			const response = await route.fetch();
			await wait;
			if (reject)
				await route.fulfill({
					status: 422,
					json: { code: 'invalid_route', message: 'Check the route title.' },
				});
			else await route.fulfill({ response });
		},
		{ times: 1 },
	);
	try {
		await Promise.all([page.waitForRequest(path), apply(page)]);
		await control(dialog(page), 'Stop waiting').waitFor();
		assert.equal(
			await dialog(page)
				.locator('.sop-dialog__body')
				.evaluate((el) => el.inert),
			true,
		);
		const shortcut = process.platform === 'darwin' ? 'Meta+s' : 'Control+s';
		await page.keyboard.press(shortcut);
		await page.keyboard.press(shortcut);
		await check();
	} finally {
		resume();
	}
}

/** Dismiss the navigation warning as a user choosing to stay would. */
export async function stayOnPage(page) {
	const warning = page.waitForEvent('dialog', { timeout: 6000 }).then(async (prompt) => {
		await prompt.dismiss();
		return prompt.type();
	});
	await page.evaluate(() => window.location.reload());
	assert.equal(await warning, 'beforeunload');
}
