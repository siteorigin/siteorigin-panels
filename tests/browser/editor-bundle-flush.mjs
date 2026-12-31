/** Optional WP_TEST_BUNDLE_FLUSH suite for Widgets Bundle 2.x. */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip, url } from './session.mjs';
import {
	control,
	dialog,
	apply,
	draft,
	focused,
	layout,
	gutenberg,
	insert,
	getBlocks,
	saveBlock,
	saveClassic,
	post,
} from './editor-page.mjs';

if (process.env.WP_TEST_BUNDLE_FLUSH === '1') {
	if (process.env.WP_TEST_STARTER_PATTERNS === '1')
		test(
			'Late WordPress starting patterns leave a new layout and its active visual edit intact',
			{ skip, timeout: 45000 },
			async (t) => {
				const page = await session(t);
				const gate = Promise.withResolvers();
				let requested = false;
				await page.route(
					url('wp-json/wp/v2/block-patterns/patterns') + '*',
					async (route) => {
						requested = true;
						await gate.promise;
						await route.continue();
					},
				);
				t.after(gate.resolve);
				const board = await gutenberg(page);
				await page.evaluate(() => {
					wp.data
						.dispatch('core/preferences')
						.set('core', 'enableChoosePatternModal', true);
				});
				const frame = page.locator('iframe[name="editor-canvas"]').first();
				const canvas = (await frame.count()) ? frame.contentFrame() : page;
				await control(canvas, 'Add SiteOrigin Layout').click();
				await control(board, 'One column').click();
				await board.locator('.sop-add-widget').first().click();
				const modal = dialog(page);
				await modal.locator('[data-so-widget="SiteOrigin_Widget_Editor_Widget"]').click();
				const editor = modal
					.frameLocator('.sowb-visual:not([inert]):not([aria-busy="true"]) iframe')
					.first()
					.locator('body');
				await editor.fill('Cliff path');
				assert.ok(requested);
				// Observe both mount and unmount without any Playwright actions.
				// The shared helper for initial welcome dialogs must not close it.
				await page.evaluate(() => {
					const observer = new MutationObserver(() => {
						if (!document.querySelector('.editor-start-page-options__modal')) return;
						observer.disconnect();
						window.sawStartingPatterns = true;
					});
					observer.observe(document.body, { childList: true, subtree: true });
				});
				gate.resolve();
				await page.waitForFunction(
					() =>
						window.sawStartingPatterns &&
						!document.querySelector('.editor-start-page-options__modal'),
					null,
					{ timeout: 8000 },
				);
				assert.equal(
					await page.evaluate(() =>
						wp.data.select('core/preferences').get('core', 'enableChoosePatternModal'),
					),
					true,
				);
				assert.equal(await page.locator('.sop-modal').count(), 1);
				await focused(editor);
				assert.equal(await editor.innerText(), 'Cliff path');
				await apply(page);
				await modal.waitFor({ state: 'hidden' });
				assert.match(
					(await getBlocks(page))[0].attributes.panelsData.widgets[0].text,
					/Cliff path/,
				);
				await saveBlock(page);
				await board.locator('.sop-card-main').first().click();
				await editor.waitFor();
				assert.equal(await editor.innerText(), 'Cliff path');
			},
		);

	test(
		'The Widgets Bundle icon picker owns its shortcuts while a Page Builder widget is open',
		{ skip, timeout: 55000 },
		async (t) => {
			const page = await session(t);
			const board = await draft(page);
			const modal = dialog(page);
			await control(board, 'One column').click();
			await board.locator('.sop-add-widget').click();
			await modal.locator('[data-so-widget="SiteOrigin_Widget_Button_Widget"]').click();
			const text = modal.getByRole('textbox', { name: 'Button Text', exact: true });
			await text.fill('Coastal walk');
			await modal
				.locator('summary')
				.filter({ hasText: /^Icon$/ })
				.click();
			const choose = control(modal, 'Choose icon');
			await choose.click();
			const picker = page.locator('.sowb-icon-modal');
			const search = picker.getByRole('searchbox', { name: 'Search icons' });
			await search.fill('anchor');
			await picker.locator('.sowb-glyphs button').first().waitFor();
			await search.press('ControlOrMeta+Enter');
			assert.equal((await layout(page)).widgets.length, 0);
			assert.ok(await search.isVisible());
			await search.press('Escape');
			await picker.waitFor({ state: 'hidden' });
			assert.equal(await text.inputValue(), 'Coastal walk');
			await choose.click();
			await search.fill('anchor');
			await picker.locator('.sowb-glyphs button').first().click();
			await picker.waitFor({ state: 'hidden' });
			assert.equal((await layout(page)).widgets.length, 0);
			await text.press('ControlOrMeta+Enter');
			await modal.waitFor({ state: 'hidden' });
			const widget = (await layout(page)).widgets[0];
			assert.equal(widget.text, 'Coastal walk');
			assert.match(JSON.stringify(widget), /anchor/);
		},
	);
	for (const block of [false, true]) {
		const mode = block ? 'Gutenberg' : 'Classic';
		test(
			mode +
				' waits for Widgets Bundle fields before validating a widget and saving the page',
			{ skip, timeout: 135000 },
			async (t) => {
				const page = await session(t);
				const board = block ? await gutenberg(page) : await draft(page);
				const original = {
					grids: [{ cells: 1 }],
					grid_cells: [{ grid: 0, weight: 1 }],
					widgets: [
						{
							text: 'View places',
							url: '/#places',
							extension_value: { count: 0, note: 'Retained' },
							panels_info: {
								class: 'SiteOrigin_Widget_Button_Widget',
								grid: 0,
								cell: 0,
								widget_id: 'sky',
								raw: false,
							},
						},
					],
				};
				if (block) {
					await insert(page, { panelsData: original });
					await board.waitFor();
					const edit = board.locator('.sop-preview-edit');
					if (await edit.count()) await edit.click();
				} else
					await page.evaluate(
						(data) => window.soPanelsBuilderView.setData(data),
						original,
					);
				const modal = dialog(page),
					card = board.locator('.sop-card-main').first();
				const values = async () =>
					block ? (await getBlocks(page))[0].attributes.panelsData : layout(page);
				const text = modal.getByRole('textbox', { name: 'Button Text', exact: true });
				await card.waitFor();
				const before = await values();
				await card.click();
				await text.waitFor();
				assert.equal(await text.inputValue(), 'View places');
				await apply(page);
				await modal.waitFor({ state: 'hidden' });
				assert.deepEqual(
					await values(),
					before,
					'Unchanged fields do not acquire defaults',
				);
				const postId = block ? await saveBlock(page) : null;
				const saved = block ? (await post(page, postId)).content.raw : null;
				await card.click();
				await text.fill('Changes in progress');
				await page.evaluate(() => {
					window.proposals = [];
					const api = window.sowbForms;
					if (!api?.registerFieldFlusher)
						throw Error('Widgets Bundle field flushers are unavailable');
					const field = document.querySelector(
						'.sop-modal .sowb-field[data-field="text"]',
					);
					const type = field.dataset.sowFieldType;
					const previous = window._widgetFieldFlushers?.[type];
					api.registerFieldFlusher(type, (element, options) => {
						const row = element[0] || element;
						if (row !== field) return previous?.(element, options);
						return new Promise((resolve, reject) => {
							window.requested = {
								signal: options.signal,
								change(value) {
									if (!options.signal.aborted)
										api.setWidgetFormValues(row.closest('.sowb-form'), {
											text: value,
										});
									resolve();
								},
								reject() {
									reject(new Error('Check the field'));
								},
							};
						});
					});
					jQuery(document).on(
						'close_dialog_validation.panelsTest',
						(_event, data, widget) => {
							if (widget === 'SiteOrigin_Widget_Button_Widget')
								window.proposals.push(data.text);
						},
					);
				});
				const running = control(modal, 'Stop waiting');
				const inspect = control(modal, 'Preview');
				const start = async (preview = false) => {
					await page.evaluate(() => {
						window.requested = null;
					});
					if (preview) await inspect.press('Enter');
					else await apply(page);
					await running.waitFor();
					await page.waitForFunction(() => !!window.requested?.signal);
					if (block)
						assert.equal(
							await page.evaluate(() =>
								wp.data.select('core/editor').isPostSavingLocked(),
							),
							!preview,
						);
					assert.deepEqual(await page.evaluate(() => window.proposals), []);
					assert.deepEqual(await values(), before);
				};
				const idle = async () => {
					await running.waitFor({ state: 'hidden' });
					if (block)
						assert.equal(
							await page.evaluate(() =>
								wp.data.select('core/editor').isPostSavingLocked(),
							),
							false,
						);
				};
				const preview = modal.frameLocator('iframe.sop-frame');
				await start(true);
				await running.click();
				await idle();
				assert.equal(await page.evaluate(() => window.requested.signal.aborted), true);
				await page.evaluate(() => window.requested.change('Outdated preview'));
				assert.equal(await text.inputValue(), 'Changes in progress');
				await start(true);
				await page.evaluate(() => window.requested.reject());
				await modal.getByText('Check the field', { exact: true }).waitFor();
				await idle();
				await focused(text);
				assert.equal(await modal.locator('iframe.sop-frame').count(), 0);
				await start(true);
				await page.evaluate(() => window.requested.change('For review only'));
				await idle();
				await preview.getByText('For review only', { exact: true }).waitFor();
				await focused(inspect);
				assert.deepEqual(await page.evaluate(() => window.proposals), []);
				assert.deepEqual(await values(), before);
				if (block) assert.equal((await post(page, postId)).content.raw, saved);
				await control(modal, 'Content').click();
				assert.equal(await text.inputValue(), 'For review only');
				await text.fill('Changes in progress');
				await start();
				if (block) await page.keyboard.press('ControlOrMeta+s');
				await running.click();
				await idle();
				assert.equal(await page.evaluate(() => window.requested.signal.aborted), true);
				await page.evaluate(() => window.requested.change('Outdated input'));
				await text.waitFor();
				assert.equal(await text.inputValue(), 'Changes in progress');
				if (block) assert.equal((await post(page, postId)).content.raw, saved);
				await start();
				await page.evaluate(() => window.requested.reject());
				await modal.getByText('Check the field', { exact: true }).waitFor();
				await idle();
				assert.equal(await text.inputValue(), 'Changes in progress');
				assert.ok(
					await text.evaluate((input) => input.ownerDocument.activeElement === input),
				);
				await start();
				if (block) await page.keyboard.press('ControlOrMeta+s');
				await page.evaluate(() => window.requested.change('Show the final list'));
				await modal.waitFor({ state: 'hidden' });
				assert.deepEqual(await page.evaluate(() => window.proposals), [
					'Show the final list',
				]);
				const [widget] = (await values()).widgets;
				assert.equal(widget.text, 'Show the final list');
				assert.deepEqual(widget.extension_value, original.widgets[0].extension_value);
				if (block) {
					await page.waitForFunction(() => {
						const editor = wp.data.select('core/editor');
						return (
							!editor.isSavingPost() &&
							!editor.isPostSavingLocked() &&
							editor.didPostSaveRequestSucceed() &&
							editor.getCurrentPost()?.content?.includes('Show the final list')
						);
					});
					assert.match((await post(page, postId)).content.raw, /Show the final list/);
				} else await saveClassic(page);
				await card.click();
				assert.equal(await text.inputValue(), 'Show the final list');
			},
		);

		test(
			mode + ' flushes a Widgets Bundle visual edit before focus leaves the iframe',
			{ skip, timeout: 90000 },
			async (t) => {
				const page = await session(t);
				const board = block ? await gutenberg(page) : await draft(page);
				if (block) await insert(page);
				await control(board, 'One column').click();
				await board.locator('.sop-add-widget').first().click();
				const modal = dialog(page);
				await modal.locator('[data-so-widget="SiteOrigin_Widget_Editor_Widget"]').click();
				const body = modal
					.frameLocator('.sowb-visual:not([inert]):not([aria-busy="true"]) iframe')
					.first()
					.locator('body');
				await body.click();
				await body.fill('High tide');
				await modal.locator('.sop-main-actions .sop-primary').evaluate((button) => {
					// Some TinyMCE integrations replace content without a native
					// input event. Apply while the editor still owns focus.
					const input = button
						.closest('.sop-modal')
						.querySelector('.sowb-visual textarea');
					window.tinymce
						.get(input.id)
						.setContent('<p>High tide <strong>tomorrow</strong></p>');
					button.click();
				});
				await modal.waitFor({ state: 'hidden' });
				const values = async () =>
					block ? (await getBlocks(page))[0].attributes.panelsData : layout(page);
				assert.match(
					(await values()).widgets[0].text,
					/High tide <strong>tomorrow<\/strong>/,
				);
				if (block) await saveBlock(page);
				else await saveClassic(page);
				await board.locator('.sop-card-main').first().click();
				await body.locator('strong').waitFor();
				assert.equal(await body.innerText(), 'High tide tomorrow');
			},
		);
	}
}
