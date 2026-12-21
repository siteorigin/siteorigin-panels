import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip } from './session.mjs';
import {
	apply,
	blockName,
	control,
	dialog,
	getBlocks,
	gutenberg,
	insert,
	saveBlock,
	textbox,
	title,
} from './editor-page.mjs';

const editing = (page) =>
	page.evaluate(() => {
		const editor = wp.data.select('core/block-editor');
		return {
			selected: editor.getSelectedBlockClientId(),
			enabled: editor.isSelectionEnabled(),
		};
	});

const region = async (page) =>
	(await page.locator('iframe[name="editor-canvas"]').count())
		? page.frameLocator('iframe[name="editor-canvas"]')
		: page;

async function edit(root) {
	await root.waitFor();
	const button = root.locator('.sop-preview-edit');
	if (await button.count()) await button.click();
	await root.locator('.sop-toolbar').waitFor();
}

test(
	'Locked Groups and Layouts show passive previews while placement locks still allow edits',
	{ skip, timeout: 76000 },
	async (t) => {
		const page = await session(t);
		await gutenberg(page);
		const { ids, templateLock } = await page.evaluate(
			({ blockName, title }) => {
				wp.data.dispatch('core/editor').editPost({ title });
				const create = wp.blocks.createBlock;
				const layout = (title, lock) =>
					create(blockName, {
						lock,
						panelsData: {
							grids: [{ cells: 1 }],
							grid_cells: [{ grid: 0, weight: 1 }],
							widgets: [
								{
									title,
									text: 'Near the entrance',
									panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0 },
								},
							],
						},
					});
				const direct = layout('Piers', { edit: true });
				const grouped = layout('Ramp');
				const template = layout('Footpath');
				const fixed = layout('Beach', { move: true, remove: true });
				// WordPress 5.9 accepts only all/insert/false. In 6.6 a Group
				// without a layout uses that same deprecated schema on reload.
				const supports = wp.blocks.getBlockType('core/group').attributes.templateLock.enum;
				const templateLock = supports.includes('contentOnly') ? 'contentOnly' : 'all';
				const options =
					templateLock === 'contentOnly'
						? { templateLock, layout: { type: 'constrained' } }
						: { templateLock, lock: { edit: true } };
				wp.data
					.dispatch('core/block-editor')
					.insertBlocks([
						direct,
						create('core/group', { lock: { edit: true } }, [grouped]),
						create('core/group', options, [template]),
						create('core/group', { templateLock: 'all' }, [fixed]),
					]);
				return {
					ids: [direct, grouped, template, fixed].map((b) => b.clientId),
					templateLock,
				};
			},
			{ blockName, title },
		);
		const canvas = await region(page);
		const root = (id) => canvas.locator('[data-so-layout-owner="' + id + '"]');
		for (const [index, label] of ['Piers', 'Ramp', 'Footpath'].entries()) {
			const block = root(ids[index]);
			const preview = block.frameLocator('iframe.sop-frame');
			await preview.getByText(label, { exact: true }).waitFor();
			assert.equal(await preview.locator('[data-so-edit]').count(), 0);
			assert.equal(await block.locator('.sop-preview-edit,.sop-toolbar').count(), 0);
		}
		const open = root(ids[3]);
		await edit(open);
		await control(open, 'Add row').first().waitFor();
		await open.locator('.sop-card-main').click();
		await control(dialog(page), 'Styles').waitFor();
		await textbox(page, 'Title').fill('Boardwalk');
		await apply(page);
		await open.getByText('Boardwalk', { exact: true }).waitFor();
		assert.equal((await editing(page)).selected, ids[3]);
		const id = await saveBlock(page);
		const board = await gutenberg(page, id);
		await board.waitFor();
		const blocks = (await getBlocks(page)).filter((b) =>
			[blockName, 'core/group'].includes(b.name),
		);
		const layouts = blocks.map((b) => (b.name === blockName ? b : b.innerBlocks[0]));
		assert.deepEqual(
			layouts.map((b) => b.attributes.panelsData.widgets[0].title),
			['Piers', 'Ramp', 'Footpath', 'Boardwalk'],
		);
		assert.equal(layouts[0].attributes.lock.edit, true);
		assert.equal(blocks[1].attributes.lock.edit, true);
		assert.equal(blocks[2].attributes.templateLock, templateLock);
		assert.deepEqual(layouts[3].attributes.lock, { move: true, remove: true });
	},
);

