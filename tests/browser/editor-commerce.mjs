import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip } from './session.mjs';
import { apply, control, dialog, open, textbox } from './editor-page.mjs';

async function group(page, tab) {
	const selection = dialog(page).getByRole('combobox', { name: 'Widget group' });
	await selection.waitFor();
	assert.equal(await selection.inputValue(), 'tab:woocommerce_' + tab.replaceAll('-', '_'));
	return selection;
}

async function archiveContent(page, index, title) {
	const pane = page.locator('.wctb-builder').nth(index);
	const data = pane.locator('input.panels-data');
	await control(pane, 'Open Builder').click();
	const live = page.locator('.sop-live-editor');
	await control(live, 'Add widget').click();
	await (await group(page, 'content-product')).selectOption('all');
	await dialog(page).locator('[data-so-widget="WP_Widget_Text"]').click();
	await textbox(page, 'Title').fill(title);
	await textbox(page, 'Text').fill('Visit ' + title);
	await apply(page);
	await page.keyboard.press('Escape');
	await live.waitFor({ state: 'hidden' });
	assert.equal(JSON.parse(await data.inputValue()).widgets[0].title, title);
}

if (process.env.WP_TEST_LEGACY_WOO === '1')
	for (const archive of [false, true]) {
		const tab = archive ? 'content-product' : 'content-single-product';
		const addon =
			'SiteOrigin_Premium_WooCommerce_Template_' +
			(archive ? 'Loop_Product_Title' : 'Single_Title');
		test(
			'The original WooCommerce ' +
				(archive ? 'archive' : 'single product') +
				' template keeps the selected group and standalone fields',
			{ skip, timeout: 120000 },
			async (t) => {
				const page = await session(t);
				const errors = [];
				page.on('response', (response) => {
					if (response.url().includes('siteorigin-panels/v3/') && !response.ok())
						errors.push([response.status(), new URL(response.url()).pathname]);
				});
				await open(page, 'admin.php?page=so-wc-templates&tab=' + tab);
				const form = page.locator('form.siteorigin-panels-builder-form');
				const board = form.locator('.siteorigin-panels-builder-container .sop-builder');
				await board.waitFor();
				const type = () =>
					page.evaluate(() => window.soPanelsBuilderView.config.builderType);
				assert.equal(await type(), 'so_premium_wc_template');
				assert.equal(await form.locator('.so-panels-loading').count(), 0);
				const data = async () =>
					JSON.parse(await form.locator('input[name="panels_data"]').inputValue());
				assert.deepEqual(await data(), []);
				const title = 'Coast ' + tab + ' ' + Date.now();
				await form.locator('input[name="so-wc-template-name"]').fill(title);
				assert.equal(await form.locator('#so-wc-activate').isChecked(), false);
				await control(board, 'One column').click();
				await board.locator('.sop-add-widget').click();
				await group(page, tab);
				await dialog(page)
					.locator('[data-so-widget="' + addon + '"]')
					.click();
				await apply(page);
				await board.locator('.sop-card').waitFor();
				const saved = await data();
				assert.equal(saved.widgets[0].panels_info.class, addon);
				if (archive) {
					await archiveContent(page, 0, 'Tide tables');
					await archiveContent(page, 1, 'Closing times');
					assert.deepEqual(await data(), saved);
				}
				assert.deepEqual(errors, []);
				await Promise.all([
					page.waitForURL((url) => Number(url.searchParams.get('template_post_id')) > 0),
					form.locator('#so-wc-save-template').click(),
				]);
				await board.waitFor();
				const id = Number(new URL(page.url()).searchParams.get('template_post_id'));
				assert.equal(
					await page.evaluate(() => window.soPanelsBuilderView.config.postId),
					id,
				);
				assert.equal(await type(), 'so_premium_wc_template');
				assert.equal(
					await form.locator('input[name="so-wc-template-name"]').inputValue(),
					title,
				);
				assert.equal(await form.locator('#so-wc-activate').isChecked(), false);
				const restored = await data();
				assert.equal(restored.widgets[0].panels_info.class, addon);
				assert.equal(
					restored.widgets[0].panels_info.widget_id,
					saved.widgets[0].panels_info.widget_id,
				);
				if (archive) {
					assert.deepEqual(
						await page
							.locator('.wctb-builder input.panels-data')
							.evaluateAll((items) =>
								items.map((field) => JSON.parse(field.value).widgets[0].title),
							),
						['Tide tables', 'Closing times'],
					);
				} else {
					// The original preview posts the live model into an iframe.
					// Keep this edit private and inspect the submitted copy.
					await page.evaluate((layout) => {
						layout.grids[0].label = 'Draft preview';
						window.soPanelsBuilderView.model.loadPanelsData(layout);
					}, restored);
					await board.getByText('Draft preview', { exact: true }).first().waitFor();
					const [preview] = await Promise.all([
						page.waitForResponse(
							(response) =>
								response.request().method() === 'POST' &&
								new URL(response.url()).searchParams.has(
									'siteorigin_premium_template_preview',
								),
						),
						form.locator('#so-wc-preview-template').click(),
					]);
					assert.ok(preview.status() < 400);
					const submitted = new URLSearchParams(preview.request().postData());
					assert.equal(Number(submitted.get('preview_template_post_id')), id);
					const snapshot = JSON.parse(submitted.get('template_preview_panels_data'));
					assert.equal(snapshot.grids[0].label, 'Draft preview');
					assert.deepEqual(snapshot, await data());
				}
				assert.deepEqual(errors, []);
			},
		);
	}
