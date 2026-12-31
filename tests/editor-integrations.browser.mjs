/**
 * Additional checks for disposable sites prepared with the documented fixtures.
 * Run with the same local session variables as tests/editor.browser.mjs.
 */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip, url } from './browser/session.mjs';
import { composingInput, keepControl } from './browser/editor-ime.mjs';
import './browser/editor-providers.mjs';
import './browser/editor-custom-layouts.mjs';
import './browser/editor-commerce.mjs';
import './browser/editor-bundle-flush.mjs';
import {
	checkCanceledPatternSave,
	checkPatternAnalysis,
	checkPatternVisibility,
} from './browser/editor-pattern-analysis.mjs';
import {
	addText,
	apply,
	classic,
	control,
	dialog,
	draft,
	getBlocks,
	gutenberg,
	insert,
	layout,
	open,
	post,
	saveBlock,
	saveClassic,
	textbox,
} from './browser/editor-page.mjs';

if (process.env.WP_TEST_PATTERN_POLICY === '1') {
	test(
		'Canceling a pattern save keeps the draft separate from public neighbors in search analysis',
		{ skip, timeout: 100000 },
		checkCanceledPatternSave,
	);
	test(
		'Search analysis follows the source audience inside another public pattern',
		{ skip, timeout: 100000 },
		checkPatternVisibility,
	);
}

if (process.env.WP_TEST_PATTERN_ANALYSIS === '1')
	test(
		'Post analysis follows visible synced patterns, repeated references and mixed SiteOrigin blocks',
		{ skip, timeout: 150000 },
		checkPatternAnalysis,
	);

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

if (process.env.WP_TEST_POLYLANG === '1')
	test(
		'Polylang keeps each draft language, switcher identity and accented or RTL content',
		{ skip, timeout: 110000 },
		async (t) => {
			const page = await session(t);
			for (const block of [false, true]) {
				const language = block ? 'fr' : 'ar';
				const heading = block ? 'Balade à la côte' : 'المسار الساحلي';
				const body = block ? 'L’orpin et le pin.' : 'زُهور وغيوم عند الغروب.';
				let board;
				if (block) {
					board = await gutenberg(page, null, language);
					await insert(page);
					await page.evaluate(
						(title) => wp.data.dispatch('core/editor').editPost({ title }),
						heading,
					);
				} else {
					await open(
						page,
						'post-new.php?post_type=page&siteorigin_panels=1&new_lang=' + language,
					);
					board = classic(page);
					await board.waitFor();
					await page.locator('#title').fill(heading);
				}
				assert.equal(await page.locator('#post_lang_choice').inputValue(), language);
				const switcher = async () =>
					page.evaluate(() =>
						Object.keys(SiteOriginPanelsConfig.widgets).filter(
							(c) => SiteOriginPanelsConfig.widgets[c].id_base === 'polylang',
						),
					);
				const names = await switcher();
				assert.equal(names.length, 1);
				assert.doesNotMatch(names[0], /^(spl_object_id:)?\d+$/);
				const select = () => dialog(page).locator('select[name$="[pll_lang]"]');
				const title = () => dialog(page).locator('input[name$="[title]"]');
				const flags = () => dialog(page).locator('input[name$="[show_flags]"]');
				await control(board, 'One column').click();
				await board.locator('.sop-add-widget').first().click();
				await dialog(page)
					.locator('[data-so-widget]')
					.filter({ hasText: 'Language switcher' })
					.click();
				await title().fill(heading);
				await flags().check();
				const picker = await select().count();
				if (picker) await select().selectOption(language);
				await apply(page);
				await board.locator('.sop-card-main').first().waitFor();
				await addText(page, board, heading, body);
				await board.locator('.sop-card-main').nth(1).waitFor();
				// The editor account is English. A new draft already knows the
				// page language before it has been saved to the database.
				const request = page.waitForRequest((request) => {
					if (
						request.method() !== 'POST' ||
						!/siteorigin-panels(?:%2f|\/)v3(?:%2f|\/)preview\b/i.test(request.url())
					)
						return false;
					return request.postDataJSON().panelsData.widgets.length === 2;
				});
				await control(board, 'Live editor').click();
				assert.equal((await request).postDataJSON().previewLanguage, language);
				const checkFrame = async (frame) => {
					await frame.getByText(body).waitFor();
					assert.equal(
						await frame.locator('html').getAttribute('dir'),
						block ? 'ltr' : 'rtl',
					);
					assert.match(
						await frame.locator('html').getAttribute('lang'),
						block ? /^fr(?:-|$)/ : /^ar(?:-|$)/,
					);
					assert.equal(
						await frame.locator('body').evaluate((el) => el.classList.contains('rtl')),
						!block,
					);
				};
				await checkFrame(dialog(page).frameLocator('iframe.sop-frame'));
				await control(dialog(page), 'Close').last().click();
				let id;
				// A widget restriction can differ from the document language.
				// Changing or clearing it should affect that instance alone.
				for (const choice of picker ? [language, 'de', '0'] : [language]) {
					if (choice !== language) {
						await board.locator('.sop-card-main').first().click();
						await select().selectOption(choice);
						await apply(page);
						await dialog(page).waitFor({ state: 'hidden' });
					}
					id = block ? await saveBlock(page) : await saveClassic(page);
					if (block) board = await gutenberg(page, id);
					await board.waitFor();
					if (await board.locator('.sop-preview-edit').count()) {
						await checkFrame(board.frameLocator('iframe.sop-frame'));
						await board.locator('.sop-preview-edit').click();
					}
					await board.locator('.sop-card-main').nth(1).waitFor();
					assert.equal(await page.locator('#post_lang_choice').inputValue(), language);
					assert.deepEqual(await switcher(), names);
					const current = block
						? (await getBlocks(page))[0].attributes.panelsData
						: await layout(page);
					const [first, second] = current.widgets;
					assert.equal(first.panels_info.class, names[0]);
					assert.equal(first.title, heading);
					assert.equal(second.title, heading);
					assert.equal(second.text, body);
					if (picker) assert.equal(first.pll_lang || '0', choice);
					await board.locator('.sop-card-main').first().click();
					assert.equal(await title().inputValue(), heading);
					assert.equal(await flags().isChecked(), true);
					if (picker) assert.equal(await select().inputValue(), choice);
					await control(dialog(page), 'Cancel').click();
				}
				const saved = await post(page, id);
				assert.equal(saved.status, 'draft');
				assert.equal(saved.title.raw, heading);
				assert.ok(saved.content.raw.includes(body));
				await page.goto(saved.link);
				assert.ok((await page.locator('body').innerText()).includes(body));
			}
		},
	);