test(
	'Gutenberg editing modes constrain nested fields, cancel stale commands and release the host lock',
	{ skip, timeout: 65000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		const document = (widget, name) => ({
			grids: [{ cells: 1, label: name, style: { background: '#2d5251' } }],
			grid_cells: [{ grid: 0, weight: 1 }],
			widgets: [widget],
		});
		const info = (name) => ({
			class: name,
			grid: 0,
			cell: 0,
			style: { padding: '4px' },
			label: 'My settings',
		});
		const nested = document(
			{
				title: 'Quiet harbour',
				text: 'Walk down to the shore.',
				panels_info: info('WP_Widget_Text'),
			},
			'Inner row',
		);
		const original = document(
			{
				panels_data: nested,
				panels_info: info('SiteOrigin_Panels_Widgets_Layout'),
			},
			'Outer row',
		);
		await insert(page, { panelsData: original });
		const [block] = (await getBlocks(page)).filter((b) => b.name === blockName);
		const setMode = async (mode) =>
			page.evaluate(
				({ id, mode }) => {
					const actions = wp.data.dispatch('core/block-editor');
					if (!actions.setBlockEditingMode) {
						if (mode !== 'contentOnly')
							actions.updateBlockAttributes(id, {
								lock: { edit: mode === 'disabled' },
							});
						return false;
					}
					actions.setBlockEditingMode(id, mode);
					return true;
				},
				{ id: block.clientId, mode },
			);
		const contentOnly = await setMode('contentOnly');
		await edit(board);
		if (contentOnly) {
			assert.equal(await control(board, 'Add row').count(), 0);
			assert.equal(await control(board, 'Add widget').count(), 0);
		}
		await board.locator('.sop-card-main').click();
		const outer = dialog(page);
		const field = outer.locator('[data-so-editor="field"]').first();
		await field.waitFor();
		assert.equal(await control(outer, 'Styles').count(), contentOnly ? 0 : 1);
		if (contentOnly) {
			assert.equal(await control(field, 'Add row').count(), 0);
			assert.equal(await control(field, 'Add widget').count(), 0);
		}
		await field.locator('.sop-card-main').click();
		await textbox(page, 'Title').fill('Driftwood');
		assert.equal(await control(dialog(page), 'Styles').count(), contentOnly ? 0 : 1);
		await apply(page);
		await field.getByText('Driftwood', { exact: true }).waitFor();
		await apply(page);
		await dialog(page).waitFor({ state: 'hidden' });
		const value = async () =>
			(await getBlocks(page)).find((b) => b.clientId === block.clientId).attributes
				.panelsData;
		const edited = await value();
		const inner = edited.widgets[0].panels_data;
		assert.equal(inner.widgets[0].title, 'Driftwood');
		for (const [expected, actual] of [
			[original, edited],
			[nested, inner],
		]) {
			assert.deepEqual(actual.grids, expected.grids);
			assert.deepEqual(actual.grid_cells, expected.grid_cells);
			assert.equal(actual.widgets.length, 1);
			assert.equal(actual.widgets[0].panels_info.label, 'My settings');
			assert.deepEqual(actual.widgets[0].panels_info.style, { padding: '4px' });
		}
		await setMode('default');
		await control(board, 'Add row').first().click();
		await textbox(page, 'Row label').fill('Never applied');
		await setMode('disabled');
		await dialog(page).waitFor({ state: 'hidden' });
		await board.frameLocator('.sop-frame').getByText('Driftwood', { exact: true }).waitFor();
		assert.equal(await board.locator('.sop-preview-edit,.sop-toolbar').count(), 0);
		assert.deepEqual(await value(), edited);
		await setMode('default');
		await control(board, 'Add row').first().waitFor();
		assert.deepEqual(await value(), edited);
	},
);

test(
	'Live editing preserves a Gutenberg selection pause established by a parent',
	{ skip, timeout: 45000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		await insert(page);
		await control(board, 'One column').click();
		const { selected } = await editing(page);
		assert.ok(selected);
		for (const enabled of [true, false]) {
			await page.evaluate(
				(value) => wp.data.dispatch('core/block-editor').toggleSelection(value),
				enabled,
			);
			await control(board, 'Live editor').click();
			const modal = dialog(page);
			await control(modal, 'Toggle editing panel').waitFor();
			assert.deepEqual(await editing(page), { selected, enabled: false });
			await control(modal, 'Close').last().click();
			await modal.waitFor({ state: 'hidden' });
			assert.deepEqual(await editing(page), { selected, enabled });
		}
	},
);
