import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip, url } from './session.mjs';
import { control, draft, addText, dialog, textbox, apply } from './editor-page.mjs';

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
