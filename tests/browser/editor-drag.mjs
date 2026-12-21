import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip } from './session.mjs';
import { blockName, control, dialog, getBlocks, gutenberg, saveBlock } from './editor-page.mjs';

test(
	'Pointer transfers across visible Gutenberg layouts update both blocks once, preserve Undo and reject a changed target',
	{ skip, timeout: 100000 },
	async (t) => {
		const page = await session(t, { viewport: { width: 1440, height: 1540 } });
		await gutenberg(page);
		const ids = await page.evaluate((name) => {
			const make = (title) =>
				wp.blocks.createBlock(name, {
					builder_id: title,
					panelsData: {
						grids: [{ cells: 1 }],
						grid_cells: [{ grid: 0, weight: 1 }],
						widgets: [
							{
								title,
								text: 'Guide to ' + title,
								panels_info: {
									class: 'WP_Widget_Text',
									widget_id: 'place-' + title,
									id: 0,
									grid: 0,
									cell: 0,
								},
							},
						],
					},
				});
			const source = make('Coast'),
				target = make('Inland');
			wp.data.dispatch('core/editor').editPost({ title: 'Pointer moves between layouts' });
			wp.data
				.dispatch('core/block-editor')
				.resetBlocks([
					source,
					wp.blocks.createBlock('core/paragraph', { content: 'In between' }),
					target,
				]);
			return [source.clientId, target.clientId];
		}, blockName);
		const canvas = (await page.locator('iframe[name="editor-canvas"]').count())
			? page.frameLocator('iframe[name="editor-canvas"]')
			: page;
		const boards = canvas.locator('[data-so-editor="block"]');
		const first = boards.first(),
			second = boards.nth(1);
		async function edit(board) {
			await board.waitFor();
			if (await board.locator('.sop-preview-edit').count())
				await board.locator('.sop-preview-edit').click();
			await board.locator('.sop-grid').waitFor();
		}
		await edit(first);
		await edit(second);
		const titles = async () =>
			(await getBlocks(page))
				.filter((b) => b.name === blockName)
				.map((block) => block.attributes.panelsData.widgets.map((w) => w.title));
		const undo = async () => page.evaluate(() => wp.data.dispatch('core/editor').undo());
		const original = [['Coast'], ['Inland']];
		const widget = first.locator('.sop-card .sop-handle').first();
		const end = second.locator('.sop-add-widget').first();
		const row = first.locator('.so-row-move').first();
		const beginning = second.locator('.sop-row-heading').first();
		const modal = dialog(page);
		async function point(locator) {
			const pos = await locator.boundingBox();
			assert.ok(pos);
			return [pos.x + pos.width / 2, pos.y + pos.height / 2];
		}
		async function hover(source, to) {
			const [x, y] = await point(source);
			const [dx, dy] = await point(to);
			await page.mouse.move(x, y);
			await page.mouse.down();
			await page.mouse.move(dx, dy, { steps: 10 });
			await second.locator('[data-so-insert]').waitFor();
			assert.deepEqual(
				await titles(),
				original,
				'No intermediate layout should lose its dragged item.',
			);
		}
		// A parent can suspend selection while still delegating pointer
		// gestures to this block. Escape must leave the parent in control.
		const allow = (value) =>
			page.evaluate(
				(next) => wp.data.dispatch('core/block-editor').toggleSelection(next),
				value,
			);
		const enabled = () =>
			page.evaluate(() => wp.data.select('core/block-editor').isSelectionEnabled());
		await allow(false);
		await hover(widget, end);
		await page.keyboard.press('Escape');
		await page.mouse.up();
		assert.equal(await enabled(), false);
		await allow(true);
		assert.deepEqual(await titles(), original);
		assert.equal(await modal.count(), 0, 'Escape and release must not open Move.');
		assert.equal(
			await canvas.locator('.sop-drag-ghost,[data-so-moving],[data-so-insert]').count(),
			0,
		);
		await widget.press('Enter');
		await modal.getByRole('heading', { name: 'Move widget' }).waitFor();
		await control(modal, 'Cancel').click();
		await row.click();
		await modal.getByRole('heading', { name: 'Move row' }).waitFor();
		await control(modal, 'Cancel').click();
		await widget.dragTo(end);
		assert.equal(await enabled(), true);
		assert.deepEqual(await titles(), [[], ['Inland', 'Coast']]);
		assert.equal(await modal.count(), 0);
		await undo();
		assert.deepEqual(await titles(), original);
		await row.dragTo(beginning);
		assert.deepEqual(await titles(), [[], ['Coast', 'Inland']]);
		await first.locator('.sop-empty').waitFor();
		await second.locator('.so-row-move').first().dragTo(first.locator('.sop-empty'));
		assert.deepEqual(await titles(), original);
		await hover(widget, end);
		const restrict = (id, value) =>
			page.evaluate(
				({ id, value }) =>
					wp.data
						.dispatch('core/block-editor')
						.updateBlockAttributes(id, { siteoriginPremium: value }),
				{ id, value },
			);
		await restrict(ids[1], { disable_mobile: true });
		await page.mouse.up();
		await first.getByText(/could not be updated together/).waitFor();
		assert.deepEqual(await titles(), original);
		await restrict(ids[0], { disable_logged_out: true });
		await row.dragTo(beginning);
		await control(modal, 'Move anyway').waitFor();
		assert.deepEqual(await titles(), original);
		await control(modal, 'Cancel').click();
		await widget.dragTo(end);
		await control(modal, 'Move anyway').click();
		assert.deepEqual(await titles(), [[], ['Inland', 'Coast']]);
		const id = await saveBlock(page);
		await gutenberg(page, id);
		assert.deepEqual(await titles(), [[], ['Inland', 'Coast']]);
		const [origin, between, destination] = await getBlocks(page);
		assert.equal(origin.attributes.builder_id, 'Coast');
		assert.equal(between.attributes.content, 'In between');
		assert.equal(destination.attributes.builder_id, 'Inland');
		assert.equal(
			destination.attributes.panelsData.widgets[1].panels_info.widget_id,
			'place-Coast',
		);
	},
);
