/** Real provider scripts are installed only in the explicitly enabled test sites. */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip, url } from './session.mjs';
import { composingInput, keepControl } from './editor-ime.mjs';
import * as previousBundle from './editor-bundle.mjs';
import {
	apply,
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
} from './editor-page.mjs';

async function formWorkspace(t, block) {
	const page = await session(t);
	let board = block ? await gutenberg(page) : await draft(page);
	if (block) await insert(page);
	await control(board, 'One column').click();
	const modal = dialog(page);
	const card = () => board.locator('.sop-card-main').first();
	const widgets = async () =>
		(block ? (await getBlocks(page))[0].attributes.panelsData : await layout(page)).widgets;
	return {
		page,
		modal,
		async add(name) {
			await board.locator('.sop-add-widget').first().click();
			await modal.locator('[data-so-widget="' + name + '"]').click();
		},
		async read(name) {
			const items = await widgets();
			return name ? items.find((item) => item.panels_info.class === name) : items[0];
		},
		async submit() {
			await apply(page);
			await modal.waitFor({ state: 'hidden' });
			await card().waitFor();
		},
		async reopen(name) {
			const index = name
				? (await widgets()).findIndex((item) => item.panels_info.class === name)
				: 0;
			assert.ok(index >= 0, name);
			await board.locator('.sop-card-main').nth(index).click();
		},
		async save(inspect) {
			const id = block ? await saveBlock(page) : await saveClassic(page);
			const saved = await post(page, id);
			assert.equal(saved.status, 'draft');
			if (inspect) {
				await page.goto(url('?page_id=' + id + '&preview=true'), { waitUntil: 'load' });
				await inspect(page);
			}
			if (block) board = await gutenberg(page, id);
			else await open(page, 'post.php?post=' + id + '&action=edit&siteorigin_panels=1');
			await board.waitFor();
			if (await board.locator('.sop-preview-edit').count())
				await board.locator('.sop-preview-edit').click();
			await card().waitFor();
		},
	};
}