if (process.env.WP_TEST_WIDGET_OPTIONS === '1')
	test(
		'Widget Options keeps visibility and class controls scoped to native, legacy and bundle widgets',
		{ skip, timeout: 160000 },
		async (t) => {
			const page = await session(t);
			const types = [
				'WP_Widget_Text',
				'WP_Widget_Archives',
				'SiteOrigin_Widget_Button_Widget',
			];
			const section = dialog(page).locator('.sop-widget-options');
			const mobile = section.locator('input[name$="[devices][mobile]"]');
			const classes = section.locator('[name$="[class][classes]"]');
			const tab = (name) => section.getByRole('tab', { name, exact: true });
			const display = async () => {
				await section.locator('summary').first().click();
				await tab('Devices').click();
			};
			const appearance = async () => {
				await tab('Misc & Class,ID').click();
				await tab('Class & ID').click();
			};
			for (const block of [false, true]) {
				let board = block ? await gutenberg(page) : await draft(page);
				if (block) await insert(page);
				await control(board, 'One column').click();
				for (const [i, type] of types.entries()) {
					await board.locator('.sop-add-widget').first().click();
					await dialog(page)
						.locator('[data-so-widget="' + type + '"]')
						.click();
					if (i === 0) {
						await textbox(page, 'Title').fill('Wind');
						await textbox(page, 'Text').fill('Along the coast.');
					}
					if (i === 1)
						await dialog(page)
							.locator('.sop-legacy-form input[id$="-title"]')
							.first()
							.fill('Archive');
					if (i === 2) {
						await textbox(page, 'Button Text').fill('Start');
						await textbox(page, 'Destination URL').fill('/walks/');
					}
					await display();
					assert.equal(await mobile.isChecked(), false);
					if (i === 0) {
						await composingInput(section.locator('select[name$="[devices][options]"]'));
						await keepControl(tab('Devices'), [
							{ key: 'ArrowLeft', ctrlKey: true, altKey: true },
							{ key: 'ArrowRight', isComposing: true },
							{ key: 'Home', shiftKey: true },
							{ key: 'End', metaKey: true },
							{ key: 'Home', keyCode: 229 },
							{ key: 'End', handled: true },
						]);
						const devices = tab('Devices');
						const previous = await devices.evaluate((node) => {
							node.parentElement.dir = 'rtl';
							return (
								node.previousElementSibling || node.parentElement.lastElementChild
							).id;
						});
						await devices.press('ArrowRight');
						assert.equal(
							await devices.evaluate((node) => node.ownerDocument.activeElement.id),
							previous,
						);
						await page.keyboard.press('ArrowLeft');
						assert.equal(await devices.getAttribute('aria-selected'), 'true');
						await devices.evaluate((node) => node.parentElement.removeAttribute('dir'));
					}
					await tab('Devices').press('Home');
					assert.equal(
						await tab('Page Visibility').getAttribute('aria-selected'),
						'true',
					);
					await tab('Devices').click();
					await mobile.check();
					await appearance();
					await classes.fill('coast-' + i);
					if (i === 0) await composingInput(classes);
					await apply(page);
					await board.locator('.sop-card-main').nth(i).waitFor();
				}
				for (const changed of [false, true]) {
					const id = block ? await saveBlock(page) : await saveClassic(page);
					const data = await post(page, id);
					await page.goto(data.link);
					const panels = await page
						.locator('.so-panel')
						.evaluateAll((items) => items.map((item) => [...item.classList]));
					assert.equal(panels.length, 3);
					panels.forEach((names, i) => {
						const enabled = !(changed && i === 0);
						assert.equal(names.includes('extendedwopts-mobile'), enabled);
						assert.equal(
							names.includes(enabled ? 'coast-' + i : 'revised-coast'),
							true,
						);
					});

					if (block) board = await gutenberg(page, id);
					else {
						await open(
							page,
							'post.php?post=' + id + '&action=edit&siteorigin_panels=1',
						);
						board = classic(page);
					}
					await board.waitFor();
					if (await board.locator('.sop-preview-edit').count())
						await board.locator('.sop-preview-edit').click();
					await board.locator('.sop-card-main').nth(2).waitFor();
					const current = block
						? (await getBlocks(page))[0].attributes.panelsData
						: await layout(page);
					assert.equal(current.widgets.length, 3);
					for (const [i, type] of types.entries()) {
						const widget = current.widgets[i];
						const options = widget.extended_widget_opts;
						const enabled = !(changed && i === 0);
						const label = enabled ? 'coast-' + i : 'revised-coast';
						assert.equal(widget.panels_info.class, type);
						assert.equal(!!options.devices.mobile, enabled);
						assert.equal(options.class.classes, label);
						await board.locator('.sop-card-main').nth(i).click();
						await display();
						assert.equal(await mobile.isChecked(), enabled);
						if (!changed && i === 0) await mobile.uncheck();
						await appearance();
						assert.equal(await classes.inputValue(), label);
						if (!changed && i === 0) {
							await classes.fill('revised-coast');
							await apply(page);
						} else await control(dialog(page), 'Cancel').click();
					}
				}
			}
		},
	);

