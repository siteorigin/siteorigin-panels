import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip } from './browser/session.mjs';
import {
	open,
	gutenberg,
	getBlocks,
	classic,
	layout,
	saveClassic,
	saveBlock,
	apply,
	post,
	dialog,
} from './browser/editor-page.mjs';

for (const [mode, key] of [
	['classic', 'WP_LEGACY_CLASSIC_DRAFT'],
	['block', 'WP_LEGACY_BLOCK_DRAFT'],
]) {
	const target = process.env[key];
	test(
		'Editing an original Price Box and Gallery twice preserves the other pre-Bundle widgets in ' +
			mode,
		{
			skip: skip || (!target && 'Provide a disposable old widget draft.'),
			timeout: 110000,
		},
		async (t) => {
			const id = Number(target);
			assert.ok(Number.isSafeInteger(id) && id > 0);
			const page = await session(t);
			page.setDefaultTimeout(14000);
			const load = async () => {
				let board;
				if (mode === 'block') board = await gutenberg(page, id);
				else {
					await open(page, 'post.php?post=' + id + '&action=edit&siteorigin_panels=1');
					board = classic(page);
				}
				await board.waitFor();
				const saved = await post(page, id);
				assert.equal(saved.status, 'draft');
				assert.equal(saved.title.raw, 'Old preset test ' + mode);
				const edit = board.locator('.sop-preview-edit');
				if (await edit.count()) await edit.click();
				const cards = board.locator('.sop-card-main');
				await cards.first().waitFor();
				const blocks = mode === 'block' ? await getBlocks(page) : null;
				if (blocks) assert.equal(blocks[0].isValid, true);
				const data = blocks ? blocks[0].attributes.panelsData : await layout(page);
				assert.equal(await cards.count(), data.widgets.length);
				const items = data.widgets.map(
					({ panels_info, so_sidebar_emulator_id, option_name, ...fields }) => {
						// The classic sidebar emulator assigns its own post-scoped
						// IDs to imported pages on their first edit.
						if (so_sidebar_emulator_id !== undefined) {
							assert.ok(option_name.startsWith('widget_'));
							assert.ok(
								so_sidebar_emulator_id.startsWith(option_name.slice(7) + '-' + id),
							);
						}
						return {
							class: panels_info.class,
							grid: panels_info.grid,
							cell: panels_info.cell,
							fields,
						};
					},
				);
				return { board, cards, items, source: saved.content.raw };
			};
			let view = await load();
			const original = view.items;
			const bundle = process.env.WP_LEGACY_CORE_SIZES !== '1';
			assert.equal(original[0].class, 'SiteOrigin_Panels_Widget_Price_Box');
			assert.equal(original[1].class, 'SiteOrigin_Panels_Widgets_Gallery');
			assert.equal(original[0].fields.plan_reference.path, 'Map & Compass');
			assert.equal(original[0].fields.features, 'Linen\nTea & coffee');
			assert.equal(new Set(original.map((item) => item.class)).size, 10);
			assert.equal(
				new Set(
					original.flatMap((item) =>
						item.fields.origin_style ? [item.class + item.fields.origin_style] : [],
					),
				).size,
				24,
			);
			const field = (name) =>
				dialog(page).locator('[name$="[' + name + ']"]:not([type=hidden])');
			const finish = async () => {
				await apply(page);
				await page.locator('.sop-modal').waitFor({ state: 'hidden' });
			};
			for (const [title, button, features, size, checked] of [
				[
					'Evening walk',
					'simple:orange',
					'simple:purple',
					bundle ? 'sow-blog-grid' : 'large',
					false,
				],
				[
					'Morning walk',
					'simple:turquoise',
					'simple:blue',
					bundle ? 'sow-recent-post' : 'thumbnail',
					true,
				],
			]) {
				const prior = view.items[0].fields;
				await view.cards.nth(0).click();
				assert.equal(
					await field('origin_style_button').inputValue(),
					prior.origin_style_button,
				);
				assert.equal(
					await field('origin_style_list').inputValue(),
					prior.origin_style_list,
				);
				assert.equal(
					await field('button_new_window').isChecked(),
					!!prior.button_new_window,
				);
				await field('title').fill(title);
				await field('button_new_window').setChecked(checked);
				await field('origin_style_button').selectOption(button);
				await field('origin_style_list').selectOption(features);
				await finish();
				await view.cards.nth(1).click();
				assert.equal(await field('size').inputValue(), view.items[1].fields.size);
				await field('size').selectOption(size);
				await finish();
				if (mode === 'block') await saveBlock(page);
				else await saveClassic(page);
				view = await load();
				const [price, gallery, ...neighbors] = view.items;
				assert.deepEqual(price.fields, {
					...original[0].fields,
					title,
					origin_style_button: button,
					origin_style_list: features,
					button_new_window: checked,
				});
				assert.equal(gallery.fields.size, size);
				assert.equal(String(gallery.fields.ids), String(original[1].fields.ids));
				assert.deepEqual(gallery.fields.plan_reference, original[1].fields.plan_reference);
				assert.deepEqual(neighbors, original.slice(2));
				assert.ok(view.source.includes(title));
				assert.ok(view.source.includes('class="so-content"'));
			}
		},
	);
}