for (const block of [false, true]) {
	const mode = block ? 'Gutenberg' : 'Classic';

	if (process.env.WP_TEST_LEGACY_BUNDLE === '1') {
		if (block)
			test(
				'Gutenberg with legacy Widgets Bundle opens its native Layout Slider in the editor canvas',
				{ skip, timeout: 150000 },
				previousBundle.nativeSlider,
			);
		const examples = [
			[
				'switches visual and HTML modes without leaving detached rich editors',
				previousBundle.richEditors,
			],
			['removes all accordion rows and their editors', previousBundle.accordion],
			['deletes a nested option without altering sibling answers', previousBundle.choices],
			[
				'opens independent Layout Slider fields and preserves the surviving slide',
				previousBundle.slider,
			],
		];
		if (process.env.WP_TEST_LEGACY_BUNDLE_IMAGE)
			examples.push([
				'selects a picture from the WordPress media library',
				previousBundle.picture,
			]);
		for (const [description, exercise] of examples)
			test(
				mode + ' with legacy Widgets Bundle ' + description,
				{ skip, timeout: 150000 },
				async (t) => {
					const workspace = await formWorkspace(t, block);
					assert.equal(
						await workspace.page.evaluate(() => typeof window.jQuery?.fn?.sowSetupForm),
						'function',
						'The first widget should have working controls before a draft is saved',
					);
					await exercise(workspace);
				},
			);
	}

	if (process.env.WP_TEST_BUNDLE_VALIDATION === '1')
		test(
			mode + ' respects Widgets Bundle validation before submitting an edited form',
			{ skip, timeout: 90000 },
			async (t) => {
				const { page, modal, add, read, submit, reopen, save } = await formWorkspace(
					t,
					block,
				);
				const name = 'SiteOrigin_Widget_Button_Widget';
				const modern = await page.evaluate(
					(name) => !!window.SiteOriginWidgets?.hasWidget?.(name),
					name,
				);
				const listen = () =>
					page.evaluate((modern) => {
						window.proposals = [];
						jQuery(document).on('close_dialog_validation.later', () => true);
						jQuery(document).on(
							'sow_validate_widget_data.panelsTest',
							(_event, valid, form, id) => {
								if (id !== 'sow-button') return;
								const snapshot =
									modern && window.sowbForms.getWidgetFormValues(form);
								const label = modern
									? snapshot.text
									: form.find('input[name$="[text]"]').val();
								if (modern) snapshot.text = 'Unrelated mutation';
								window.proposals.push([valid, id, label]);
								return label !== 'Needs review';
							},
						);
					}, modern);
				await listen();
				let updates = 0;
				page.on('request', (request) => {
					if (/siteorigin-panels(?:%2f|\/)v3(?:%2f|\/)widget\b/i.test(request.url()))
						updates++;
				});
				await add(name);
				const text = modern
					? modal.getByRole('textbox', { name: 'Button Text', exact: true })
					: modal.locator('.siteorigin-widget-form input[name$="[text]"]').first();
				await text.fill('Needs review');
				await apply(page);
				await modal.getByText(/widget could not be saved/).waitFor();
				assert.equal(updates, 0);
				assert.equal(await read(), undefined);
				assert.deepEqual(await page.evaluate(() => window.proposals), [
					[true, 'sow-button', 'Needs review'],
				]);
				assert.equal(await text.inputValue(), 'Needs review');
				assert.ok(await text.evaluate((node) => node === document.activeElement));
				await text.fill('Atlantic shore');
				await submit();
				assert.equal(updates, modern ? 0 : 1);
				assert.equal((await read()).text, 'Atlantic shore');
				await save();
				await listen();
				await reopen();
				assert.equal(await text.inputValue(), 'Atlantic shore');
				await text.fill('Needs review');
				await apply(page);
				await modal.getByText(/widget could not be saved/).waitFor();
				assert.equal((await read()).text, 'Atlantic shore');
				await text.fill('Sea cliffs');
				await submit();
				await save();
				assert.equal((await read()).text, 'Sea cliffs');
			},
		);

	if (process.env.WP_TEST_JETPACK_WIDGETS === '1')
		test(
			mode + ' loads Jetpack Social Icons, reorders links and removes the final icon',
			{ skip, timeout: 85000 },
			async (t) => {
				const { page, modal, add, read, submit, reopen, save } = await formWorkspace(
					t,
					block,
				);
				await add('Jetpack_Widget_Social_Icons');
				const list = modal.locator('.jetpack-social-icons-widget-list.ui-sortable');
				const inputs = list.locator('input[name$="[url-icons][]"]');
				const first = 'https://github.com/siteorigin';
				const second = 'https://www.youtube.com/@siteorigin';
				await inputs.first().fill(first);
				assert.equal(
					await page.locator('#tmpl-jetpack-widget-social-icons-template').count(),
					1,
				);
				await modal.locator('.jetpack-social-icons-add-button').click();
				await inputs.nth(1).fill(second);
				const size = modal.locator('select[name$="[icon-size]"]');
				await size.selectOption('large');
				await composingInput(size);
				await composingInput(inputs.first());
				await keepControl(inputs.first(), [
					{ key: 'ArrowDown', altKey: true, ctrlKey: true },
					{ key: 'ArrowDown', altKey: true, shiftKey: true },
					{ key: 'ArrowDown', altKey: true, handled: true },
					{ key: 'ArrowDown', altKey: true, keyCode: 229 },
				]);
				assert.equal(await inputs.first().inputValue(), first);
				await modal.locator('input[name$="[new-tab]"]').check();
				await submit();
				const check = async (urls) => {
					const widget = await read();
					assert.deepEqual(widget['url-icons'], urls);
					assert.deepEqual(
						widget.icons,
						urls.map((url) => ({ url })),
					);
					assert.equal(widget['icon-size'], 'large');
					assert.equal(widget['new-tab'], true);
				};
				await check([first, second]);
				await reopen();
				const handles = list.locator('.handle');
				await handles.last().scrollIntoViewIfNeeded();
				const start = await handles.first().boundingBox();
				const end = await handles.last().boundingBox();
				// Jetpack's handle sits behind the URL input and remove button.
				// Drag from the exposed padding along its edge.
				const x = start.x + 6;
				await page.mouse.move(x, start.y + 6);
				await page.mouse.down();
				await page.mouse.move(x, end.y + end.height - 1, { steps: 18 });
				await page.mouse.up();
				assert.equal(await inputs.first().inputValue(), second);
				await submit();
				await check([second, first]);
				await save(async (preview) => {
					const links = preview.locator('.jetpack-social-widget-list a');
					await links.first().waitFor();
					assert.deepEqual(await links.evaluateAll((all) => all.map((a) => a.href)), [
						second,
						first,
					]);
				});
				await check([second, first]);
				await reopen();
				await inputs.first().press('Alt+ArrowDown');
				assert.equal(await inputs.first().inputValue(), first);
				assert.equal(
					await inputs.last().evaluate((field) => field === document.activeElement),
					true,
				);
				await submit();
				await check([first, second]);
				await reopen();
				await inputs.last().press('Alt+ArrowUp');
				await submit();
				await check([second, first]);
				await reopen();
				const remove = list.locator('.jetpack-widget-social-icons-remove-item-button');
				await keepControl(remove.first(), [
					{ key: 'Enter', keyCode: 229 },
					{ key: 'Enter', isComposing: true },
					{ key: 'Enter', shiftKey: true },
					{ key: 'Enter', repeat: true },
					{ key: ' ', altKey: true },
					{ key: ' ', handled: true },
				]);
				assert.equal(await inputs.count(), 2);
				await remove.first().press('Enter');
				await submit();
				await check([first]);
				await reopen();
				await remove.first().press('Space');
				assert.equal(
					await modal
						.locator('.jetpack-social-icons-add-button')
						.evaluate((button) => button === document.activeElement),
					true,
				);
				await submit();
				await check([]);
				await save();
				await check([]);
			},
		);

	if (process.env.WP_TEST_BLACK_STUDIO === '1')
		test(
			mode + ' reads Black Studio rich text, HTML, cancellation and editor cleanup',
			{ skip, timeout: 85000 },
			async (t) => {
				const { page, modal, add, read, submit, reopen, save } = await formWorkspace(
					t,
					block,
				);
				const presets = () =>
					page.evaluate(() => ({
						active: (window.wpActiveEditor || '').startsWith(
							'widget-black-studio-tinymce-',
						),
						selector:
							window.tinyMCEPreInit.mceInit['black-studio-tinymce-widget'].selector,
						quicktags: window.tinyMCEPreInit.qtInit['black-studio-tinymce-widget'].id,
						ids: Object.keys(window.QTags.instances).filter(
							(key) =>
								key === 'undefined' ||
								key.startsWith('widget-black-studio-tinymce-'),
						),
						editors: Array.from(window.tinymce.editors)
							.map((editor) => editor.id)
							.filter((key) => key.startsWith('widget-black-studio-tinymce-')),
					}));
				const before = await presets();
				assert.equal(before.active, false);
				assert.deepEqual(before.ids, []);
				assert.deepEqual(before.editors, []);
				await add('WP_Widget_Categories');
				await modal.locator('.sop-legacy-form input[name$="[title]"]').waitFor();
				await control(modal, 'Cancel').click();
				await modal.waitFor({ state: 'hidden' });
				assert.deepEqual(await presets(), before);
				await add('WP_Widget_Black_Studio_TinyMCE');
				const visual = modal.frameLocator('iframe[id$="-text_ifr"]').locator('body');
				const code = modal.locator('textarea[id$="-text"]');
				await code.evaluate((field) => {
					const { jQuery, QTags } = field.ownerDocument.defaultView;
					jQuery(field.ownerDocument).one('widget-updated.quicktags', () => {
						// Core initializes the replacement toolbar on ready, after
						// the provider's update event. The instance must still exist.
						const toolbar = QTags.instances[field.id];
						jQuery(() => {
							window.toolbarAvailable =
								!!toolbar && QTags.instances[field.id] === toolbar;
						});
					});
				});
				// Apply without blurring TinyMCE. A paste or keyboard command
				// can precede both the provider's keyup handler and isDirty().
				await visual.fill('Incoming tide');
				await modal
					.locator('.sop-main-actions .sop-primary')
					.evaluate((button) => button.click());
				await modal.waitFor({ state: 'hidden' });
				assert.deepEqual(await presets(), before);
				assert.equal(await page.evaluate(() => window.toolbarAvailable), true);
				assert.equal((await read()).text, 'Incoming tide');
				await reopen();
				await visual.getByText('Incoming tide', { exact: true }).waitFor();
				await visual.fill('Rock pools');
				await visual.press('End');
				await visual.press('ControlOrMeta+b');
				await page.keyboard.type(' today');
				await submit();
				assert.deepEqual(await presets(), before);
				assert.equal((await read()).text, 'Rock pools<strong> today</strong>');
				assert.equal((await read()).type, 'visual');
				await save(async (preview) => {
					await preview
						.locator('.panel-layout strong')
						.filter({ hasText: 'today' })
						.first()
						.waitFor();
				});
				assert.equal((await read()).text, 'Rock pools<strong> today</strong>');
				await reopen();
				await visual.locator('strong').waitFor();
				assert.equal(await visual.innerText(), 'Rock pools today');
				await modal.locator('.sop-legacy-form input[name$="[title]"]').fill('Tides');
				await submit();
				assert.equal((await read()).title, 'Tides');
				assert.equal((await read()).text, 'Rock pools<strong> today</strong>');
				await reopen();
				await visual.locator('strong').waitFor();
				await visual.fill('Discard this');
				await control(modal, 'Cancel').click();
				await control(modal, 'Discard changes').click();
				await modal.waitFor({ state: 'hidden' });
				assert.deepEqual(await presets(), before);
				await reopen();
				await visual.locator('strong').waitFor();
				await modal.locator('.switch-html').click();
				// WordPress may show an explicit paragraph on a Visual → Code
				// switch depending on the active TinyMCE wpautop setting.
				assert.ok(
					[
						'Rock pools<strong> today</strong>',
						'<p>Rock pools<strong> today</strong></p>',
					].includes(await code.inputValue()),
				);
				const source = 'Tides <em>at dawn</em> [tide id="0"]';
				await code.fill(source);
				await submit();
				assert.deepEqual(await presets(), before);
				assert.equal((await read()).text, source);
				assert.equal((await read()).type, 'html');
				await save();
				await reopen();
				await code.waitFor();
				assert.equal(await code.inputValue(), source);
				await control(modal, 'Cancel').click();
				await modal.waitFor({ state: 'hidden' });
				assert.deepEqual(await presets(), before);
			},
		);
}