if (process.env.WP_TEST_LIVEMESH === '1')
	test(
		'The Livemesh widget tab filters registered widgets and preserves an edited Button',
		{ skip, timeout: 85000 },
		async (t) => {
			const page = await session(t);
			for (const block of [false, true]) {
				let board = block ? await gutenberg(page) : await draft(page);
				if (block) await insert(page);
				await control(board, 'One column').click();
				await board.locator('.sop-add-widget').click();
				const modal = dialog(page);
				const title = 'Livemesh SiteOrigin Widgets';
				const tab = control(modal, title);
				if (await tab.isVisible()) await tab.click();
				else
					await modal
						.getByRole('combobox', { name: 'Widget group' })
						.selectOption({ label: title });
				assert.equal(await modal.locator('[data-so-widget="WP_Widget_Text"]').count(), 0);
				const names = await modal
					.locator('[data-so-widget]')
					.evaluateAll((buttons) => buttons.map((button) => button.dataset.soWidget));
				assert.ok(names.length > 0 && names.every((name) => name.startsWith('LSOW_')));
				await modal.locator('[data-so-widget="LSOW_Button_Widget"]').click();
				await textbox(page, 'Button Text').fill('Route to the harbour');
				await textbox(page, 'Title').fill('Admission and directions');
				await textbox(page, 'Target URL').fill('/visit/');
				await apply(page);
				await modal.waitFor({ state: 'hidden' });
				const id = block ? await saveBlock(page) : await saveClassic(page);
				const saved = await post(page, id);
				assert.equal(saved.status, 'draft');
				await page.goto(url('?page_id=' + id + '&preview=true'), { waitUntil: 'load' });
				const link = page
					.locator('.lsow-button')
					.filter({ hasText: 'Route to the harbour' })
					.first();
				await link.waitFor();
				assert.equal(await link.evaluate((node) => new URL(node.href).pathname), '/visit/');
				if (block) board = await gutenberg(page, id);
				else await open(page, 'post.php?post=' + id + '&action=edit&siteorigin_panels=1');
				await board.waitFor();
				if (await board.locator('.sop-preview-edit').count())
					await board.locator('.sop-preview-edit').click();
				await board.locator('.sop-card-main').first().click();
				assert.equal(
					await textbox(page, 'Button Text').inputValue(),
					'Route to the harbour',
				);
				assert.equal(await textbox(page, 'Title').inputValue(), 'Admission and directions');
				assert.match(await textbox(page, 'Target URL').inputValue(), /\/visit\/$/);
				await control(modal, 'Cancel').click();
			}
		},
	);
