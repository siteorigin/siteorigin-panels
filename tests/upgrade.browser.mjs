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
	textbox,
	apply,
	post,
} from './browser/editor-page.mjs';

const { WP_UPGRADE_BLOCK_DRAFT, WP_UPGRADE_CLASSIC_DRAFT } = process.env;
const compare = (data) =>
	data.widgets.map(({ panels_info, ...widget }) => ({
		class: panels_info.class,
		grid: panels_info.grid,
		cell: panels_info.cell,
		fields: widget,
	}));
for (const [mode, target] of [
	['classic', WP_UPGRADE_CLASSIC_DRAFT],
	['block', WP_UPGRADE_BLOCK_DRAFT],
]) {
	test(
		'Two edits to a converted release page preserve its neighbors in ' + mode,
		{
			skip:
				skip ||
				(!target && 'Provide an opt-in conversion draft with a Widgets Bundle button.'),
			timeout: 85000,
		},
		async (t) => {
			const id = Number(target);
			assert.ok(Number.isSafeInteger(id) && id > 0);
			const page = await session(t);
			const load = async () => {
				let board;
				if (mode === 'block') board = await gutenberg(page, id);
				else {
					await open(page, 'post.php?post=' + id + '&action=edit&siteorigin_panels=1');
					board = classic(page);
				}
				await board.waitFor();
				const edit = board.locator('.sop-preview-edit');
				if (await edit.count()) await edit.click();
				await board.locator('.sop-card-main').first().waitFor();
				const saved = await post(page, id);
				assert.equal(
					saved.status,
					'draft',
					'Only conversion drafts can be edited by this test.',
				);
				assert.ok(saved.title.raw.includes('(conversion draft)'));
				const data =
					mode === 'block'
						? (await getBlocks(page))[0].attributes.panelsData
						: await layout(page);
				return { board, data, saved };
			};
			let current = await load();
			const prior = compare(current.data);
			const index = prior.findIndex(
				(item) => item.class === 'SiteOrigin_Widget_Button_Widget',
			);
			assert.ok(
				index >= 0 && prior.length > 1,
				'Expected a button and at least one other widget.',
			);
			const neighbors = (rows) => rows.filter((item, i) => i !== index);
			for (const label of ['Walk the coast', 'Explore the dunes']) {
				const entry = current.data.widgets[index].panels_info;
				const position =
					current.data.widgets.filter(
						({ panels_info: info }) =>
							info.grid < entry.grid ||
							(info.grid === entry.grid && info.cell < entry.cell),
					).length +
					current.data.widgets
						.slice(0, index)
						.filter(
							({ panels_info: info }) =>
								info.grid === entry.grid && info.cell === entry.cell,
						).length;
				await current.board.locator('.sop-card-main').nth(position).click();
				const text = textbox(page, 'Button Text');
				assert.equal(await text.inputValue(), current.data.widgets[index].text);
				await text.fill(label);
				await apply(page);
				if (mode === 'block') await saveBlock(page);
				else await saveClassic(page);
				current = await load();
				const rows = compare(current.data);
				assert.equal(rows[index].fields.text, label);
				assert.equal(rows[index].fields.url, prior[index].fields.url);
				assert.deepEqual(
					neighbors(rows),
					neighbors(prior),
					'An unrelated widget changed during save.',
				);
				assert.ok(current.saved.content.raw.includes(label));
				assert.ok(
					current.saved.content.raw.includes('class="so-content"'),
					'Portable content was not refreshed.',
				);
			}
		},
	);
}
