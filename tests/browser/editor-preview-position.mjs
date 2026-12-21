import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip, url } from './session.mjs';
import {
	control,
	draft,
	addText,
	dialog,
	textbox,
	apply,
	gutenberg,
	insert,
	getBlocks,
} from './editor-page.mjs';

const previewRequest = /siteorigin-panels(?:%2f|\/)v3(?:%2f|\/)preview\b/i;

test(
	'Live preview restores scroll after late media and stops trying when the user moves',
	{ skip, timeout: 70000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await control(board, 'One column').click();
		await addText(page, board, 'Start', 'Watch the incoming tide.');
		const media = url('wp-content/preview-tide.svg');
		const release = [];
		await page.route(media + '*', async (route) => {
			const id = Number(new URL(route.request().url()).searchParams.get('id'));
			if (id > 1) await new Promise((resolve) => (release[id] = resolve));
			await route.fulfill({
				contentType: 'image/svg+xml',
				body: '<svg xmlns="http://www.w3.org/2000/svg" width="200" height="2700"><rect width="200" height="2700" fill="#e5eef4"/></svg>',
			});
		});
		let id = 0;
		await page.route(previewRequest, async (route) => {
			const response = await route.fetch();
			const data = await response.json();
			data.html += '<img id="tide" alt="Coast" src="' + media + '?id=' + ++id + '">';
			await route.fulfill({ response, json: data });
		});
		await control(board, 'Live editor').click();
		const modal = dialog(page);
		const frame = page.frameLocator('iframe.sop-frame');
		const image = frame.locator('#tide');
		await image.evaluate((el) => el.decode());
		const get = () => image.evaluate((el) => el.ownerDocument.defaultView.scrollY);
		await image.evaluate((el) => el.ownerDocument.defaultView.scrollTo(0, 610));
		assert.equal(await get(), 610);
		async function change(title, id) {
			await modal.locator('.sop-card-main').click();
			await textbox(page, 'Title').fill(title);
			const sent = page.waitForRequest(media + '?id=' + id);
			await apply(page);
			await sent;
			await frame.getByText(title, { exact: true }).waitFor();
			assert.ok((await get()) < 40);
		}
		await change('Low tide', 2);
		release[2]();
		await image.evaluate((el) => el.decode());
		await page.waitForFunction(
			() =>
				Math.abs(document.querySelector('iframe.sop-frame')?.contentWindow?.scrollY - 610) <
				2,
		);
		await change('High tide', 3);
		await frame.locator('body').dispatchEvent('wheel', { deltaY: 48 });
		release[3]();
		await image.evaluate((el) => el.decode());
		// The preview sandbox cannot run its own animation callbacks.
		await page.evaluate(
			() =>
				new Promise((resolve) =>
					requestAnimationFrame(() => requestAnimationFrame(resolve)),
				),
		);
		assert.ok((await get()) < 40);
	},
);
test(
	'Long error messages in short live editor windows keep their beginning, Retry, Close and Save reachable',
	{ skip, timeout: 60000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await control(board, 'One column').click();
		await addText(page, board, 'Test', 'A long route');
		let count = 0;
		await page.route(previewRequest, async (route) => {
			if (++count > 2) return route.fallback();
			return route.fulfill({
				status: 403,
				json: {
					message: 'Unable to display this page. ' + 'More information. '.repeat(110),
					data: { status: 403 },
				},
			});
		});
		await control(board, 'Live editor').click();
		await page.setViewportSize({ width: 390, height: 320 });
		const modal = dialog(page);
		const region = modal.locator('.sop-preview--live');
		const retry = control(modal, 'Retry');
		for (const collapsed of [false, true]) {
			if (collapsed) await control(modal, 'Toggle editing panel').click();
			const error = region.getByRole('alert');
			await error.waitFor();
			assert.match(await error.innerText(), /403.*Unable to display/s);
			await region.evaluate((el) => el.scrollTo(0, 0));
			const box = await region.boundingBox();
			assert.ok(box.height > 35);
			assert.ok(Math.abs((await error.boundingBox()).y - box.y) <= 2);
			await retry.scrollIntoViewIfNeeded();
			const visible = await retry.boundingBox();
			assert.ok(
				visible.y >= box.y - 1 && visible.y + visible.height <= box.y + box.height + 1,
			);
			for (const button of [control(modal, 'Close').last(), control(modal, 'Save changes')]) {
				const pos = await button.boundingBox();
				assert.ok(pos.y >= box.y + box.height - 1 && pos.y + pos.height <= 321);
			}
			await retry.click();
		}
		await page.frameLocator('iframe.sop-frame').getByText('A long route').waitFor();
		await control(modal, 'Close').last().click();
		await board.waitFor();
	},
);

