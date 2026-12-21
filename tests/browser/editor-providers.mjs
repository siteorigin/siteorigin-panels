/** Real provider scripts are installed only in the explicitly enabled test sites. */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip, url } from './session.mjs';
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
	return {
		page,
		modal,
		async add(name) {
			await board.locator('.sop-add-widget').first().click();
			await modal.locator('[data-so-widget="' + name + '"]').click();
		},
		async read() {
			const value = block
				? (await getBlocks(page))[0].attributes.panelsData
				: await layout(page);
			return value.widgets[0];
		},
		async submit() {
			await apply(page);
			await modal.waitFor({ state: 'hidden' });
			await card().waitFor();
		},
		async reopen() {
			await card().click();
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
				await modal.locator('select[name$="[icon-size]"]').selectOption('large');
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
				const remove = list.locator('.jetpack-widget-social-icons-remove-item-button');
				await remove.first().click();
				await submit();
				await check([first]);
				await reopen();
				await remove.first().click();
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