for (const block of [false, true]) {
	const mode = block ? 'Gutenberg' : 'Classic';

	if (process.env.WP_TEST_JETPACK_WIDGETS === '1')
		test(
			mode +
				' updates Jetpack sidebar controls in the dialog and preserves their stored display options',
			{ skip, timeout: 120000 },
			async (t) => {
				const { modal, add, read, submit, reopen, save } = await formWorkspace(t, block);
				const form = modal.locator('.sop-legacy-form');
				const option = (name) => form.locator('[name$="[' + name + ']"]');
				const choice = (name, value) =>
					form.locator('[name$="[' + name + ']"][value="' + value + '"]');
				const chrome = (key) =>
					form.locator('input[name$="[chrome][]"][value="' + key + '"]');
				await add('Jetpack_Contact_Info_Widget');
				await option('showmap').check();
				await form.locator('.jp-contact-info-admin-map').first().waitFor();
				await option('showmap').uncheck();
				assert.equal(await form.locator('.jp-contact-info-admin-map:visible').count(), 0);
				await option('phone').fill('555 0100');
				await submit();
				await add('Jetpack_RSS_Links_Widget');
				await option('format').selectOption('text');
				assert.equal(await option('imagesize').isVisible(), false);
				await option('format').selectOption('text-image');
				await option('imagesize').selectOption('large');
				await submit();
				await add('Milestone_Widget');
				await option('event').fill('Summit expedition');
				await choice('type', 'until').check();
				await option('message').fill('Arrived');
				await choice('type', 'since').check();
				assert.equal(await option('message').isVisible(), false);
				await submit();
				await add('Jetpack_EU_Cookie_Law_Widget');
				await choice('policy-url', 'custom').check();
				assert.equal(await form.locator('.notice.default-policy').isVisible(), false);
				await choice('policy-url', 'default').check();
				await form.locator('.notice.default-policy').waitFor();
				await submit();
				const timeline = 'Jetpack_Twitter_Timeline_Widget';
				await add(timeline);
				await option('widget-id').fill('siteorigin');
				await choice('tweet-display', 'fixed').check();
				await option('tweet-limit').fill('8');
				assert.equal(await option('height').isVisible(), false);
				assert.equal(await chrome('noscrollbar').isDisabled(), true);
				await choice('tweet-display', 'dynamic').check();
				await option('height').fill('520');
				assert.equal(await option('tweet-limit').isVisible(), false);
				await chrome('noscrollbar').check();
				await chrome('noheader').check();
				await chrome('nofooter').uncheck();
				await chrome('noborders').uncheck();
				await chrome('transparent').check();
				await submit();
				const facebook = 'WPCOM_Widget_Facebook_LikeBox';
				await add(facebook);
				await option('href').fill('https://www.facebook.com/siteorigin');
				await option('link_title').uncheck();
				await submit();
				const translate = 'Jetpack_Google_Translate_Widget';
				await add(translate);
				await option('title').waitFor();
				const original = await option('title').inputValue();
				assert.ok(original);
				await submit();
				const verify = async () => {
					assert.equal((await read('Jetpack_Contact_Info_Widget')).phone, '555 0100');
					assert.equal((await read('Jetpack_RSS_Links_Widget')).imagesize, 'large');
					assert.equal((await read('Milestone_Widget')).type, 'since');
					assert.equal((await read('Milestone_Widget')).message, 'Arrived');
					assert.equal(
						(await read('Jetpack_EU_Cookie_Law_Widget'))['policy-url'],
						'default',
					);
					assert.deepEqual((await read(timeline)).chrome, [
						'nofooter',
						'noborders',
						'transparent',
					]);
					assert.equal((await read(facebook)).link_title, false);
					assert.equal((await read(translate)).title, false);
				};
				await verify();
				await save();
				await verify();
				await reopen(timeline);
				await option('height').waitFor();
				assert.equal(await option('height').inputValue(), '520');
				assert.equal(await chrome('nofooter').isChecked(), false);
				assert.equal(await chrome('transparent').isChecked(), true);
				await option('title').fill('Island field notes');
				await submit();
				await reopen(translate);
				await option('title').waitFor();
				assert.equal(await option('title').inputValue(), original);
				await option('title').fill('');
				await submit();
				await save();
				assert.equal((await read(translate)).title, '');
				assert.deepEqual((await read(timeline)).chrome, [
					'nofooter',
					'noborders',
					'transparent',
				]);
			},
		);

	if (process.env.WP_TEST_EVENTS_MANAGER === '1')
		test(
			mode +
				' preserves Events Manager calendar checkboxes and event link labels on repeat saves',
			{ skip, timeout: 90000 },
			async (t) => {
				const { modal, add, read, submit, reopen, save } = await formWorkspace(t, block);
				const calendar = 'EM_Widget_Calendar';
				const listing = 'EM_Widget';
				const field = (name) => modal.locator('.sop-legacy-form [name$="[' + name + ']"]');
				await add(calendar);
				await field('calendar_size').selectOption('medium');
				await field('long_events').check();
				await submit();
				assert.ok((await read(calendar)).long_events);
				await add(listing);
				await field('all_events').uncheck();
				await field('all_events_text').waitFor({ state: 'attached' });
				assert.equal(await field('all_events_text').isVisible(), false);
				await field('all_events').check();
				await field('all_events_text').fill('All walks');
				await submit();
				await save(async (preview) => {
					await preview
						.locator('.panel-layout .em-view-custom-data')
						.first()
						.waitFor({ state: 'attached' });
					await preview.locator('.panel-layout .size-fixed').first().waitFor();
				});
				await reopen(calendar);
				await field('long_events').waitFor();
				assert.equal(await field('long_events').isChecked(), true);
				assert.equal(await field('calendar_size').inputValue(), 'medium');
				await field('calendar_size').selectOption('auto');
				await field('long_events').uncheck();
				await submit();
				await reopen(listing);
				await field('all_events_text').waitFor();
				assert.equal(await field('all_events_text').inputValue(), 'All walks');
				await field('all_events').uncheck();
				await submit();
				await save();
				await reopen(calendar);
				await field('long_events').waitFor();
				assert.equal(await field('long_events').isChecked(), false);
				assert.equal(await field('calendar_size').inputValue(), 'auto');
				await control(modal, 'Cancel').click();
				await modal.waitFor({ state: 'hidden' });
				await reopen(listing);
				await field('all_events').waitFor();
				assert.equal(await field('all_events').isChecked(), false);
				assert.equal(await field('all_events_text').isVisible(), false);
				await field('all_events').check();
				assert.equal(await field('all_events_text').inputValue(), 'All walks');
			},
		);
}