test(
	'Live widget links follow hover and keyboard focus across a reordered layout without changing content',
	{ skip, timeout: 65000 },
	async (t) => {
		const page = await session(t, { viewport: { width: 1336, height: 680 } });
		const board = await gutenberg(page);
		await page.evaluate(() => {
			window.SiteOriginPanelsConfig.settings['layout-block-default-mode'] = 'edit';
		});
		const names = Array.from({ length: 12 }, (_, i) => 'Waystation ' + (i + 1) + '.');
		const panelsData = {
			grids: names.map(() => ({ cells: 1 })),
			grid_cells: names.map((_, grid) => ({ grid, weight: 1 })),
			// Imported instances are not required to follow row order.
			widgets: names
				.map((title, grid) => ({
					title,
					text: '<p>We followed the coastline.</p>'.repeat(5),
					panels_info: { class: 'WP_Widget_Text', grid, cell: 0, id: grid },
				}))
				.reverse(),
		};
		await insert(page, { panelsData });
		await control(board, 'Live editor').click();
		const modal = dialog(page);
		const pane = modal.locator('.sop-live-editor');
		const cards = pane.locator('.sop-card');
		const preview = modal.frameLocator('iframe.sop-frame');
		const live = preview.locator('[data-so-edit]');
		const marked = preview.locator('[data-so-highlight]');
		const selected = pane.locator('[data-so-highlight]');
		const visible = (locator) =>
			locator.evaluate((el) => {
				const bounds = el.getBoundingClientRect();
				const panel = el.closest('.sop-live-editor')?.getBoundingClientRect();
				return (
					bounds.top >= (panel?.top || 0) - 1 &&
					bounds.bottom <= (panel?.bottom || el.ownerDocument.defaultView.innerHeight) + 1
				);
			});
		await live.last().getByText(names[11], { exact: true }).waitFor();
		const initial = (await getBlocks(page))[0].attributes.panelsData;
		assert.equal(await visible(live.last()), false);
		await cards.last().locator('.sop-card-main').hover();
		await marked.getByText(names[11], { exact: true }).waitFor();
		assert.equal(await visible(live.last()), true);
		assert.equal(await marked.evaluate((el) => getComputedStyle(el).outlineStyle), 'solid');

		await pane.evaluate((el) => (el.scrollTop = 0));
		assert.equal(await visible(cards.last()), false);
		await live.last().hover();
		await selected.getByText(names[11], { exact: true }).waitFor();
		assert.equal(await visible(cards.last()), true);
		assert.equal(await marked.count(), 0);

		await cards.first().locator('.sop-handle').focus();
		await page.keyboard.press('Tab');
		// WebKit follows the system setting for tabbing to buttons.
		// Select the same keyboard target on every platform.
		await cards.first().locator('.sop-card-main').focus();
		await marked.getByText(names[0], { exact: true }).waitFor();
		assert.equal(await visible(live.first()), true);
		assert.ok(
			await cards.first().evaluate((el) => el.contains(el.ownerDocument.activeElement)),
		);
		assert.deepEqual((await getBlocks(page))[0].attributes.panelsData, initial);

		await pane.locator('.so-row-move').last().press('ArrowUp');
		await live.last().getByText(names[10], { exact: true }).waitFor();
		await control(modal, 'Toggle editing panel').click();
		await pane.waitFor({ state: 'detached' });
		await live.first().hover();
		await control(modal, 'Toggle editing panel').click();
		await page.setViewportSize({ width: 390, height: 680 });
		await cards.last().locator('.sop-card-main').hover();
		await marked.getByText(names[10], { exact: true }).waitFor();
		await marked.click();
		assert.equal(await textbox(page, 'Title').inputValue(), names[10]);
	},
);
