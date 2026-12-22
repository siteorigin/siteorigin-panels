import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip } from './session.mjs';
import { classic, draft, getBlocks, gutenberg, insert, layout, open } from './editor-page.mjs';

const source = {
	grids: [
		{ cells: 1, label: 'Entrance' },
		{ cells: 2, label: 'Coast', color_label: 'red', style: { padding: '20px' } },
	],
	grid_cells: [
		{ grid: 0, weight: 1 },
		{ grid: 1, weight: 0.25, style: { padding: '8px' } },
		{ grid: 1, weight: 0.75 },
	],
	widgets: ['Harbour', 'Cliff', 'Shore'].map((title, id) => ({
		title,
		text: 'Walk to ' + title,
		panels_info: {
			id,
			class: 'WP_Widget_Text',
			grid: id ? 1 : 0,
			cell: id === 2 ? 1 : 0,
			label: title,
			widget_id: 'original-' + id,
			style: { padding: '6px' },
		},
	})),
};

if (process.env.WP_TEST_LEGACY_CUSTOM_LAYOUTS === '1')
	for (const mode of ['Classic', 'Gutenberg'])
		test(
			mode +
				' saves an individual widget and a styled row through the original Premium Custom Layouts script',
			{ skip, timeout: 90000 },
			async (t) => {
				const page = await session(t);
				const block = mode === 'Gutenberg';
				const board = block ? await gutenberg(page) : await draft(page);
				if (block) await insert(page, { panelsData: source });
				else
					await page.evaluate((data) => window.soPanelsBuilderView.setData(data), source);
				await board.waitFor();
				if (await board.locator('.sop-preview-edit').count())
					await board.locator('.sop-preview-edit').click();
				const data = async () =>
					block ? (await getBlocks(page))[0].attributes.panelsData : layout(page);
				const prior = await data();
				const prompts = [];
				page.on('dialog', async (dialog) => {
					prompts.push(dialog.type());
					await dialog.accept(
						dialog.type() === 'prompt'
							? 'Coast ' + mode + ' ' + prompts.length
							: undefined,
					);
				});
				await page.evaluate(() => {
					if (!window.soPremiumCustomLayoutsContext?.nonce)
						throw new Error('Enable the original Premium Custom Layouts add-on.');
					window.legacyActionErrors = [];
					wp.hooks.addAction(
						'siteorigin.panels.extensionError',
						'test/layouts',
						(error, scope) => window.legacyActionErrors.push([scope, error.message]),
					);
				});
				const records = [];
				for (const kind of ['widget', 'row']) {
					const selector =
						kind === 'widget'
							? '.sop-card .sop-actions-menu button'
							: '.sop-row-heading .sop-actions-menu button';
					await board.locator(selector).nth(1).click();
					const [response] = await Promise.all([
						page.waitForResponse(
							(r) =>
								r.request().method() === 'POST' &&
								new URLSearchParams(r.request().postData() || '').get('action') ===
									'so_premium_create_custom_layout',
						),
						page.waitForEvent('dialog', {
							predicate: (dialog) => dialog.type() === 'alert',
						}),
						page
							.getByRole('menuitem', { name: 'Save as Custom Layout', exact: true })
							.click(),
					]);
					assert.deepEqual(await page.evaluate(() => window.legacyActionErrors), []);
					const saved = await response.json();
					assert.equal(saved.success, true);
					const id = saved.data?.post_id;
					assert.ok(Number.isSafeInteger(id) && id > 0);
					records.push(id);
					assert.deepEqual(await data(), prior);
				}
				assert.deepEqual(prompts, ['prompt', 'alert', 'prompt', 'alert']);
				assert.notEqual(records[0], records[1]);
				for (const [index, id] of records.entries()) {
					await open(page, 'post.php?post=' + id + '&action=edit');
					await classic(page).waitFor();
					assert.equal(
						await page.locator('#post_type').inputValue(),
						'so_custom_layouts',
					);
					assert.equal(await page.locator('#original_post_status').inputValue(), 'draft');
					const saved = await layout(page);
					assert.deepEqual(
						await page.evaluate(() => window.soPanelsBuilderView.currentData),
						saved,
					);
					await page.locator('#post-body-content').waitFor();
					assert.equal(saved.grids.length, 1);
					assert.equal(saved.grid_cells.length, index + 1);
					assert.deepEqual(
						saved.widgets.map((widget) => widget.title),
						index ? ['Cliff', 'Shore'] : ['Cliff'],
					);
					const ids = new Set();
					for (const [i, item] of saved.widgets.entries()) {
						const details = item.panels_info;
						assert.equal(details.label, item.title);
						assert.equal(details.style.padding, '6px');
						assert.equal(Number(details.grid), 0);
						assert.equal(Number(details.cell), i);
						assert.ok(details.widget_id && !details.widget_id.startsWith('original-'));
						ids.add(details.widget_id);
					}
					assert.equal(ids.size, saved.widgets.length);
					if (index) {
						assert.equal(saved.grids[0].label, 'Coast');
						assert.equal(saved.grids[0].color_label, 'red');
						assert.equal(saved.grids[0].style.padding, '20px');
						assert.equal(saved.grid_cells[0].style.padding, '8px');
						assert.deepEqual(
							saved.grid_cells.map((cell) => Number(cell.weight)),
							[0.25, 0.75],
						);
					}
				}
				if (!block) {
					await open(page, 'post-new.php?post_type=so_custom_layouts');
					const importForm = page.locator('.so-premium-custom-layouts-submit');
					await importForm.waitFor();
					assert.equal(
						await page.evaluate(() => window.soPanelsBuilderView.currentData),
						'',
					);
					const selector =
						'.siteorigin-widget-field-custom_layouts_importer .siteorigin-widget-autocomplete-input';
					await page.locator(selector).fill(String(records[1]));
					await importForm.click();
					await importForm.waitFor({ state: 'hidden' });
					await page.locator('#post-body-content').waitFor();
					await classic(page).getByText('Shore', { exact: true }).first().waitFor();
					const imported = await layout(page);
					assert.deepEqual(
						imported.widgets.map((widget) => widget.title),
						['Cliff', 'Shore'],
					);
					assert.equal(imported.grids[0].label, 'Coast');
				}
			},
		);
