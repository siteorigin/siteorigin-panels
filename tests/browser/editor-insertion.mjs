import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip } from './session.mjs';
import { blockName, control, getBlocks, gutenberg } from './editor-page.mjs';

async function start(t) {
	const page = await session(t, { reducedMotion: 'reduce' });
	const board = await gutenberg(page);
	// Older editors can open the pattern chooser after the canvas is ready.
	await page.addLocatorHandler(
		page
			.locator(
				'.components-modal__screen-overlay:has(.block-editor-block-preview__container)',
			)
			.first(),
		() => page.keyboard.press('Escape'),
	);
	const frame = page.locator('iframe[name="editor-canvas"]').first();
	const canvas = (await frame.count()) ? frame.contentFrame() : page;
	const prompt = canvas
		.locator('.siteorigin-panels-add-layout-block')
		.getByRole('button', { name: 'Add SiteOrigin Layout' });
	const action = (name) => control(page, name).first().click();
	return { page, board, canvas, prompt, action };
}

async function shortcut(page) {
	await control(page, 'Options').first().click();
	await page.getByRole('menu').filter({ hasText: 'Keyboard shortcuts' }).first().waitFor();
	// WordPress 7.2 moved PluginMoreMenuItem entries under Panels.
	const panels = page.getByRole('menuitem', { name: 'Panels', exact: true });
	if (await panels.count()) await panels.press('ArrowRight');
	return page
		.locator('[role="menu"]:visible :is(button, [role="menuitem"], [role="menuitemcheckbox"])')
		.filter({ hasText: 'Add SiteOrigin Layout' });
}

test(
	'Quick add is available on a blank post, follows core Undo and never replaces a named paragraph',
	{ skip, timeout: 56000 },
	async (t) => {
		const { page, board, canvas, prompt, action } = await start(t);
		await prompt.waitFor();
		assert.equal(await prompt.count(), 1);
		assert.deepEqual(await getBlocks(page), []);
		assert.equal(
			await page.evaluate(() => wp.data.select('core/editor').isEditedPostDirty()),
			false,
		);
		await prompt.press('Enter');
		await board.waitFor();
		assert.deepEqual(
			(await getBlocks(page)).map((b) => b.name),
			[blockName],
		);
		assert.equal(await prompt.count(), 0);
		await action('Undo');
		await prompt.waitFor();
		assert.deepEqual(await getBlocks(page), []);
		await action('Redo');
		await board.waitFor();
		assert.deepEqual(
			(await getBlocks(page)).map((b) => b.name),
			[blockName],
		);
		await action('Undo');
		await prompt.waitFor();
		const paragraph = canvas
			.locator('[data-type="core/paragraph"],.block-editor-default-block-appender__content')
			.first();
		await paragraph.click();
		await page.waitForFunction(() => wp.data.select('core/block-editor').getBlockCount() === 1);
		await prompt.click();
		await board.waitFor();
		assert.deepEqual(
			(await getBlocks(page)).map((b) => b.name),
			[blockName],
		);
		await action('Undo');
		await prompt.waitFor();
		await page.evaluate(() => {
			const [block] = wp.data.select('core/block-editor').getBlocks();
			wp.data
				.dispatch('core/block-editor')
				.updateBlockAttributes(block.clientId, { anchor: 'moorings' });
		});
		await prompt.waitFor({ state: 'hidden' });
		const add = await shortcut(page);
		await add.press('Enter');
		await board.waitFor();
		const blocks = await getBlocks(page);
		assert.deepEqual(
			blocks.map((b) => b.name),
			['core/paragraph', blockName],
		);
		assert.equal(blocks[0].attributes.anchor, 'moorings');
	},
);

const route = {
	grids: [{ cells: 1, label: 'Cliffs' }],
	grid_cells: [{ grid: 0, weight: 1 }],
	widgets: [
		{
			title: 'Crossing',
			text: 'Dawn ferry',
			panels_info: { class: 'WP_Widget_Text', id: 0, grid: 0, cell: 0 },
		},
		{
			title: 'Tide table',
			text: 'High water',
			panels_info: { class: 'WP_Widget_Text', read_only: true, id: 1, grid: 0, cell: 0 },
		},
		{
			region: { fr: {}, en: { 0: 'Harbour' }, ar: [] },
			panels_info: { class: 'SiteOrigin_Test_Offline_Forecast', id: 2, grid: 0, cell: 0 },
		},
	],
};

test(
	'Quick add inserts at the selected Layout in a Group and respects a change to the Group lock',
	{ skip, timeout: 56000 },
	async (t) => {
		const { page, canvas, action, prompt } = await start(t);
		await prompt.waitFor();
		const { group, layout } = await page.evaluate(
			({ blockName, route }) => {
				const make = wp.blocks.createBlock;
				const p = (content) => make('core/paragraph', { content });
				const block = make(blockName, { panelsData: route });
				// Use core's default layout. The explicit "constrained" type
				// did not exist in WordPress 5.9.
				const group = make('core/group', {}, [p('Inside'), block, p('End')]);
				const dispatch = wp.data.dispatch('core/block-editor');
				dispatch.insertBlocks([p('Outer'), group, p('Below')]);
				dispatch.selectBlock(block.clientId);
				return { group: group.clientId, layout: block.clientId };
			},
			{ blockName, route },
		);
		await canvas.locator(`[data-block="${layout}"]`).waitFor();
		await prompt.waitFor({ state: 'hidden' });
		const [, before] = await getBlocks(page);
		const add = await shortcut(page);
		await add.click();
		const blocks = await getBlocks(page);
		assert.equal(blocks.length, 3);
		assert.deepEqual(
			blocks[1].innerBlocks.map((b) => b.name),
			['core/paragraph', blockName, blockName, 'core/paragraph'],
		);
		assert.equal(
			await page.evaluate(() =>
				wp.data.select('core/block-editor').getSelectedBlockClientId(),
			),
			blocks[1].innerBlocks[2].clientId,
		);
		assert.deepEqual(blocks[1].innerBlocks[1].attributes.panelsData, route);
		await action('Undo');
		assert.deepEqual((await getBlocks(page))[1].innerBlocks, before.innerBlocks);
		await action('Redo');
		assert.deepEqual((await getBlocks(page))[1].innerBlocks, blocks[1].innerBlocks);
		await action('Undo');
		await page.evaluate(
			({ group, layout }) => {
				const dispatch = wp.data.dispatch('core/block-editor');
				dispatch.updateBlockAttributes(group, { templateLock: 'all' });
				dispatch.selectBlock(layout);
			},
			{ group, layout },
		);
		await page.waitForFunction(
			({ group, blockName }) =>
				!wp.data.select('core/block-editor').canInsertBlockType(blockName, group),
			{ group, blockName },
		);
		const locked = await shortcut(page);
		assert.equal(await locked.count(), 0);
		assert.deepEqual((await getBlocks(page))[1].innerBlocks, before.innerBlocks);
	},
);
