/**
 * Additional checks for disposable sites prepared with the documented fixtures.
 * Run with the same local session variables as tests/editor.browser.mjs.
 */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip } from './browser/session.mjs';
import {
	addText,
	apply,
	control,
	dialog,
	draft,
	getBlocks,
	gutenberg,
	insert,
	layout,
	post,
	saveBlock,
	saveClassic,
	textbox,
} from './browser/editor-page.mjs';

if (process.env.WP_LEGACY_LAYOUT_POST_ID)
	test(
		'An older layout appears only as a dismissible recovery link on a current block page',
		{ skip, timeout: 45000 },
		async (t) => {
			const id = Number(process.env.WP_LEGACY_LAYOUT_POST_ID);
			assert.ok(
				Number.isSafeInteger(id) && id > 0,
				'Set WP_LEGACY_LAYOUT_POST_ID to a page ID',
			);
			const page = await session(t);
			await gutenberg(page, id);
			const source = (await post(page, id)).content.raw;
			const link = page.getByRole('link', { name: 'View recovery options' });
			await link.waitFor();
			const state = () =>
				page.evaluate(() => {
					const legacy = window.SiteOriginPanelsConfig.legacyLayout;
					const notices = wp.data
						.select('core/notices')
						.getNotices()
						.filter(({ id }) => id === 'siteorigin-panels-legacy-layout');
					return {
						url: legacy?.toolsUrl,
						notices: notices.map(({ actions, isDismissible }) => ({
							actions: actions.map(({ url }) => url),
							isDismissible,
						})),
						dirty: wp.data.select('core/editor').isEditedPostDirty(),
						blocks: wp.data
							.select('core/block-editor')
							.getBlocks()
							.map(({ name }) => name),
					};
				});
			const first = await state();
			assert.equal(first.dirty, false);
			assert.deepEqual(first.notices, [{ actions: [first.url], isDismissible: true }]);
			assert.equal(await link.getAttribute('href'), first.url);
			assert.equal(new URL(first.url).origin, new URL(page.url()).origin);
			assert.equal(new URL(first.url).searchParams.get('post'), String(id));
			assert.deepEqual(
				first.blocks,
				await page.evaluate(
					(html) => wp.blocks.parse(html).map(({ name }) => name),
					source,
				),
			);
			await link
				.locator('xpath=ancestor::*[.//button][1]')
				.getByRole('button', { name: /dismiss|close/i })
				.click();
			await link.waitFor({ state: 'detached' });
			await page.evaluate(() =>
				wp.data
					.dispatch('core/block-editor')
					.selectBlock(wp.data.select('core/block-editor').getBlockOrder()[0]),
			);
			assert.deepEqual(await state(), { ...first, notices: [] });
			assert.equal((await post(page, id)).content.raw, source);
		},
	);

if (process.env.WP_TEST_ACF === '1')
	test(
		'Actual ACF groups survive both editors, nested widgets, changed choices and native conversion',
		{ skip, timeout: 145000 },
		async (t) => {
			const page = await session(t);

			const types = [
				'WP_Widget_Text',
				'WP_Widget_Custom_HTML',
				'WP_Widget_Archives',
				'SiteOrigin_Widget_Button_Widget',
				'SiteOrigin_Panels_Widgets_Layout',
			];
			const value = async () => ({
				guide: await textbox(page, 'Trail guide').inputValue(),
				summit: await dialog(page).getByLabel('Summit', { exact: true }).isChecked(),
				number: await dialog(page)
					.getByLabel('Landmark number', { exact: true })
					.inputValue(),
			});
			for (const block of [false, true]) {
				let board = block ? await gutenberg(page) : await draft(page);
				if (block) await insert(page);
				await control(board, 'One column').click();
				for (const [i, type] of types.entries()) {
					await board.locator('.sop-add-widget').last().click();
					await dialog(page)
						.locator('[data-so-widget="' + type + '"]')
						.click();
					await textbox(page, 'Trail guide').fill(type);
					await dialog(page).getByLabel('Summit', { exact: true }).check();
					await dialog(page).getByLabel('Blue route', { exact: true }).check();
					await dialog(page)
						.getByLabel('Landmark number', { exact: true })
						.fill(String(i));
					if (i === 0) await textbox(page, 'Text').fill('Cape nature reserve');
					if (i === 1) await textbox(page, 'Content').fill('<h2>Fynbos guide</h2>');
					if (i === 2)
						await dialog(page)
							.locator('.sop-legacy-form input[id$="-title"]')
							.first()
							.fill('Flowering seasons');
					if (i === 3) {
						await textbox(page, 'Button Text').fill('Explore');
						await textbox(page, 'Destination URL').fill('/visit/');
					}
					if (i === 4) {
						const nested = dialog(page).locator('[data-so-editor="field"]').first();
						await control(nested, 'One column').click();
						await addText(page, nested, 'Moisture', 'Fall of rain.');
					}
					await apply(page);
					await board.locator('.sop-card-main').nth(i).waitFor();
				}
				const read = async () =>
					block ? (await getBlocks(page))[0].attributes.panelsData : layout(page);
				for (const changes of [false, true]) {
					const id = block ? await saveBlock(page) : await saveClassic(page);
					if (block) board = await gutenberg(page, id);
					await board.waitFor();
					if (await board.locator('.sop-preview-edit').count())
						await board.locator('.sop-preview-edit').click();
					await board.locator('.sop-card-main').nth(4).waitFor();
					const current = await read();
					assert.equal(current.widgets.length, 5);
					if (block) {
						// Native blocks have no matching ACF widget location. A retained layout
						// must still expose the same fields after the group is saved and parsed.
						const fields = await page.evaluate((source) => {
							const api = window.SiteOriginPanels;
							const blocks = wp.blocks.parse(
								wp.blocks.serialize([api.asGroup(api.read(source))]),
							);
							return api
								.fromBlocks(blocks)
								.attributes.panelsData.widgets.map((widget) => widget.acf);
						}, current);
						assert.deepEqual(
							fields,
							current.widgets.map((widget) => widget.acf),
						);
					}
					for (const [i, type] of types.entries()) {
						const data = current.widgets[i];
						assert.equal(data.acf.field_so_guide, (changes ? 'Edited ' : '') + type);
						assert.deepEqual(
							data.acf.field_so_markers,
							changes ? ['blue'] : ['0', 'blue'],
						);
						assert.equal(data.acf.field_so_landmark, String(i));
						assert.equal('_acf_fields' in data, false);
						await board.locator('.sop-card-main').nth(i).click();
						await textbox(page, 'Trail guide').waitFor();
						assert.deepEqual(await value(), {
							guide: (changes ? 'Edited ' : '') + type,
							summit: !changes,
							number: String(i),
						});
						if (!changes) {
							await textbox(page, 'Trail guide').fill('Edited ' + type);
							await dialog(page).getByLabel('Summit', { exact: true }).uncheck();
							await apply(page);
						} else await control(dialog(page), 'Cancel').click();
					}
					assert.equal(current.widgets[0].text, 'Cape nature reserve');
					assert.equal(current.widgets[1].content, '<h2>Fynbos guide</h2>');
					assert.equal(current.widgets[2].title, 'Flowering seasons');
					assert.equal(current.widgets[3].text, 'Explore');
					const inner =
						typeof current.widgets[4].panels_data === 'string'
							? JSON.parse(current.widgets[4].panels_data)
							: current.widgets[4].panels_data;
					assert.equal(inner.widgets[0].title, 'Moisture');
				}
			}
		},
	);
