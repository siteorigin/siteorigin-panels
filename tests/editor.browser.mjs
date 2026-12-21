/**
 * Browser tests write only to new draft pages in an explicitly opted-in site.
 * Run on the English WordPress editor with the default Page Builder settings.
 */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readFile } from 'node:fs/promises';
import { session, skip, url } from './browser/session.mjs';
import {
	blockName,
	title,
	control,
	dialog,
	textbox,
	apply,
	form,
	layout,
	classic,
	open,
	draft,
	saveClassic,
	addText,
	menu,
	gutenberg,
	getBlocks,
	post,
	insert,
	saveBlock,
} from './browser/editor-page.mjs';

test(
	'Classic, live editor, Layout block, native blocks and undo preserve a real page',
	{ skip, timeout: 100000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await control(board, 'Two columns').click();
		assert.equal(await form(page).isEnabled(), true);
		await addText(page, board, 'Wind & rain', 'A walk by the water.');
		await board.locator('.sop-add-widget').last().click();
		await dialog(page).locator('[data-so-widget="WP_Widget_Categories"]').click();
		await textbox(page, 'Title:').fill('More stories');
		await apply(page);
		await control(board, 'Live editor').click();
		const frame = page.frameLocator('iframe.sop-frame');
		await frame.getByText('Wind & rain').waitFor();
		await control(dialog(page), 'Mobile').click();
		assert.equal(
			await page.locator('iframe.sop-frame').evaluate((el) => el.style.width),
			'390px',
		);
		await frame.locator('[data-so-edit="0"]').click();
		await textbox(page, 'Title').fill('Wind & sunshine');
		await apply(page);
		await frame.getByText('Wind & sunshine').waitFor();
		await control(dialog(page), 'Close').last().click();

		const postId = await saveClassic(page);
		await board.waitFor();
		assert.equal(await form(page).isDisabled(), true);
		const data = await layout(page);
		assert.deepEqual(
			data.widgets.map((w) => w.title),
			['Wind & sunshine', 'More stories'],
		);
		assert.equal(data.widgets[1].panels_info.class, 'WP_Widget_Categories');
		const saved = await post(page, postId);
		assert.equal(saved.status, 'draft');
		assert.match(saved.content.raw, /A walk by the water/);
		assert.match(saved.content.rendered, /Wind &amp; sunshine/);

		await menu(board, 'More layout actions', 'Convert to Layout block');
		await apply(page);
		assert.equal(await page.locator('[name="so_panels_intent"]').inputValue(), 'block');
		await saveClassic(page);
		const block = await gutenberg(page, postId);
		await block.waitFor();
		const converted = (await getBlocks(page))[0];
		assert.equal(converted.name, blockName);
		assert.equal(converted.isValid, true);
		assert.match(converted.attributes.soFallback, /A walk by the water/);
		assert.deepEqual(
			converted.attributes.panelsData.widgets.map((w) => w.title),
			data.widgets.map((w) => w.title),
		);
		if (await block.locator('.sop-preview-edit').count())
			await block.locator('.sop-preview-edit').click();
		await block.locator('.sop-card-main').first().click();
		await textbox(page, 'Title').fill('The tide turns');
		await apply(page);
		await saveBlock(page);
		await gutenberg(page, postId);
		await block.waitFor();
		const updated = (await getBlocks(page))[0];
		assert.equal(updated.isValid, true);
		assert.match(updated.attributes.soFallback, /The tide turns/);
		assert.doesNotMatch(updated.attributes.soFallback, /Wind &amp; sunshine/);
		if (await block.locator('.sop-preview-edit').count())
			await block.locator('.sop-preview-edit').click();
		await menu(block, 'More layout actions', 'Convert to WordPress blocks');
		await apply(page);
		const group = (await getBlocks(page))[0];
		assert.equal(group.name, 'core/group');
		assert.equal(group.innerBlocks[0].name, 'core/columns');
		const columns = group.innerBlocks[0].innerBlocks;
		assert.deepEqual(
			columns.map((c) => c.name),
			['core/column', 'core/column'],
		);
		assert.deepEqual(
			columns[0].innerBlocks.map((b) => b.name),
			['core/heading', 'core/paragraph'],
		);
		assert.equal(
			columns[1].innerBlocks[0].name,
			blockName,
			'A dynamic PHP widget keeps its original editor',
		);
		await page.evaluate(() => wp.data.dispatch('core/editor').undo());
		assert.deepEqual(
			(await getBlocks(page))[0].attributes.panelsData,
			updated.attributes.panelsData,
		);
	},
);

test(
	'New and legacy Gutenberg blocks load, save and refresh portable content',
	{ skip, timeout: 80000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		await insert(page);
		await control(board, 'One column').click();
		await addText(page, board, 'Café', 'This is the first edition.');
		const id = await saveBlock(page);
		const raw = (await post(page, id)).content.raw;
		assert.match(raw, /<!-- wp:siteorigin-panels\/layout-block/);
		assert.match(
			raw,
			/This is the first edition\.[^]*<!-- \/wp:siteorigin-panels\/layout-block -->/,
		);
		await gutenberg(page, id);
		await board.waitFor();
		const block = (await getBlocks(page))[0];
		assert.equal(block.isValid, true);
		assert.equal(block.attributes.panelsData.widgets[0].title, 'Café');
		const valid = await page.evaluate((attrs) => {
			const legacy = wp.blocks.serialize([
				wp.blocks.createBlock('siteorigin-panels/layout-block', {
					panelsData: attrs.panelsData,
					contentPreview: '<h3>Legacy preview</h3>',
				}),
			]);
			const parsed = wp.blocks.parse(legacy);
			return {
				valid: parsed[0].isValid,
				raw: legacy,
				title: parsed[0].attributes.panelsData.widgets[0].title,
			};
		}, block.attributes);
		assert.match(valid.raw, /\/-->$/);
		assert.equal(valid.valid, true);
		assert.equal(valid.title, 'Café');
	},
);

test(
	'Row styles, pointer and keyboard moves, history and file exchange preserve content',
	{ skip, timeout: 80000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await control(board, 'Add row').first().click();
		await textbox(page, 'Row label').fill('Introduction');
		await control(dialog(page), 'Row styles').click();
		await dialog(page).getByRole('searchbox').fill('Background color');
		await textbox(page, 'Background color').fill('#e5eef4');
		await apply(page);
		const read = () => layout(page);
		assert.equal((await read()).grids[0].style.background, '#e5eef4');
		const divider = board.getByRole('separator');
		await divider.press('Shift+ArrowRight');
		assert.ok(Math.abs((await read()).grid_cells[0].weight - 0.55) < 1e-7);
		await control(board, 'Undo').click();
		assert.equal((await read()).grid_cells[0].weight, 0.5);
		await control(board, 'Redo').click();
		assert.equal((await read()).grid_cells[0].weight, 0.55);
		await addText(page, board, 'First', 'Move me.');
		await addText(page, board, 'Second', 'Keep me.');
		const handle = board.locator('.sop-card .sop-handle').last();
		await handle.press('ArrowUp');
		assert.deepEqual(
			(await read()).widgets.map((w) => w.title),
			['Second', 'First'],
		);
		const source = board.locator('.sop-card .sop-handle').first();
		const target = board.locator('.sop-column').last();
		await source.dragTo(target);
		assert.deepEqual(
			(await read()).widgets.map((w) => [w.title, w.panels_info.cell]),
			[
				['First', 0],
				['Second', 1],
			],
		);
		assert.equal(
			await page.locator('.sop-modal').count(),
			0,
			'Release after drag must not open the move dialog',
		);
		await board.locator('.sop-card .sop-handle').first().press('Enter');
		await dialog(page).getByRole('combobox', { name: 'Destination' }).selectOption('1');
		await apply(page);
		assert.deepEqual(
			(await read()).widgets.map((w) => [w.title, w.panels_info.cell]),
			[
				['Second', 1],
				['First', 1],
			],
		);
		await menu(board, 'Introduction actions', 'Duplicate row');
		assert.equal((await read()).widgets.length, 4);
		await control(board, 'Undo').click();
		const before = await read();
		const downloaded = page.waitForEvent('download');
		await menu(board, 'More layout actions', 'Export layout');
		const download = await downloaded;
		const contents = await readFile(await download.path());
		assert.deepEqual(JSON.parse(contents.toString('utf8')), before);
		await menu(board, 'More layout actions', 'Layouts and import');
		await control(dialog(page), 'Import file').click();
		const input = dialog(page).locator('input[type="file"]');
		const load = (buffer) =>
			input.setInputFiles({ name: 'layout.json', mimeType: 'application/json', buffer });
		await load(Buffer.from('incomplete file'));
		await dialog(page).getByRole('alert').waitFor();
		assert.deepEqual(await read(), before);
		await load(contents);
		await control(dialog(page), 'Replace').click();
		assert.equal(await control(dialog(page), 'Replace layout').isDisabled(), true);
		await control(dialog(page), 'Insert after').click();
		await apply(page);
		const imported = await read();
		assert.equal(imported.widgets.length, 4);
		assert.equal(new Set(imported.widgets.map((w) => w.panels_info.widget_id)).size, 4);
		await control(board, 'History').click();
		await dialog(page).getByText('Original', { exact: true }).click();
		await apply(page);
		assert.equal((await read()).grids.length, 0);
		await control(board, 'Undo').click();
		assert.deepEqual(await read(), imported);
	},
);

test(
	'Nested layouts and extension fields work on a phone and survive a page reload',
	{ skip, timeout: 80000 },
	async (t) => {
		const page = await session(t, { viewport: { width: 390, height: 844 } });
		const board = await draft(page);
		const fits = (el) => el.evaluate((node) => node.scrollWidth <= node.clientWidth + 1);
		assert.equal(await fits(board), true);
		await control(board, 'One column').click();
		await board.locator('.sop-add-widget').click();
		await dialog(page).locator('[data-so-widget="SiteOrigin_Panels_Widgets_Layout"]').click();
		const nested = dialog(page).locator('[data-so-editor="field"]').first();
		await control(nested, 'One column').click();
		await addText(page, nested, 'Inside', 'A small nested page.');
		assert.equal(await fits(nested), true);
		await apply(page);
		const inner = (await layout(page)).widgets[0].panels_data;
		assert.equal(inner.widgets[0].title, 'Inside');
		const widgets = await page.evaluate(() =>
			Object.keys(window.SiteOriginPanelsConfig?.widgets || {}),
		);
		const withBundle = widgets.includes('SiteOrigin_Widget_Button_Widget');
		if (withBundle) {
			await board.locator('.sop-add-widget').click();
			await dialog(page)
				.locator('[data-so-widget="SiteOrigin_Widget_Button_Widget"]')
				.click();
			await textbox(page, 'Button Text').fill('See all stories');
			await textbox(page, 'Destination URL').fill('/stories/');
			await apply(page);
			const button = (await layout(page)).widgets[1];
			assert.equal(button.text, 'See all stories');
			assert.equal(button.url, '/stories/');
		}
		const id = await saveClassic(page);
		await board.waitFor();
		assert.equal(await board.locator('.sop-card').count(), withBundle ? 2 : 1);
		await board.locator('.sop-card-main').first().click();
		await nested.getByText('Inside', { exact: true }).waitFor();
		const saved = await post(page, id);
		assert.match(saved.content.raw, /A small nested page/);
		if (withBundle) assert.match(saved.content.raw, /See all stories/);
	},
);

test(
	'WordPress serializes mixed native blocks with their text and custom HTML intact',
	{ skip, timeout: 65000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		const result = await page.evaluate((name) => {
			const { createBlock, parse, serialize, switchToBlockType } = wp.blocks;
			const api = window.SiteOriginPanels;
			const original = '<aside class="reading-note">Bring a warm coat.</aside>';
			const customHTML = parse('<!-- wp:html -->\n' + original + '\n<!-- /wp:html -->')[0];
			const paragraph = createBlock('core/paragraph', {
				content: 'Ordinary <strong>text</strong>.',
			});
			const first = createBlock('core/column', { width: '35%', verticalAlignment: 'top' }, [
				customHTML,
			]);
			const second = createBlock('core/column', { width: '65%' }, [paragraph]);
			const row = createBlock(
				'core/columns',
				{ metadata: { name: 'Section' }, isStackedOnMobile: false },
				[first, second],
			);
			const group = createBlock('core/group', { align: 'wide', anchor: 'stories' }, [row]);
			const fromGroup = switchToBlockType([group], name)[0];
			const fromCustom = switchToBlockType([customHTML], name)[0];
			const page = api.read(fromGroup.attributes.panelsData);
			const out = api.asGroup(page, fromGroup.attributes);
			const serialized = serialize([out]);
			const flatten = (items) =>
				items.flatMap((item) => [item, ...flatten(item.innerBlocks)]);
			const valid = flatten(parse(serialized)).every((block) => block.isValid);
			const widgets = [
				{
					title: 'Summer & autumn',
					text: 'Wind <em>and</em> sun.',
					panels_info: { class: 'WP_Widget_Text', id: 0, grid: 0, cell: 0 },
				},
				{
					content: original,
					panels_info: { class: 'WP_Widget_Custom_HTML', id: 1, grid: 0, cell: 1 },
				},
				{
					text: 'See all stories',
					url: '/stories/',
					panels_info: {
						class: 'SiteOrigin_Widget_Button_Widget',
						id: 2,
						grid: 0,
						cell: 1,
					},
				},
				{
					opaque: { value: 12 },
					panels_info: { class: 'Unavailable_Example', id: 3, grid: 0, cell: 1 },
				},
				{
					text: 'Plain AMP content',
					panels_info: { class: 'AMP_Widget_Text', id: 4, grid: 0, cell: 1 },
				},
				{
					text: 'A field needs its widget.',
					acf: { field_so_markers: ['0', 'blue'] },
					panels_info: { class: 'WP_Widget_Text', id: 5, grid: 0, cell: 1 },
				},
				{
					content: '<p>Translated</p>',
					languages: { de: 'Übersetzt' },
					panels_info: { class: 'WP_Widget_Custom_HTML', id: 6, grid: 0, cell: 1 },
				},
			];
			const converted = api.asGroup(
				api.read({ ...fromGroup.attributes.panelsData, widgets }),
				fromGroup.attributes,
			);
			const html = serialize([converted]);
			const convertedBlocks = flatten(parse(html));
			return {
				original,
				serialized,
				valid,
				html,
				validAfterConversion: convertedBlocks.every((block) => block.isValid),
				names: convertedBlocks.map((block) => block.name),
				// Earlier versions of core/columns have no metadata support.
				sourceLabel: row.attributes.metadata?.name,
				fromGroup: fromGroup.attributes,
				fromCustom: fromCustom.attributes.panelsData.widgets[0].content,
				unknown: convertedBlocks.find((block) => block.name === name)?.attributes.panelsData
					.widgets[0].opaque,
				recovered: api.fromBlocks(parse(html)).attributes.panelsData.widgets.slice(-2),
			};
		}, blockName);
		assert.equal(result.valid, true);
		assert.equal(result.validAfterConversion, true);
		assert.ok(result.serialized.includes(result.original));
		assert.ok(result.fromCustom.includes(result.original));
		assert.ok(result.html.includes(result.original));
		assert.match(result.html, /Wind <em>and<\/em> sun/);
		assert.match(result.html, /Summer &amp; autumn/);
		assert.match(result.html, /href="\/stories\/"/);
		assert.match(result.html, /<p>Plain AMP content<\/p>/);
		assert.deepEqual(result.unknown, { value: 12 });
		assert.deepEqual(result.recovered[0].acf, { field_so_markers: ['0', 'blue'] });
		assert.deepEqual(result.recovered[1].languages, { de: 'Übersetzt' });
		assert.deepEqual(result.names, [
			'core/group',
			'core/columns',
			'core/column',
			'core/heading',
			'core/paragraph',
			'core/column',
			'core/html',
			'core/buttons',
			'core/button',
			blockName,
			'core/paragraph',
			blockName,
			blockName,
		]);
		const { panelsData } = result.fromGroup;
		assert.equal(result.fromGroup.anchor, 'stories');
		assert.equal(result.fromGroup.align, 'wide');
		assert.equal(panelsData.grids[0].label, result.sourceLabel);
		assert.equal(panelsData.grids[0].style.collapse_behaviour, 'no_collapse');
		assert.deepEqual(
			panelsData.grid_cells.map((cell) => cell.weight),
			[0.35, 0.65],
		);
		await insert(page, result.fromGroup);
		await board.waitFor();
		const id = await saveBlock(page);
		await gutenberg(page, id);
		await board.waitFor();
		const saved = (await getBlocks(page))[0];
		assert.equal(saved.isValid, true);
		assert.ok(saved.attributes.panelsData.widgets[0].content.includes(result.original));
		assert.match(saved.attributes.soFallback, /Bring a warm coat/);
	},
);

test(
	'Starter layouts, extension picks and local clipboard use the same review step',
	{ skip, timeout: 65000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await page.evaluate(() => {
			wp.hooks.addFilter(
				'siteorigin.panels.libraryActions',
				'editor-test/example',
				(previous, { layout, onImport }) =>
					wp.element.createElement(
						'button',
						{ type: 'button', onClick: () => onImport(layout) },
						'Review a copy',
					),
			);
		});
		await menu(board, 'More layout actions', 'Layouts and import');
		await dialog(page).getByRole('searchbox').fill('services');
		assert.equal(await dialog(page).locator('.sop-starter').count(), 1);
		await dialog(page).locator('.sop-starter').click();
		await dialog(page)
			.frameLocator('.sop-frame')
			.getByText('Make room for the outdoors')
			.waitFor();
		assert.equal(await form(page).isDisabled(), true);
		await apply(page);
		const data = await layout(page);
		const count = data.widgets.length;
		assert.ok(count > 1);
		await menu(board, 'More layout actions', 'Layouts and import');
		await control(dialog(page), 'Review a copy').click();
		await apply(page);
		assert.equal((await layout(page)).widgets.length, count * 2);
		await control(board, 'Undo').click();
		assert.deepEqual(await layout(page), data);
		await menu(board, 'More layout actions', 'Copy layout');
		await menu(board, 'More layout actions', 'Paste');
		await control(dialog(page), 'Use the last item copied in this editor').click();
		await apply(page);
		const combined = await layout(page);
		assert.equal(combined.widgets.length, count * 2);
		assert.equal(new Set(combined.widgets.map((w) => w.panels_info.widget_id)).size, count * 2);
	},
);

test(
	'A malformed classic value stays untouched and leaves the content editor available',
	{ skip, timeout: 45000 },
	async (t) => {
		const page = await session(t);
		await draft(page);
		const raw = JSON.stringify({
			grids: [{ cells: 1 }],
			grid_cells: [{ grid: 0 }],
			widgets: [
				{
					text: 'Keep this record',
					panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0 },
				},
				{
					text: 'Unknown address',
					panels_info: { class: 'WP_Widget_Text', grid: 7, cell: 0 },
				},
			],
		});
		await page.evaluate((source) => {
			const host = document.querySelector('[data-so-post]');
			const input = host.querySelector('textarea');
			window.SiteOriginPanels.get(host).remove();
			input.value = source;
			window.SiteOriginPanels.mount(host, { live: true });
		}, raw);
		await page.locator('[data-so-post] .so-panels-load-failed-notice').waitFor();
		assert.equal(await form(page).inputValue(), raw);
		assert.equal(await form(page).isDisabled(), true);
		assert.equal(await page.locator('#postdivrich').evaluate((el) => el.hidden), false);
		assert.equal(await page.locator('.sop-modal').count(), 0);
		assert.equal(await page.locator('[data-so-post] .sop-toolbar').count(), 0);
		const downloaded = page.waitForEvent('download');
		await control(page, 'Download original data').click();
		assert.equal(await readFile(await (await downloaded).path(), 'utf8'), raw);
	},
);

test(
	'Legacy pane fields open exactly once and preserve siblings, empty sentinels and invalid layouts',
	{ skip, timeout: 60000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		const original = {
			grids: [{ cells: 1 }],
			grid_cells: [{ grid: 0, weight: 1 }],
			widgets: [
				{
					text: 'Kept',
					title: 'Original title',
					panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0 },
				},
			],
		};
		const invalid = {
			...original,
			widgets: [
				...original.widgets,
				{ panels_info: { class: 'WP_Widget_Text', grid: 8, cell: 0 } },
			],
		};
		const prefix = 'widget-legacy-pane[3]';
		// Simulate a third-party widget's public field contract. Its original
		// code is not needed or executed by the test.
		const panes = [original, '', invalid]
			.map(
				(value, i) =>
					'<section class="siteorigin-page-builder-widget" data-type="layout_widget">' +
					'<input type="hidden" class="panels-data" data-panels-filter="json_parse" name="' +
					prefix +
					'[panes][' +
					i +
					'][panels_data]" value="' +
					JSON.stringify(value).replaceAll('"', '&quot;') +
					'"></section>',
			)
			.join('');
		await page.route(/siteorigin-panels\/v3\/form\b/, (route) =>
			route.fulfill({ json: { html: panes, prefix } }),
		);
		await page.route(/siteorigin-panels\/v3\/widget\b/, (route) =>
			route.fulfill({ json: { instance: route.request().postDataJSON().instance } }),
		);
		await control(board, 'One column').click();
		await board.locator('.sop-add-widget').click();
		await dialog(page).locator('[data-so-widget="WP_Widget_Categories"]').click();
		const roots = page.locator('.sop-legacy-form .siteorigin-page-builder-widget');
		await roots.nth(2).locator('.so-panels-load-failed-notice').waitFor();
		const bad = roots.nth(2).locator('input.panels-data');
		assert.equal(await bad.isDisabled(), true);
		assert.deepEqual(
			await bad.evaluate((el) => {
				const model = window.jQuery(el).data('builder').model;
				return [model.loadFailed, model.getPanelsData()];
			}),
			[true, null],
		);
		await page.evaluate(
			() =>
				window
					.jQuery('.siteorigin-page-builder-widget')
					.soPanelsSetupBuilderWidget()
					.soPanelsSetupBuilderWidget().length,
		);
		assert.equal(await roots.locator('[data-so-root]').count(), 3);
		await roots.first().getByText('Original title').waitFor();
		const empty = roots.nth(1);
		await control(empty, 'One column').click();
		await addText(page, empty, 'In the new pane', 'Visible alongside the existing content.');
		await empty.getByText('In the new pane').waitFor();
		assert.equal(
			await page.locator('.sop-modal').count(),
			1,
			'Child modal did not dismiss its parent',
		);
		await apply(page);
		await board.locator('.sop-card-main').waitFor();
		const saved = (await layout(page)).widgets[0].panes;
		assert.deepEqual(saved[0].panels_data, original);
		assert.equal(saved[1].panels_data.widgets[0].title, 'In the new pane');
		assert.deepEqual(saved[2].panels_data, invalid);
	},
);

test(
	'History restores the exact first snapshot without publishing a partial drag',
	{ skip, timeout: 55000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await control(board, 'Two columns').click();
		await addText(page, board, 'One', 'In the first cell.');
		await saveClassic(page);
		await board.waitFor();
		const initial = await layout(page);
		await page.evaluate(() => {
			window.builderChanges = [];
			const host = document.querySelector('[data-so-post]');
			const view = window.SiteOriginPanels.get(host);
			const borrowed = view.getData();
			borrowed.widgets[0].title = 'External scratch value';
			borrowed.grids[0].style = { color: 'violet' };
			view.on('content_change', (layout) => {
				window.builderChanges.push(view.model.getPanelsData().widgets[0].panels_info.cell);
				layout.widgets[0].panels_info.cell = 15;
				layout.widgets[0].title = 'Edited by a listener';
			});
			wp.hooks.addAction('siteorigin.panels.changed', 'siteorigin-test/history', (data) => {
				data.widgets[0].text = 'Third-party display label';
			});
		});
		const snapshot = () => page.evaluate(() => window.soPanelsBuilderView.getData());
		assert.deepEqual(await snapshot(), initial);
		await board
			.locator('.sop-card .sop-handle')
			.first()
			.dragTo(board.locator('.sop-column').last());
		assert.deepEqual(await page.evaluate(() => window.builderChanges), [1]);
		assert.equal((await layout(page)).widgets[0].panels_info.cell, 1);
		assert.deepEqual(await snapshot(), await layout(page));
		await control(board, 'History').click();
		await dialog(page).getByText('Original', { exact: true }).click();
		await apply(page);
		assert.deepEqual(await layout(page), initial);
		assert.deepEqual(await snapshot(), initial);
		await page.evaluate(() => {
			const view = window.soPanelsBuilderView;
			const updated = view.getData();
			updated.widgets[0].title = 'Deliberate command';
			view.setData(updated);
			updated.widgets[0].title = 'Later edit outside the builder';
		});
		assert.equal((await snapshot()).widgets[0].title, 'Deliberate command');
		await control(board, 'Undo').click();
		assert.deepEqual(await snapshot(), initial);
	},
);

test(
	'Context menus stay on screen and send confirmed actions to the active Gutenberg widget',
	{ skip, timeout: 65000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		await insert(page);
		await control(board, 'Two columns').click();
		await addText(page, board, 'Clouds', 'Late in the afternoon.');
		await page.evaluate(() => {
			window.SiteOriginPanelsConfig.contextualActions = {
				widget: { tag: { title: 'Tag this widget', priority: 1, confirm: true } },
			};
			window.contextActions = [];
			window.SiteOriginPanels.events.on(
				'contextual_menu_action',
				({ context, model, action }) => {
					window.contextActions.push([context, model.get('class'), action]);
					if (action === 'tag') model.set('label', 'Tagged widget');
				},
			);
		});
		const card = board.locator('.sop-card-main').first();
		const popup = page.locator('.sop-menu-host [role="menu"]');
		await card.click({ button: 'right' });
		await popup.waitFor();
		const box = await popup.boundingBox();
		const viewport = page.viewportSize();
		assert.ok(
			box.x >= 0 &&
				box.y >= 0 &&
				box.x + box.width <= viewport.width &&
				box.y + box.height <= viewport.height,
		);
		assert.equal(await popup.getByRole('menuitem').first().innerText(), 'Tag this widget');
		await page.keyboard.press('Enter');
		await control(dialog(page), 'Continue').click();
		assert.deepEqual(await page.evaluate(() => window.contextActions), [
			['widget', 'WP_Widget_Text', 'tag'],
		]);
		await board.getByText('Tagged widget', { exact: true }).waitFor();
		await card.press('Shift+F10');
		await popup.waitFor();
		await page.keyboard.press('End');
		assert.equal(await popup.locator(':focus').innerText(), 'Delete widget');
		await page.keyboard.press('Escape');
		await popup.waitFor({ state: 'hidden' });
		assert.equal(
			await control(board, 'Tagged widget actions').evaluate(
				(button) => button === button.ownerDocument.activeElement,
			),
			true,
		);
		await control(board, 'Live editor').click();
		await dialog(page).locator('.sop-card-main').click({ button: 'right' });
		await popup.getByRole('menuitem', { name: 'Duplicate', exact: true }).click();
		assert.equal(await dialog(page).locator('.sop-card-main').count(), 2);
	},
);

test(
	'The Gutenberg parser preserves layouts imported with JSON strings until an explicit edit',
	{ skip, timeout: 60000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		const source = {
			grids: [{ cells: 1 }],
			grid_cells: [{ grid: 0, weight: 1 }],
			widgets: [
				{
					title: 'Salt & sea',
					text: 'Preserve “quotes” and café',
					panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0, id: 0 },
				},
			],
		};
		const parsed = await page.evaluate(
			({ name, source, title }) => {
				const read = (panelsData) =>
					wp.blocks.parse(
						'<!-- wp:' +
							name +
							' ' +
							JSON.stringify({ panelsData, builder_id: 'legacy56df8a12b3b4c' }) +
							' /-->',
					)[0];
				const blocks = [read(JSON.stringify(source)), read(source), read('{"grids":')];
				wp.data.dispatch('core/editor').editPost({ title });
				wp.data.dispatch('core/block-editor').insertBlocks([blocks[0]]);
				return blocks.map(({ isValid, attributes }) => ({
					isValid,
					panelsData: attributes.panelsData,
				}));
			},
			{ name: blockName, source, title },
		);
		assert.deepEqual(parsed, [
			{ isValid: true, panelsData: JSON.stringify(source) },
			{ isValid: true, panelsData: source },
			{ isValid: true, panelsData: '{"grids":' },
		]);
		await board.waitFor();
		if (await board.locator('.sop-preview-edit').count())
			await board.locator('.sop-preview-edit').click();
		await board.locator('.sop-card-main').first().click();
		await control(dialog(page), 'HTML').click();
		assert.equal(await textbox(page, 'Text').inputValue(), source.widgets[0].text);
		await textbox(page, 'Title').fill('Water and sky');
		await apply(page);
		assert.equal((await getBlocks(page))[0].attributes.builder_id, 'legacy56df8a12b3b4c');
		const edited = (await getBlocks(page))[0].attributes.panelsData;
		assert.equal(edited.widgets[0].title, 'Water and sky');
		assert.equal(edited.widgets[0].text, source.widgets[0].text);
		const postId = await saveBlock(page);
		await gutenberg(page, postId);
		await board.waitFor();
		const saved = (await getBlocks(page))[0];
		assert.equal(saved.attributes.builder_id, 'legacy56df8a12b3b4c');
		assert.equal(saved.isValid, true);
		assert.equal(saved.attributes.panelsData.widgets[0].title, 'Water and sky');
		assert.match(saved.attributes.soFallback, /café/);
	},
);

test(
	'Template controls lock layout structure and metadata while allowing editable widget settings',
	{ skip, timeout: 60000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		await page.evaluate(() => {
			window.SiteOriginPanelsConfig.builderSupports = {
				addRow: false,
				editRow: false,
				deleteRow: false,
				moveRow: false,
				addWidget: false,
				moveWidget: false,
				deleteWidget: false,
				editWidget: true,
				history: true,
				liveEditor: true,
				prebuilt: false,
				revertToEditor: false,
			};
		});
		const data = {
			grids: [{ cells: 2 }],
			grid_cells: [
				{ grid: 0, weight: 0.45 },
				{ grid: 0, weight: 0.55 },
			],
			widgets: [0, 1].map((i) => ({
				title: i === 0 ? 'Permanent title' : 'Editable title',
				text: 'Body text',
				panels_info: {
					class: 'WP_Widget_Text',
					grid: 0,
					cell: i,
					id: i,
					read_only: i === 0,
					label: 'Heading ' + (i + 1),
					style: { padding: '2px' },
				},
			})),
		};
		await insert(page, { panelsData: data });
		await board.waitFor();
		if (await board.locator('.sop-preview-edit').count())
			await board.locator('.sop-preview-edit').click();
		assert.equal(
			await board
				.locator('.sop-handle,.sop-add-widget,.sop-insert-row,[role="separator"]')
				.count(),
			0,
		);
		assert.equal(await control(board, 'Add widget').count(), 0);
		assert.equal(await control(board, 'Layouts').count(), 0);
		const widgets = board.locator('.sop-card-main');
		assert.equal(await widgets.first().isDisabled(), true);
		await widgets.last().click();
		assert.equal(await control(dialog(page), 'Styles').count(), 0);
		assert.equal(await control(dialog(page), 'Label').count(), 0);
		await textbox(page, 'Title').fill('A new title');
		await apply(page);
		const result = (await getBlocks(page))[0].attributes.panelsData;
		assert.deepEqual(result.grids, data.grids);
		assert.deepEqual(result.grid_cells, data.grid_cells);
		assert.deepEqual(result.widgets[0], data.widgets[0]);
		assert.equal(result.widgets[1].title, 'A new title');
		assert.equal(result.widgets[1].panels_info.label, data.widgets[1].panels_info.label);
		assert.deepEqual(result.widgets[1].panels_info.style, data.widgets[1].panels_info.style);
		await control(board, 'Undo').click();
		assert.deepEqual((await getBlocks(page))[0].attributes.panelsData, data);
		await control(board, 'Live editor').click();
		const preview = page.frameLocator('iframe.sop-frame');
		await preview.getByText('Permanent title').click();
		assert.equal(await page.locator('.sop-modal').count(), 1);
		await preview.getByText('Editable title').click();
		assert.equal(await textbox(page, 'Title').inputValue(), 'Editable title');
	},
);

test(
	'Style fields preserve extension choices and use registered WordPress image sizes',
	{ skip, timeout: 50000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await page.evaluate(() => {
			wp.hooks.addFilter('siteorigin.panels.styleFields', 'test/styles', (fields, context) =>
				context.type !== 'row'
					? fields
					: {
							...fields,
							cuts: {
								label: 'Custom cuts',
								type: 'multi-select',
								options: { web: 'Web', print: 'Print', mobile: 'Mobile app' },
								default: { web: 'web' },
							},
							corner: {
								label: 'Custom corner',
								type: 'radio',
								options: { soft: 'Soft', square: 'Square' },
								default: 'soft',
							},
						},
			);
		});
		await control(board, 'Add row').first().click();
		await control(dialog(page), 'Row styles').click();
		const search = dialog(page).getByRole('searchbox');
		await search.fill('Image size');
		const sizes = dialog(page).getByRole('combobox', { name: 'Image size', exact: true });
		await sizes.selectOption('thumbnail');
		await search.fill('Custom');
		const check = (name) => dialog(page).getByRole('checkbox', { name, exact: true });
		assert.equal(await check('Web').isChecked(), true);
		await check('Print').check();
		await check('Mobile app').check();
		await check('Web').uncheck();
		const radio = (name) => dialog(page).getByRole('radio', { name, exact: true });
		assert.equal(await radio('Soft').isChecked(), true);
		await radio('Soft').press('ArrowRight');
		assert.equal(await radio('Square').isChecked(), true);
		await apply(page);
		const result = (await layout(page)).grids[0].style;
		assert.equal(result.background_image_size, 'thumbnail');
		assert.deepEqual(result.cuts, { print: 'print', mobile: 'mobile' });
		assert.equal(result.corner, 'square');
	},
);

const previewRequest = /siteorigin-panels(?:%2f|\/)v3(?:%2f|\/)preview\b/i;

test(
	'Live previews reuse only plain documents, preserve scroll and replace every CSS rule',
	{ skip, timeout: 70000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await control(board, 'One column').click();
		await addText(page, board, 'First chapter', '<p>A long story.</p>'.repeat(85));
		let revision = 0;
		await page.route(previewRequest, async (route) => {
			const response = await route.fetch();
			const original = await response.json();
			revision++;
			await route.fulfill({
				response,
				json: {
					...original,
					css: original.css + 'body{--preview-revision-' + revision + ':1}',
				},
			});
		});
		await control(board, 'Live editor').click();
		const element = page.locator('iframe.sop-frame');
		const frame = page.frameLocator('iframe.sop-frame');
		await frame.getByText('First chapter', { exact: true }).waitFor();
		assert.equal(await element.getAttribute('sandbox'), 'allow-same-origin');
		const initial = await element.evaluate((el) => {
			window.previousPreview = el.contentDocument;
			el.contentWindow.scrollTo(0, 440);
			return el.contentWindow.scrollY;
		});
		assert.equal(initial, 440);
		const card = dialog(page).locator('.sop-card-main').first();
		await card.click();
		await textbox(page, 'Title').fill('Second chapter');
		await apply(page);
		await frame.getByText('Second chapter', { exact: true }).waitFor();
		assert.equal(await frame.getByText('First chapter', { exact: true }).count(), 0);
		assert.equal(
			await element.evaluate((el) => el.contentDocument === window.previousPreview),
			true,
		);
		assert.ok(
			Math.abs((await element.evaluate((el) => el.contentWindow.scrollY)) - initial) < 5,
		);
		const css = await frame.locator('style[data-so-managed]').textContent();
		assert.match(css, /--preview-revision-2/);
		assert.doesNotMatch(css, /--preview-revision-1/);
		await page.evaluate(() => {
			window.panelsOptions.live_editor_swap_widgets = [];
		});
		await card.click();
		await textbox(page, 'Title').fill('New introduction');
		await apply(page);
		await frame.getByText('New introduction', { exact: true }).waitFor();
		assert.equal(
			await element.evaluate((el) => el.contentDocument === window.previousPreview),
			false,
		);
		await element.evaluate((el) => {
			window.previousPreview = el.contentDocument;
			window.panelsOptions.live_editor_swap_widgets = ['WP_Widget_Text'];
		});
		await card.click();
		await textbox(page, 'Title').fill('Final chapter');
		await textbox(page, 'Text').fill('[siteorigin_demo]');
		await apply(page);
		await frame.getByText('Final chapter', { exact: true }).waitFor();
		assert.equal(
			await element.evaluate((el) => el.contentDocument === window.previousPreview),
			false,
		);
		await frame.getByRole('button', { name: 'Edit widget 1' }).press('Enter');
		assert.equal(await textbox(page, 'Title').inputValue(), 'Final chapter');
	},
);

test(
	'Preview errors, slow requests and out-of-order replies leave the latest layout editable',
	{ skip, timeout: 75000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await control(board, 'One column').click();
		await addText(page, board, 'Summer', 'Blue skies.');
		await page.clock.install();
		let sequence = 0;
		let release, started;
		const pending = new Promise((resolve) => {
			release = resolve;
		});
		const sent = new Promise((resolve) => {
			started = resolve;
		});
		await page.route(previewRequest, async (route) => {
			switch (++sequence) {
				case 1:
					return route.fulfill({
						status: 403,
						json: { message: 'Preview permission expired.', data: { status: 403 } },
					});
				case 2:
					return route.fulfill({ json: { html: false } });
				case 3:
					started();
					await pending;
					await route
						.fulfill({ json: { html: '<p>Old result</p>', css: '' } })
						.catch(() => {});
					return;
				default:
					return route.fallback();
			}
		});
		await control(board, 'Live editor').click();
		await page.setViewportSize({ width: 390, height: 480 });
		const modal = dialog(page);
		await modal.getByText(/Preview permission expired/).waitFor();
		const retry = control(modal, 'Retry');
		assert.equal(await retry.isVisible(), true);
		await retry.click();
		await modal.getByText(/unexpected response/).waitFor();
		await retry.click();
		await sent;
		await page.clock.fastForward(21000);
		await modal.getByText(/taking longer/).waitFor();
		await retry.click();
		const frame = page.frameLocator('iframe.sop-frame');
		await frame.getByText('Summer', { exact: true }).waitFor();
		release();
		await page.setViewportSize({ width: 1280, height: 900 });
		await frame.getByRole('button', { name: 'Edit widget 1' }).click();
		await textbox(page, 'Title').fill('Autumn');
		await apply(page);
		await frame.getByText('Autumn', { exact: true }).waitFor();
		assert.equal(await frame.getByText('Old result').count(), 0);
		assert.equal((await layout(page)).widgets[0].title, 'Autumn');
		await control(modal, 'Close').last().click();
		await board.waitFor();
	},
);

test(
	'Dense rows stay editable at phone widths, through RTL keyboard resizing and beyond 32 legacy columns',
	{ skip, timeout: 70000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await control(board, 'Two columns').click();
		await board.evaluate((element) => element.setAttribute('dir', 'rtl'));
		const divider = board.getByRole('separator');
		await divider.press('ArrowLeft');
		assert.ok(Math.abs((await layout(page)).grid_cells[0].weight - 0.51) < 1e-7);
		await divider.press('Home');
		assert.ok(Math.abs((await layout(page)).grid_cells[0].weight - 0.05) < 1e-7);
		assert.ok(await divider.evaluate((el) => el === el.ownerDocument.activeElement));
		await divider.press('Shift+ArrowLeft');
		assert.ok(Math.abs((await layout(page)).grid_cells[0].weight - 0.1) < 1e-7);
		await board.evaluate((element) => element.removeAttribute('dir'));
		await page.setViewportSize({ width: 320, height: 760 });
		await control(board, 'Edit Row 1').click();
		const choose = dialog(page).getByRole('combobox', { name: 'Number of columns' });
		await choose.selectOption('32');
		const body = dialog(page).locator('.sop-dialog__body');
		assert.ok(await body.evaluate((el) => el.scrollWidth <= el.clientWidth + 1));
		await dialog(page).locator('.sop-row-config button').last().click();
		const column = dialog(page).getByRole('combobox', { name: 'Choose column' });
		assert.equal(await column.inputValue(), '31');
		await apply(page);
		await addText(
			page,
			board,
			'A very long title to exercise wrapping',
			'Keep this content.',
			31,
		);
		const columns = board.locator('.sop-column');
		assert.equal(await columns.count(), 32);
		for (const width of [320, 390, 820, 1366]) {
			await page.setViewportSize({ width, height: 860 });
			await board.evaluate(
				() =>
					new Promise((resolve) =>
						requestAnimationFrame(() => requestAnimationFrame(() => resolve())),
					),
			);
			const overflowing = await board
				.locator('.sop-grid,.sop-row,.sop-columns,.sop-column,.sop-card')
				.evaluateAll((elements) =>
					elements
						.filter((el) => el.scrollWidth > el.clientWidth + 2)
						.map((el) => el.className),
				);
			assert.deepEqual(overflowing, [], String(width));
		}
		await board.evaluate((element) => {
			const host = element.closest('[data-so-post]');
			const editor = window.SiteOriginPanels.get(host);
			const data = structuredClone(editor.getData());
			data.grids[0].cells = 36;
			while (data.grid_cells.length < 36) data.grid_cells.push({ grid: 0, weight: 1 / 36 });
			editor.setData(data);
		});
		await control(board, 'Edit Row 1').click();
		assert.equal(await choose.inputValue(), '36');
		await choose.selectOption('35');
		await choose.selectOption('36');
		await apply(page);
		assert.equal(await columns.count(), 36);
		assert.equal((await layout(page)).widgets[0].panels_info.cell, 31);
	},
);

const saveMode = (page) => dialog(page).getByRole('checkbox', { name: 'Save all changes now' });
async function persisted(page, text) {
	await page.waitForFunction((text) => {
		const editor = wp.data.select('core/editor');
		return (
			!editor.isSavingPost() &&
			editor.didPostSaveRequestSucceed() &&
			editor.getCurrentPost()?.content?.includes(text)
		);
	}, text);
}

test(
	'Gutenberg inline save is opt-in, follows the current editor and includes the latest edit',
	{ skip, timeout: 80000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		await insert(page);
		await control(board, 'Add row').first().click();
		assert.equal(await saveMode(page).isChecked(), false);
		await textbox(page, 'Row label').fill('Landing page');
		await saveMode(page).press('Space');
		await control(dialog(page), 'Apply and save').click();
		await persisted(page, 'Landing page');
		const postId = await page.evaluate(() => wp.data.select('core/editor').getCurrentPostId());
		assert.equal((await post(page, postId)).status, 'draft');
		await board.locator('.sop-add-widget').first().click();
		await dialog(page).locator('[data-so-widget="WP_Widget_Text"]').click();
		assert.equal(await saveMode(page).isChecked(), true);
		await textbox(page, 'Title').fill('Morning light');
		await textbox(page, 'Text').fill('Welcome to our first page.');
		await control(dialog(page), 'Apply and save').click();
		await persisted(page, 'Morning light');
		await control(board, 'Live editor').click();
		await dialog(page).locator('.sop-card-main').first().click();
		await saveMode(page).uncheck();
		await textbox(page, 'Title').fill('Evening light');
		await apply(page);
		await control(dialog(page), 'Save changes').click();
		await persisted(page, 'Evening light');
		const saved = await post(page, postId);
		assert.equal(saved.status, 'draft');
		assert.match(saved.content.raw, /Evening light/);
		await gutenberg(page, postId);
		await board.waitFor();
		if (await board.locator('.sop-preview-edit').count())
			await board.locator('.sop-preview-edit').click();
		await board.locator('.sop-card-main').first().click();
		assert.equal(await saveMode(page).isChecked(), false);
		assert.equal(await textbox(page, 'Title').inputValue(), 'Evening light');
	},
);

test(
	'Classic inline save never falls back to Publish when the draft control is disabled',
	{ skip, timeout: 70000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		const id = Number(await page.locator('#post_ID').inputValue());
		await control(board, 'One column').click();
		await board.locator('.sop-add-widget').first().click();
		await dialog(page).locator('[data-so-widget="WP_Widget_Text"]').click();
		await textbox(page, 'Title').fill('A private draft');
		await textbox(page, 'Text').fill('Still editing.');
		await saveMode(page).check();
		await page.evaluate(() => {
			window.attemptedPublish = false;
			document.getElementById('publish').addEventListener(
				'click',
				(e) => {
					e.preventDefault();
					window.attemptedPublish = true;
				},
				{ capture: true },
			);
			document.getElementById('save-post').disabled = true;
		});
		await control(dialog(page), 'Apply and save').click();
		await board.getByRole('alert').waitFor();
		assert.equal(await page.evaluate(() => window.attemptedPublish), false);
		assert.equal((await layout(page)).widgets[0].title, 'A private draft');
		await page.evaluate(() => {
			document.getElementById('save-post').disabled = false;
		});
		await board.locator('.sop-card-main').first().click();
		await textbox(page, 'Title').fill('A new draft');
		await Promise.all([
			page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
			control(dialog(page), 'Apply and save').click(),
		]);
		await board.waitFor();
		assert.equal((await post(page, id)).status, 'draft');
		assert.equal((await layout(page)).widgets[0].title, 'A new draft');
	},
);

const catalogRequest = /siteorigin-panels(?:%2f|\/)v3(?:%2f|\/)library\b/i;
const catalogSource = (page) => dialog(page).getByRole('combobox', { name: 'Browse layouts' });

test(
	'Online layout browsing requires opt-in, keeps every item on later pages and respects opt-out',
	{ skip, timeout: 70000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await page.evaluate(() => {
			window.SiteOriginPanelsConfig.directoryEnabled = false;
			window.SiteOriginPanelsConfig.layoutSources = {
				'directory-demo': { title: 'Sample directory', external: true },
			};
		});
		const requests = [];
		const source = {
			grids: [{ cells: 1 }],
			grid_cells: [{ grid: 0, weight: 1 }],
			widgets: [
				{
					title: 'Imported from a catalog',
					text: 'Preview content',
					panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0 },
				},
			],
		};
		await page.route(catalogRequest, async (route) => {
			const request = route.request();
			const uri = new URL(request.url());
			const path = uri.searchParams.get('rest_route') || uri.pathname;
			if (path.endsWith('/directory')) {
				const { enabled } = request.postDataJSON();
				requests.push(['consent', enabled]);
				return route.fulfill({ json: { enabled } });
			}
			const params = uri.searchParams;
			if (path.endsWith('/item')) {
				requests.push(['item', params.get('id')]);
				return route.fulfill({ json: { panelsData: source } });
			}
			const index = Number(params.get('page'));
			requests.push(['list', index, params.get('search')]);
			return route.fulfill({
				json: {
					title: 'Sample directory',
					max_num_pages: 3,
					items: Array.from({ length: 4 }, (_, offset) => ({
						id: 'sample-' + index + '-' + offset,
						type: 'directory-demo',
						title: 'Sample ' + index + ' · ' + offset,
						description: 'Available &amp; ready',
						access: 'Public',
					})),
				},
			});
		});
		await control(board, 'Layouts').click();
		assert.deepEqual(requests, []);
		await catalogSource(page).selectOption('directory-demo');
		const modal = dialog(page);
		await control(modal, 'Enable and browse').waitFor();
		assert.deepEqual(requests, []);
		await control(modal, 'Enable and browse').click();
		await modal.getByText('Sample 1 · 3', { exact: true }).waitFor();
		assert.deepEqual(requests, [
			['consent', true],
			['list', 1, ''],
		]);
		await control(modal, 'Next').click();
		await modal.getByText('Sample 2 · 3', { exact: true }).waitFor();
		assert.equal(await modal.locator('.sop-catalog-item').count(), 4);
		await modal.getByText('Sample 2 · 3', { exact: true }).click();
		await control(modal, 'Choose another').click();
		await modal.getByText('Sample 2 · 3', { exact: true }).waitFor();
		assert.deepEqual(requests.slice(-2), [
			['item', 'sample-2-3'],
			['list', 2, ''],
		]);
		const query = modal.getByRole('searchbox', { name: 'Search layouts' });
		await query.fill('sun & sea');
		assert.deepEqual(requests.at(-1), ['list', 2, '']);
		await query.press('Enter');
		await modal.getByText('Sample 1 · 3', { exact: true }).waitFor();
		assert.deepEqual(requests.at(-1), ['list', 1, 'sun & sea']);
		await control(modal, 'Disable online layouts').click();
		await control(modal, 'Enable and browse').waitFor();
		assert.deepEqual(requests.at(-1), ['consent', false]);
		assert.equal(await modal.locator('.sop-catalog-item').count(), 0);
		await control(modal, 'Import file').click();
		await modal.locator('input[type="file"]').waitFor({ state: 'attached' });
		assert.equal(await form(page).isDisabled(), true, 'Browsing never edits the current post');
	},
);

test(
	'Clone a local Page Builder page through the source picker without changing the original',
	{ skip, timeout: 85000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		const label = 'Source layout ' + Date.now().toString(36);
		await page.locator('#title').fill(label);
		await control(board, 'Two columns').click();
		await addText(page, board, 'Text to copy', 'Copy the layout, then edit it here.');
		const source = await saveClassic(page);
		await board.waitFor();
		const original = (await post(page, source)).content.raw;
		await draft(page);
		await control(board, 'Layouts').click();
		await catalogSource(page).selectOption('clone_page');
		const modal = dialog(page);
		const search = modal.getByRole('searchbox', { name: 'Search layouts' });
		await search.fill(label);
		await search.press('Enter');
		await modal.getByText(label, { exact: true }).click();
		await modal.getByText('1 row · 1 widget', { exact: true }).waitFor();
		assert.equal(await form(page).isDisabled(), true);
		await control(modal, 'Insert').click();
		assert.equal(await board.locator('.sop-column').count(), 2);
		await board.locator('.sop-card-main').first().click();
		assert.equal(await textbox(page, 'Title').inputValue(), 'Text to copy');
		await textbox(page, 'Title').fill('Edited copy');
		await apply(page);
		const destination = await saveClassic(page);
		assert.notEqual(destination, source);
		assert.match((await post(page, destination)).content.raw, /Edited copy/);
		assert.equal((await post(page, source)).content.raw, original);
	},
);

test(
	'Visual formatting, keyboard commands and links round-trip in a draft without normalizing complex HTML',
	{ skip, timeout: 85000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		await insert(page);
		await control(board, 'One column').click();
		await board.locator('.sop-add-widget').click();
		const modal = dialog(page);
		await modal.locator('[data-so-widget="WP_Widget_Text"]').click();
		const text = textbox(page, 'Text');
		await text.fill('Around the world');
		for (let i = 0; i < 5; i++) await text.press('Shift+ArrowLeft');
		assert.equal(await page.evaluate(() => getSelection().toString()), 'world');
		await control(modal, 'Bold').click();
		await text.press('ControlOrMeta+i');
		await control(modal, 'Link').click();
		await textbox(page, 'Link URL').fill('https://example.test/stories');
		await control(modal, 'Apply link').click();
		await control(modal, 'HTML').click();
		const source = await text.inputValue();
		assert.match(source, /<strong>/);
		assert.match(source, /<em>/);
		assert.match(source, /<a href="https:\/\/example\.test\/stories">/);
		assert.match(source, /^Around the /);
		await control(modal, 'Visual').click();
		await text.press('End');
		await text.press('Enter');
		await page.keyboard.type('One more line');
		await control(modal, 'HTML').click();
		assert.match(await text.inputValue(), /One more line/);
		const complex = '<div class="chapter"><p><span>Keep the original</span></p></div>';
		await text.fill(complex);
		assert.equal(await control(modal, 'Visual').isDisabled(), true);
		await apply(page);
		assert.equal((await getBlocks(page))[0].attributes.panelsData.widgets[0].text, complex);
		await board.locator('.sop-card-main').click();
		assert.equal(await text.inputValue(), complex);
		await apply(page);
		assert.equal((await getBlocks(page))[0].attributes.panelsData.widgets[0].text, complex);
	},
);

test(
	'The visual editor preserves fast typing, selected text and its own undo stack in classic mode',
	{ skip, timeout: 50000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await control(board, 'One column').click();
		await board.locator('.sop-add-widget').click();
		const modal = dialog(page);
		await modal.locator('[data-so-widget="WP_Widget_Text"]').click();
		const text = textbox(page, 'Text');
		await text.focus();
		await control(modal, 'Bold').click();
		await page.keyboard.type('New words');
		await text.press('ControlOrMeta+z');
		await text.press('ControlOrMeta+Shift+z');
		await control(modal, 'HTML').click();
		// Older WordPress serializers move the separating space outside the strong element.
		assert.match(
			await text.inputValue(),
			/^<strong>New(?: |<\/strong> <strong>)words<\/strong>$/,
		);
		await control(modal, 'Visual').click();
		await text.press('ControlOrMeta+a');
		await control(modal, 'Bold').click();
		await text.press('ArrowRight');
		await text.press('Enter');
		await page.keyboard.type('Plain text');
		await apply(page);
		assert.equal((await layout(page)).widgets[0].text, 'New words\nPlain text');
		await control(board, 'Undo').click();
		assert.equal((await layout(page)).widgets.length, 0);
	},
);

test(
	'The WordPress media picker stays usable over a block editor dialog',
	{ skip, timeout: 60000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		await insert(page);
		await control(board, 'One column').click();
		await control(board, 'Edit Row 1').click();
		const modal = dialog(page);
		await control(modal, 'Row styles').click();
		await modal.getByRole('searchbox').fill('Background image');
		const field = modal.getByRole('group', { name: 'Background image', exact: true });
		const media = page.locator('.media-modal').last();
		await control(field, 'Choose image').click();
		await media.waitFor();
		await media.locator('.media-modal-close').click();
		await media.waitFor({ state: 'hidden' });
		assert.equal(await field.isVisible(), true);
		const files = await page.evaluate(() =>
			wp.apiFetch({ path: '/wp/v2/media?media_type=image&per_page=1' }),
		);
		if (files.length) {
			const id = files[0].id;
			await control(field, 'Choose image').click();
			await media.waitFor();
			const library = media.getByRole('tab', { name: 'Media Library' });
			if (await library.isVisible()) await library.click();
			await media
				.locator('[data-id="' + id + '"]')
				.first()
				.click();
			await control(media, 'Use selection').click();
			await media.waitFor({ state: 'hidden' });
			await field.locator('img').waitFor();
			await apply(page);
			assert.equal(
				(await getBlocks(page))[0].attributes.panelsData.grids[0].style
					.background_image_attachment,
				id,
			);
		} else {
			const input = field.getByRole('textbox', { name: 'Image URL' });
			await input.fill(url('wp-includes/images/w-logo-blue.png'));
			await apply(page);
			assert.equal(
				(await getBlocks(page))[0].attributes.panelsData.grids[0].style
					.background_image_attachment_fallback,
				url('wp-includes/images/w-logo-blue.png'),
			);
		}
	},
);

test(
	'The nested WordPress block editor isolates edits until Apply and preserves dynamic markup',
	{ skip, timeout: 80000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		const source = '<!-- wp:paragraph --><p>Early spring</p><!-- /wp:paragraph -->';
		const dynamic = '<!-- wp:latest-posts {"postsToShow":3} /-->';
		const extension =
			'<!-- wp:paragraph {"futureOption":"keep"} --><p>Stored extension</p><!-- /wp:paragraph -->';
		const data = {
			grids: [{ cells: 1 }],
			grid_cells: [{ grid: 0, weight: 1 }],
			widgets: [source, dynamic, extension].map((content, id) => ({
				content,
				panels_info: { grid: 0, cell: 0, id, class: 'WP_Widget_Block' },
			})),
		};
		await insert(page, { panelsData: data });
		await board.waitFor();
		if (await board.locator('.sop-preview-edit').count())
			await board.locator('.sop-preview-edit').click();
		const cards = board.locator('.sop-card-main');
		await cards.first().click();
		const modal = dialog(page);
		await modal.locator('.sop-native').getByText('Early spring', { exact: true }).click();
		await page.keyboard.press('ControlOrMeta+a');
		await page.keyboard.type('Late autumn');
		await page.keyboard.press('Enter');
		await page.keyboard.type('A second paragraph');
		await modal
			.locator('.sop-native')
			.getByText('A second paragraph', { exact: true })
			.waitFor();
		await page.keyboard.press('ControlOrMeta+z');
		await modal
			.locator('.sop-native')
			.getByText('A second paragraph', { exact: true })
			.waitFor({ state: 'hidden' });
		assert.deepEqual((await getBlocks(page))[0].attributes.panelsData, data);
		await control(modal, 'Redo block change').click();
		await modal
			.locator('.sop-native')
			.getByText('A second paragraph', { exact: true })
			.waitFor();
		assert.deepEqual((await getBlocks(page))[0].attributes.panelsData, data);
		await control(modal, 'Markup').click();
		const markup = await textbox(page, 'Block markup').inputValue();
		assert.match(markup, /<p>Late autumn<\/p>/);
		assert.match(markup, /<p>A second paragraph<\/p>/);
		await apply(page);
		assert.equal((await getBlocks(page)).length, 1);
		await cards.nth(1).click();
		assert.equal(await textbox(page, 'Block markup').inputValue(), dynamic);
		await apply(page);
		await cards.last().click();
		assert.equal(await textbox(page, 'Block markup').inputValue(), extension);
		await apply(page);
		const updated = (await getBlocks(page))[0].attributes.panelsData;
		assert.deepEqual(
			updated.widgets.map((w) => w.content),
			[markup, dynamic, extension],
		);
		const id = await saveBlock(page);
		await gutenberg(page, id);
		await board.waitFor();
		const saved = (await getBlocks(page))[0];
		assert.equal(saved.isValid, true);
		assert.match(saved.attributes.soFallback, /Late autumn/);
		assert.equal(saved.attributes.panelsData.widgets[1].content, dynamic);
		assert.equal(saved.attributes.panelsData.widgets[2].content, extension);
	},
);

test(
	'Nested layouts render on draft pages and optional Layout Slider preserves explicit blanks',
	{ skip, timeout: 90000 },
	async (t) => {
		const page = await session(t);
		const slider = 'SiteOrigin_Widget_LayoutSlider_Widget';
		for (const block of [false, true]) {
			let board = block ? await gutenberg(page) : await draft(page);
			if (block) await insert(page);
			const enabled = await page.evaluate(
				(key) => !!window.SiteOriginPanelsConfig.widgets[key],
				slider,
			);
			const type = enabled ? slider : 'SiteOrigin_Panels_Widgets_Layout';
			await control(board, 'One column').click();
			await board.locator('.sop-add-widget').click();
			await dialog(page)
				.locator('[data-so-widget="' + type + '"]')
				.click();
			if (enabled) await control(dialog(page), 'Add Frame').click();
			const nested = dialog(page).locator('[data-so-editor="field"]').first();
			await control(nested, 'One column').click();
			const message = 'Autumn colours';
			const body = enabled
				? message + ' [slide_control slide="next" label="Next frame"]'
				: message;
			await addText(page, nested, 'Inside', body);
			await apply(page);
			for (const cleared of enabled ? [false, true] : [false]) {
				if (cleared) {
					await board.locator('.sop-card-main').first().click();
					await control(dialog(page), 'Frame 1').click();
					await nested.getByText('Inside', { exact: true }).waitFor();
					for (const part of ['Background', 'Layout', 'Desktop']) {
						await dialog(page)
							.locator('summary', { hasText: new RegExp('^' + part + '$') })
							.click();
					}
					assert.equal(await textbox(page, 'Background color').inputValue(), '#333333');
					assert.equal(await textbox(page, 'Side padding').inputValue(), '20px');
					await textbox(page, 'Background color').fill('');
					await textbox(page, 'Side padding').fill('');
					await apply(page);
				}
				const id = block ? await saveBlock(page) : await saveClassic(page);
				const saved = await post(page, id);
				assert.equal(saved.status, 'draft');
				assert.ok(
					saved.content.raw.includes(message),
					'Nested content is available without Page Builder',
				);
				await page.goto(url('?page_id=' + id + '&preview=true'), { waitUntil: 'load' });
				await page.getByText(message, { exact: false }).first().waitFor();
				if (enabled) {
					const first = page.locator('.sow-slider-image').first();
					await first.getByRole('button', { name: 'Next frame', exact: true }).waitFor();
					const styles = await first.evaluate((slide) => [
						getComputedStyle(slide).backgroundColor,
						getComputedStyle(slide.querySelector('.sow-slider-image-wrapper'))
							.paddingLeft,
					]);
					assert.deepEqual(
						styles,
						cleared ? ['rgba(0, 0, 0, 0)', '10px'] : ['rgb(51, 51, 51)', '20px'],
					);
				}
				if (block) board = await gutenberg(page, id);
				else await open(page, 'post.php?post=' + id + '&action=edit&siteorigin_panels=1');
				await board.waitFor();
				if (await board.locator('.sop-preview-edit').count())
					await board.locator('.sop-preview-edit').click();
				await board.locator('.sop-card-main').first().waitFor();
				const data = block
					? (await getBlocks(page))[0].attributes.panelsData
					: await layout(page);
				const widget = data.widgets[0];
				const content = enabled ? widget.frames[0].content : widget.panels_data;
				assert.equal(content.widgets[0].text, body);
				if (enabled) {
					assert.equal(widget.frames[0].background.color, cleared ? '' : '#333333');
					assert.equal(widget.layout.desktop.padding_sides, cleared ? '' : '20px');
				}
			}
		}
	},
);

const recoveryRoute = '/siteorigin-panels/v3/autosave';
const recoveryToken = (page) => page.locator('input[name="so_panels_autosave_token"]');
const recoveryCopy = (page, id) =>
	page.evaluate(
		async ({ route, id }) => (await wp.apiFetch({ path: route + '?postId=' + id })).draft,
		{ route: recoveryRoute, id },
	);

test(
	'Classic recovery restores an unsaved layout only on request and saves a draft without publishing',
	{ skip, timeout: 80000 },
	async (t) => {
		const page = await session(t);
		await page.clock.install();
		const requests = [];
		page.on('request', (request) => {
			if (decodeURIComponent(request.url()).includes(recoveryRoute))
				requests.push(request.method());
		});
		const board = await draft(page);
		await control(board, 'One column').click();
		await addText(page, board, 'Clouds', 'Things to watch for.');
		const id = await saveClassic(page);
		await board.getByText('Clouds', { exact: true }).waitFor();
		await page.clock.fastForward(6100);
		assert.ok(
			!requests.includes('POST'),
			'Loading and saving immediately does not create extra recovery points',
		);
		await board.locator('.sop-card-main').click();
		await textbox(page, 'Title').fill('Changing tides');
		await apply(page);
		await page.clock.fastForward(5200);
		await recoveryToken(page).waitFor({ state: 'attached' });
		const copy = await recoveryCopy(page, id);
		assert.equal(copy.panelsData.widgets[0].title, 'Changing tides');
		assert.equal(copy.token, await recoveryToken(page).inputValue());
		assert.equal(copy.stale, false);
		const original = await post(page, id);
		assert.equal(original.status, 'draft');
		assert.ok(!original.content.raw.includes('Changing tides'));
		await open(page, 'post.php?post=' + id + '&action=edit&siteorigin_panels=1');
		await control(board, 'Restore layout').waitFor();
		assert.equal(await recoveryToken(page).count(), 0);
		assert.equal(await form(page).isDisabled(), true);
		assert.equal((await layout(page)).widgets[0].title, 'Clouds');
		await control(board, 'Restore layout').click();
		await board.getByText('Changing tides', { exact: true }).waitFor();
		assert.equal(await recoveryToken(page).inputValue(), copy.token);
		assert.equal(await form(page).isEnabled(), true);
		await control(board, 'Undo').click();
		assert.equal((await layout(page)).widgets[0].title, 'Clouds');
		await control(board, 'Redo').click();
		assert.equal((await layout(page)).widgets[0].title, 'Changing tides');
		await saveClassic(page);
		await board.getByText('Changing tides', { exact: true }).waitFor();
		assert.equal(await recoveryCopy(page, id), null);
		assert.equal((await post(page, id)).status, 'draft');
		assert.ok((await post(page, id)).content.raw.includes('Changing tides'));
		const before = requests.length;
		const block = await gutenberg(page);
		await insert(page);
		await control(block, 'One column').click();
		await page.clock.fastForward(6500);
		assert.equal(requests.length, before, 'The block editor owns its own autosaves');
	},
);

test(
	'Classic recovery warns about stale data, respects cancel and deletes only the chosen copy',
	{ skip, timeout: 70000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await control(board, 'One column').click();
		await addText(page, board, 'Original', 'Save the weather report.');
		const id = await saveClassic(page);
		await board.getByText('Original', { exact: true }).waitFor();
		const remote = await layout(page);
		remote.widgets[0].title = 'Earlier edit';
		// Simulate another tab saving a recovery point after the first one loaded.
		await page.evaluate(
			async ({ path, id, remote }) => {
				await wp.apiFetch({
					path,
					method: 'POST',
					data: {
						postId: id,
						panelsData: remote,
						base: SiteOriginPanelsConfig.documentVersion,
					},
				});
			},
			{ path: recoveryRoute, id, remote },
		);
		await board.locator('.sop-card-main').click();
		await textbox(page, 'Title').fill('Later edition');
		await apply(page);
		await saveClassic(page);
		const banner = board.locator('.sop-recovery');
		await banner.getByText(/page has changed since then/).waitFor();
		assert.equal((await recoveryCopy(page, id)).stale, true);
		await control(banner, 'Restore layout').click();
		await dialog(page)
			.getByText(/may undo newer edits/)
			.waitFor();
		await control(dialog(page), 'Cancel').click();
		assert.equal((await layout(page)).widgets[0].title, 'Later edition');
		await control(banner, 'Discard copy').click();
		await control(dialog(page), 'Cancel').click();
		assert.equal((await recoveryCopy(page, id)).panelsData.widgets[0].title, 'Earlier edit');
		await control(banner, 'Discard copy').click();
		await control(dialog(page), 'Discard copy').click();
		await banner.waitFor({ state: 'detached' });
		assert.equal(await recoveryCopy(page, id), null);
		assert.equal(await form(page).isDisabled(), true);
		assert.equal((await layout(page)).widgets[0].title, 'Later edition');
		assert.equal((await post(page, id)).status, 'draft');
	},
);

test(
	'SEO analysis exposes only visitor content and keeps mixed Gutenberg blocks in document order',
	{ skip, timeout: 150000 },
	async (t) => {
		const page = await session(t);
		// AIOSEO loads the emoji chooser from its CDN. Keep the browser offline.
		await page.route(
			'https://cdn.jsdelivr.net/npm/@emoji-mart/data@latest/sets/15/native.json',
			(route) =>
				route.fulfill({
					json: { categories: [], emojis: {}, aliases: {}, sheet: { cols: 0, rows: 0 } },
				}),
		);
		const board = await draft(page);
		const services = await page.evaluate(() => SiteOriginPanelsConfig.seo || {});
		const active = Object.values(services).some(Boolean);
		const probe = async () => {
			if (!services.yoast) return;
			await page.waitForFunction(() => !!window.YoastSEO?.app?.registerModification);
			await page.evaluate(() => {
				const app = window.YoastSEO.app;
				app.registerPlugin('SiteOriginAnalysisTest', { status: 'ready' });
				app.registerModification(
					'content',
					(value) => {
						window.analysisSample = value;
						return value;
					},
					'SiteOriginAnalysisTest',
					99,
				);
			});
		};
		await probe();
		const clean = await page.evaluate(() => {
			const raw =
				'<p>Left</p><!-- wp:siteorigin-panels/layout-block -->' +
				'<div class="so-panel"><h3 class="widget-title">Café</h3>' +
				'<style>.badge{display:block}</style><p>Follow <a href="/walk" title="Context">this trail</a>.</p>' +
				'<img alt="White dunes" src="/local-hike.jpg"><form><button>Subscribe</button></form></div>' +
				'<!-- /wp:siteorigin-panels/layout-block --><p>Right</p>';
			return window.SiteOriginPanels.analysis(raw);
		});
		assert.match(
			clean,
			/Left.*Café.*<a href="\/walk">this trail<\/a>.*alt="White dunes".*Right/s,
		);
		assert.doesNotMatch(clean, /Subscribe|badge|so-panel|widget-title|Context|layout-block/);
		await control(board, 'One column').click();
		await addText(page, board, 'Lighthouse', 'First light on the ocean.');
		if (active) {
			await page.waitForFunction(() =>
				window.soPanelsBuilderView?.contentPreview?.includes('First light on the ocean.'),
			);
			const classicHTML = await page.evaluate(() =>
				wp.hooks.applyFilters('rank_math_content', ''),
			);
			assert.match(classicHTML, /<h3>Lighthouse<\/h3>.*First light/s);
			if (services.yoast)
				await page.waitForFunction(() => window.analysisSample?.includes('First light'));
		}
		await gutenberg(page);
		await probe();
		const created = await page.evaluate(
			({ name, active }) => {
				const c = wp.blocks.createBlock;
				const layout = (body, historic) => {
					const panels = {
						grids: [{ cells: 1 }],
						grid_cells: [{ grid: 0, weight: 1 }],
						widgets: [
							{
								text: body,
								panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0 },
							},
						],
					};
					return c(name, {
						panelsData: historic ? JSON.stringify(panels) : panels,
						soFallback: active ? undefined : '<p>' + body + '</p>',
					});
				};
				const one = layout('A northern light', false);
				const two = layout('Café at dusk', true);
				const group = c('core/group', {}, [
					c('core/paragraph', { content: 'Middle paragraph' }),
					two,
				]);
				const widgets = window.SiteOriginWidgets;
				const type = 'SiteOrigin_Widget_Button_Widget';
				const button = widgets?.widgets?.[type]?.blockName;
				const hasButton =
					active &&
					!!widgets?.hasWidget?.(type) &&
					!!button &&
					!!wp.blocks.getBlockType(button);
				const content = [c('core/paragraph', { content: 'Opening paragraph' }), one, group];
				if (hasButton)
					content.push(
						c(button, {
							widgetClass: type,
							widgetData: { text: 'Plan a visit', url: '/visit/' },
						}),
					);
				content.push(c('core/paragraph', { content: 'Closing paragraph' }));
				wp.data.dispatch('core/block-editor').insertBlocks(content);
				return {
					ids: content.map((item) => item.clientId),
					first: one.clientId,
					hasButton,
				};
			},
			{ name: blockName, active },
		);
		const projected = async () =>
			page.evaluate((active) => {
				const raw = wp.data.select('core/editor').getEditedPostContent();
				return active
					? wp.hooks.applyFilters('rank_math_content', raw)
					: SiteOriginPanels.analysis(raw);
			}, active);
		await page.waitForFunction(
			({ active, hasButton }) => {
				const raw = wp.data.select('core/editor').getEditedPostContent();
				const html = active
					? wp.hooks.applyFilters('rank_math_content', raw)
					: window.SiteOriginPanels.analysis(raw);
				return (
					html.includes('A northern light') &&
					html.includes('Café at dusk') &&
					(!hasButton || html.includes('>Plan a visit<'))
				);
			},
			{ active, hasButton: created.hasButton },
		);
		const display = await projected();
		assert.match(
			display,
			/Opening paragraph.*A northern light.*Middle paragraph.*Café at dusk.*Closing paragraph/s,
		);
		assert.doesNotMatch(display, /siteorigin-panels\/layout-block|panelsData|panels_info/);
		if (created.hasButton)
			assert.match(display, /Café at dusk.*>Plan a visit<.*Closing paragraph/s);
		if (services.aioseo) {
			if (created.hasButton)
				await page.waitForFunction(() =>
					window.soPanelsBuilderView?.some((view) =>
						view.contentPreview.includes('>Plan a visit<'),
					),
				);
			const combined = await page.evaluate(() =>
				window.soPanelsBuilderView.map((view) => view.contentPreview).join(''),
			);
			assert.match(
				combined,
				/Opening paragraph.*A northern light.*Middle paragraph.*Café at dusk.*Closing paragraph/s,
			);
			assert.equal(combined.split('Middle paragraph').length, 2);
			if (created.hasButton) assert.match(combined, />Plan a visit</);
		}
		if (services.yoast)
			await page.waitForFunction(() => window.analysisSample?.includes('Café at dusk'));
		if (active) {
			await page.evaluate((id) => {
				const attributes = wp.data.select('core/block-editor').getBlockAttributes(id);
				const panelsData = structuredClone(attributes.panelsData);
				panelsData.widgets[0].text = 'Morning edit';
				wp.data
					.dispatch('core/block-editor')
					.updateBlockAttributes(id, { panelsData, soFallback: undefined });
			}, created.first);
			await page.waitForFunction(() =>
				SiteOriginPanels.analysis(
					wp.data.select('core/editor').getEditedPostContent(),
				).includes('Morning edit'),
			);
			assert.doesNotMatch(await projected(), /A northern light/);
		}
		await page.evaluate(
			(ids) => wp.data.dispatch('core/block-editor').removeBlocks(ids),
			created.ids,
		);
		await page.waitForFunction(() => window.soPanelsBuilderView === undefined);
		assert.equal(
			await page.evaluate(() => SiteOriginPanels.analysis('Just plain text')),
			'Just plain text',
		);
	},
);

test(
	'Custom widget fields initialize once and merge zero-valued choices with native controls',
	{ skip, timeout: 65000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await page.evaluate(() => {
			window.SiteOriginPanelsConfig.widgets.WP_Widget_Text.acf = true;
			window.fieldEvents = [];
			window.acf = {
				doAction(action, target) {
					window.fieldEvents.push([action, target.find('.acf-field').length]);
				},
			};
		});
		const prefix = 'widget-text[7509]';
		const field = (tail) => prefix + '[acf]' + tail;
		const name = field('[field_caption]');
		await page.route(/siteorigin-panels\/v3\/form\b/, (route) => {
			const { instance, extensionsOnly } = route.request().postDataJSON();
			assert.equal(extensionsOnly, true);
			const html =
				'<div class="acf-field"><label>Photograph credit<input name="' +
				name +
				'" value="' +
				(instance.acf?.field_caption || '') +
				'"></label>' +
				'<input type="hidden" name="' +
				prefix +
				'[_acf_fields][]" value="render-only">' +
				'<input type="hidden" name="' +
				field('[field_options]') +
				'" value="">' +
				'<label><input type="checkbox" name="' +
				field('[field_options][]') +
				'" value="0" checked>Free entry</label>' +
				'<label><input type="checkbox" name="' +
				field('[field_options][]') +
				'" value="1">Booking</label>' +
				'<div class="acf-clone"><input name="' +
				field('[field_rows][acfcloneindex][field_title]') +
				'" value="placeholder"></div></div>';
			return route.fulfill({ json: { prefix, html } });
		});
		await control(board, 'One column').click();
		await board.locator('.sop-add-widget').click();
		await dialog(page).locator('[data-so-widget="WP_Widget_Text"]').click();
		await textbox(page, 'Photograph credit').fill('K. Adams');
		await textbox(page, 'Title').fill('The old lighthouse');
		await textbox(page, 'Text').fill('A photo from above.');
		await apply(page);
		const widget = (await layout(page)).widgets[0];
		assert.deepEqual(widget.acf, { field_caption: 'K. Adams', field_options: ['0'] });
		assert.equal('_acf_fields' in widget, false);
		assert.equal(widget.title, 'The old lighthouse');
		assert.equal(widget.text, 'A photo from above.');
		await board.locator('.sop-card-main').click();
		const credit = textbox(page, 'Photograph credit');
		assert.equal(await credit.inputValue(), 'K. Adams');
		await credit.evaluate((el) => window.jQuery(el).val('New author').trigger('change'));
		await apply(page);
		assert.equal((await layout(page)).widgets[0].acf.field_caption, 'New author');
		await page.waitForFunction(() => window.fieldEvents.length === 4);
		assert.deepEqual(await page.evaluate(() => window.fieldEvents), [
			['append', 1],
			['remove', 1],
			['append', 1],
			['remove', 1],
		]);
	},
);

test(
	'Classic import keeps untouched source markup and respects edits made in TinyMCE',
	{ skip, timeout: 90000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		const content =
			'<h2 class="route">The old pass</h2>\n\n' +
			'<p>Walk <strong>slowly</strong> &amp; pack a picnic.</p>\n\n' +
			'<aside>Mind the wind.</aside>\n\n[trail_note place="pass"]';
		const create = async () => {
			const id = await page.evaluate(
				async (content) =>
					(
						await wp.apiFetch({
							path: '/wp/v2/pages',
							method: 'POST',
							data: { title: 'Trail guide', content, status: 'draft' },
						})
					).id,
				content,
			);
			await open(page, 'post.php?post=' + id + '&action=edit&siteorigin_panels=1');
			await control(page, 'Use existing content').waitFor();
			assert.equal(await form(page).isDisabled(), true);
			return id;
		};
		const importSource = async () => {
			await control(page, 'Use existing content').click();
			if (await dialog(page).count()) await control(dialog(page), 'Import content').click();
			await board.locator('.sop-card-main').waitFor();
		};
		const id = await create();
		await importSource();
		const candidate = (await layout(page)).widgets[0];
		assert.equal(
			candidate.text,
			content,
			'The text field is authoritative until a visual edit',
		);
		const preferred = await page.evaluate(() => window.panelsOptions.text_widget);
		assert.equal(candidate.panels_info.class, preferred);
		assert.equal(candidate.autop ?? candidate.filter, true);
		assert.equal((await post(page, id)).content.raw, content, 'Import is only a draft edit');
		await saveClassic(page);
		assert.equal((await layout(page)).widgets[0].text, content);
		const saved = (await post(page, id)).content.raw;
		assert.match(saved, /<strong>slowly<\/strong>/);
		assert.match(saved, /&#0*91;trail_note/, 'Shortcode is inert in portable output');
		await menu(board, 'More layout actions', 'Return to classic editor');
		const download = page.waitForEvent('download');
		await control(dialog(page), 'Download a backup').click();
		const copy = JSON.parse(await readFile(await (await download).path(), 'utf8'));
		assert.equal(copy.widgets[0].text, content);
		await control(dialog(page), 'Prepare conversion').click();
		await control(board, 'Cancel conversion').click();
		assert.equal(await page.locator('input[name="so_panels_intent"]').count(), 0);
		await menu(board, 'More layout actions', 'Return to classic editor');
		await control(dialog(page), 'Prepare conversion').click();
		await saveClassic(page);
		const after = await post(page, id);
		assert.equal(after.status, 'draft');
		assert.equal(after.content.raw, saved);
		const second = await create();
		const text = 'A change made in WordPress';
		await page.waitForFunction(() => window.tinymce?.get('content')?.initialized);
		await page.evaluate((text) => {
			const editor = window.tinymce.get('content');
			editor.setContent('<p>' + text + '</p>');
			editor.setDirty(true);
		}, text);
		await importSource();
		assert.ok((await layout(page)).widgets[0].text.includes(text));
		assert.equal((await post(page, second)).content.raw, content);
	},
);

test(
	'AMP Text widgets keep their own class while using the native text editor',
	{ skip, timeout: 50000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await page.evaluate(() =>
			window.soPanelsBuilderView.setData({
				grids: [{ cells: 1 }],
				grid_cells: [{ grid: 0, weight: 1 }],
				widgets: [
					{
						title: 'Ridge',
						text: 'The first trail.',
						filter: false,
						amp: { custom: 'café' },
						panels_info: { class: 'AMP_Widget_Text', grid: 0, cell: 0, id: 0 },
					},
				],
			}),
		);
		assert.equal(await board.locator('.sop-card--unavailable').count(), 0);
		await board.locator('.sop-card-main').first().click();
		await textbox(page, 'Title').fill('Summit');
		await textbox(page, 'Text').fill('A new trail.');
		await apply(page);
		const [edited] = (await layout(page)).widgets;
		assert.equal(edited.panels_info.class, 'AMP_Widget_Text');
		assert.equal(edited.filter, false);
		assert.deepEqual(edited.amp, { custom: 'café' });
		assert.equal(edited.title, 'Summit');
		assert.equal(edited.text, 'A new trail.');
		await saveClassic(page);
		await classic(page).locator('.sop-card-main').first().waitFor();
		const saved = (await layout(page)).widgets[0];
		assert.equal(saved.panels_info.class, 'AMP_Widget_Text');
		assert.equal(saved.text, 'A new trail.');
		assert.deepEqual(saved.amp, { custom: 'café' });
	},
);

test(
	'Core and Polylang Calendar widgets use the active form and retain their saved class names',
	{ skip, timeout: 55000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		const names = [
			'WP_Widget_Calendar',
			'PLL_Widget_Calendar',
			'WP_Syntex\\Polylang\\Widgets\\Calendar',
		];
		await page.evaluate((list) => {
			window.soPanelsBuilderView.setData({
				grids: [{ cells: 1 }],
				grid_cells: [{ grid: 0, weight: 1 }],
				widgets: list.map((name, id) => ({
					title: 'Week ' + id,
					panels_info: { class: name, grid: 0, cell: 0, id },
				})),
			});
		}, names);
		const items = board.locator('.sop-card-main');
		await items.nth(2).waitFor();
		assert.equal(await board.locator('.sop-card--unavailable').count(), 0);
		for (const i of names.keys()) {
			await items.nth(i).click();
			const title = dialog(page).locator('.sop-legacy-form input[name$="[title]"]');
			assert.equal(await title.inputValue(), 'Week ' + i);
			await title.fill('Calendar ' + i);
			await apply(page);
			await dialog(page).waitFor({ state: 'hidden' });
		}
		await saveClassic(page);
		await items.nth(2).waitFor();
		const saved = (await layout(page)).widgets;
		assert.deepEqual(
			saved.map((w) => w.panels_info.class),
			names,
		);
		assert.deepEqual(
			saved.map((w) => w.title),
			['Calendar 0', 'Calendar 1', 'Calendar 2'],
		);
		assert.equal(await board.locator('.sop-card--unavailable').count(), 0);
	},
);

test(
	'Default columns, custom widths and palette choices survive label migration and a draft save',
	{ skip, timeout: 55000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await page.evaluate(() => {
			Object.assign(window.panelsOptions, {
				default_columns: [
					{ weight: 0.2, style: { padding: '7px' } },
					{ weight: 0.35 },
					{ weight: 0.45 },
				],
				column_sizes: {
					3: [
						[15, 50, 35],
						[40, 60],
						[0, 1, 2],
					],
				},
				row_layouts: { sidebar: { title: 'Sidebar and feature', columns: [1, 1, 2] } },
				row_color: { default: 'lake', migrations: { 1: 'lake', 2: 'meadow' } },
				wpColorPickerOptions: {
					palettes: { 2: '#589273', 9: { name: 'Deep water', color: '#0d3854' } },
				},
			});
			window.SiteOriginPanelsConfig.rowColors = {
				lake: { name: 'Lake', active: '#0d3854', inactive: '#92bed1' },
				meadow: {
					name: 'Meadow',
					active: '#589273',
					inactive: '#abdfb1',
					cell_divider: '#348345',
				},
			};
		});
		await control(board, 'Add row').first().click();
		const modal = dialog(page);
		assert.equal(
			await modal.getByRole('combobox', { name: 'Number of columns' }).inputValue(),
			'3',
		);
		assert.equal(await control(modal, 'Lake').getAttribute('aria-pressed'), 'true');
		assert.equal(await modal.locator('.sop-presets button').count(), 2);
		await control(modal, 'Sidebar and feature').click();
		await control(modal, '15 · 50 · 35').click();
		assert.equal(await control(modal, '15 · 50 · 35').getAttribute('aria-pressed'), 'true');
		await control(modal, 'Meadow').click();
		await control(modal, 'Row styles').click();
		await modal.getByRole('searchbox').fill('Background color');
		await control(modal, 'Use Deep water for Background color').click();
		assert.equal(await textbox(page, 'Background color').inputValue(), '#0d3854');
		await apply(page);
		const candidate = await layout(page);
		assert.deepEqual(
			candidate.grid_cells.map((c) => c.weight),
			[0.15, 0.5, 0.35],
		);
		assert.equal(candidate.grid_cells[0].style.padding, '7px');
		assert.equal(candidate.grids[0].color_label, 'meadow');
		assert.equal(candidate.grids[0].style.background, '#0d3854');
		await saveClassic(page);
		await board.locator('.sop-row').waitFor();
		const saved = await layout(page);
		assert.deepEqual(
			saved.grid_cells.map((c) => c.weight),
			[0.15, 0.5, 0.35],
		);
		assert.equal(saved.grids[0].style.background, '#0d3854');
		assert.equal(saved.grids[0].color_label, 'meadow');
	},
);

test(
	'Post Loop finds real posts and terms, then keeps the chosen query after each editor saves',
	{ skip, timeout: 90000 },
	async (t) => {
		const page = await session(t);
		const loop = 'SiteOrigin_Panels_Widgets_PostLoop';
		for (const block of [false, true]) {
			let board = block ? await gutenberg(page) : await draft(page);
			if (block) await insert(page);
			const sample = await page.evaluate(async () => {
				const items = await wp.apiFetch({
					path: '/wp/v2/posts?status=publish&per_page=8&_fields=id,title,categories',
				});
				const item = items.find(
					(entry) => entry.title.rendered && entry.categories?.length,
				);
				if (!item) return null;
				const category = await wp.apiFetch({
					path: '/wp/v2/categories/' + item.categories[0],
				});
				const text = document.createElement('textarea');
				text.innerHTML = item.title.rendered.replace(/</g, '&lt;');
				return {
					id: String(item.id),
					title: text.value,
					term: category.name,
					slug: category.slug,
				};
			});
			await control(board, 'One column').click();
			await board.locator('.sop-add-widget').click();
			await dialog(page)
				.locator('[data-so-widget="' + loop + '"]')
				.click();
			const modal = dialog(page);
			await textbox(page, 'Title').fill('A collection of walks');
			const choice = (name) => modal.getByRole('combobox', { name, exact: true });
			await choice('Template').selectOption('');
			await modal.getByRole('checkbox', { name: 'Follow the more tag' }).check();
			await textbox(page, 'Posts per page').fill('4');
			await choice('Order by').selectOption('ID');
			await choice('Order').selectOption('ASC');
			await choice('Sticky posts').selectOption('ignore');
			if (sample) {
				await modal.getByText('Include or exclude posts', { exact: true }).click();
				const search = (name) => modal.getByRole('searchbox', { name, exact: true });
				await search('Find posts by title').fill(sample.title);
				const row = modal
					.locator('.sop-loop-results li')
					.filter({ hasText: '#' + sample.id })
					.first();
				await row.getByText('Exclude', { exact: true }).click();
				assert.equal(await textbox(page, 'Excluded post IDs').inputValue(), sample.id);
				await row.getByText('Include', { exact: true }).click();
				assert.equal(await textbox(page, 'Excluded post IDs').inputValue(), '');
				assert.equal(await textbox(page, 'Included post IDs').inputValue(), sample.id);
				await modal.getByText('Categories, tags and authors', { exact: true }).click();
				await choice('Taxonomy').selectOption('category');
				await search('Find terms').fill(sample.term);
				await modal
					.locator('.sop-loop-results li')
					.filter({ hasText: sample.term })
					.first()
					.getByText('Select', { exact: true })
					.click();
				assert.equal(
					await textbox(page, 'Taxonomy terms').inputValue(),
					'category:' + sample.slug,
				);
			}
			await apply(page);
			await modal.waitFor({ state: 'hidden' });
			const id = block ? await saveBlock(page) : await saveClassic(page);
			if (sample) {
				await page.goto(url('?page_id=' + id + '&preview=true'), { waitUntil: 'load' });
				await page.getByText('A collection of walks', { exact: true }).first().waitFor();
				await page
					.locator('.so-panel article h3 a')
					.filter({ hasText: sample.title })
					.first()
					.waitFor();
			}
			if (block) board = await gutenberg(page, id);
			else await open(page, 'post.php?post=' + id + '&action=edit&siteorigin_panels=1');
			await board.waitFor();
			if (await board.locator('.sop-preview-edit').count())
				await board.locator('.sop-preview-edit').click();
			await board.locator('.sop-card-main').first().click();
			assert.equal(await textbox(page, 'Posts per page').inputValue(), '4');
			assert.equal(await choice('Order by').inputValue(), 'ID');
			assert.equal(await choice('Order').inputValue(), 'ASC');
			assert.equal(await choice('Sticky posts').inputValue(), 'ignore');
			assert.equal(
				await modal.getByRole('checkbox', { name: 'Follow the more tag' }).isChecked(),
				true,
			);
			const saved = block
				? (await getBlocks(page))[0].attributes.panelsData
				: await layout(page);
			const widget = saved.widgets[0];
			assert.equal(widget.template, '');
			if (sample) {
				assert.equal(String(widget.posts.post__in), sample.id);
				assert.equal(widget.posts.tax_query, 'category:' + sample.slug);
			}
			await control(modal, 'Cancel').click();
		}
	},
);

test(
	'Old Post Loop query formats, missing templates and custom metadata survive editing',
	{ skip, timeout: 65000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		const original = [
			{ post_type: 'page', posts_per_page: 6, orderby: 'ID', pagination_id: 23 },
			{ posts: 'post_type=post&posts_per_page=6&orderby=ID&custom=one%20two' },
			{
				posts: JSON.stringify({
					post_type: ['post'],
					posts_per_page: 6,
					orderby: 'ID',
					vendor: ['x'],
				}),
			},
			{
				posts: {
					posts_per_page: 2,
					orderby: 'ID',
					tax_query: [{ taxonomy: 'category', terms: [1, 2] }],
				},
				additional: 'posts_per_page=6&extra=ABC',
			},
		].map((item, id) => ({
			...item,
			template: 'old-loop.php',
			title: 'List ' + id,
			extra: { label: 'Café' },
			panels_info: { class: 'SiteOrigin_Panels_Widgets_PostLoop', id, grid: 0, cell: 0 },
		}));
		await page.evaluate(
			(widgets) =>
				window.soPanelsBuilderView.setData({
					grids: [{ cells: 1 }],
					grid_cells: [{ grid: 0, weight: 1 }],
					widgets,
				}),
			original,
		);
		for (let i = 0; i < original.length; i++) {
			await board.locator('.sop-card-main').nth(i).click();
			assert.equal(
				await dialog(page)
					.getByRole('combobox', { name: 'Template', exact: true })
					.inputValue(),
				'old-loop.php',
			);
			assert.equal(await textbox(page, 'Posts per page').inputValue(), '6');
			await textbox(page, 'Posts per page').fill('7');
			await apply(page);
		}
		await saveClassic(page);
		await board.locator('.sop-card-main').first().waitFor();
		const saved = (await layout(page)).widgets;
		assert.equal(saved[0].pagination_id, 23);
		assert.equal(saved[0].posts_per_page, 7);
		assert.equal(saved[1].posts, 'post_type=post&posts_per_page=7&orderby=ID&custom=one%20two');
		assert.deepEqual(JSON.parse(saved[2].posts), {
			...JSON.parse(original[2].posts),
			posts_per_page: 7,
		});
		assert.deepEqual(saved[3].posts, original[3].posts);
		assert.equal(saved[3].additional, 'posts_per_page=7&extra=ABC');
		for (const widget of saved) {
			assert.deepEqual(widget.extra, { label: 'Café' });
			assert.equal(widget.template, 'old-loop.php');
		}
	},
);

test(
	'Classic HTML recovery shows a row outline and waits for consent before changing the builder',
	{ skip, timeout: 68000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		const old =
			'<div class="panel-layout"><div class="panel-grid" data-label="Bridges • 川" data-style="{&quot;bottom_margin&quot;:&quot;18px&quot;}">' +
			'<div class="panel-grid-cell" data-weight="0.6"><div class="so-panel" data-label="Footbridge" data-index="1">' +
			'<h3 class="widget-title">Estuary</h3><div class="textwidget"><p>Wade at low tide.</p></div></div></div>' +
			'<div class="panel-grid-cell" data-weight="0.4"><div class="so-panel" data-index="0">' +
			'<div class="panel-layout"><div class="panel-grid"><div class="panel-grid-cell"><div class="so-panel">' +
			'<div class="textwidget">Inside the crossing</div></div></div></div></div></div></div></div></div>';
		const id = await page.evaluate(
			async (content) =>
				(
					await wp.apiFetch({
						path: '/wp/v2/pages',
						method: 'POST',
						data: { title: 'Crossing', content, status: 'draft' },
					})
				).id,
			old,
		);
		await open(page, 'post.php?post=' + id + '&action=edit&siteorigin_panels=1');
		const modal = dialog(page);
		const recover = modal.getByRole('radio', { name: /Recover rows and widgets/ });
		const raw = modal.getByRole('radio', { name: /Keep the original HTML together/ });
		await control(page, 'Use existing content').click();
		await recover.waitFor();
		assert.equal(await raw.isChecked(), true);
		await modal.getByText('Review 1 row and 2 widgets', { exact: true }).click();
		await modal.getByText('Bridges • 川', { exact: true }).waitFor();
		await modal.getByText('Footbridge', { exact: true }).waitFor();
		await recover.check();
		assert.equal(await form(page).isDisabled(), true);
		await control(modal, 'Cancel').click();
		assert.equal(await form(page).isDisabled(), true);
		assert.equal(await board.count(), 0);
		await control(page, 'Use existing content').click();
		await recover.check();
		await control(modal, 'Import layout').click();
		await board.locator('.sop-card-main').first().waitFor();
		const check = async () => {
			const data = await layout(page);
			assert.equal(data.grids[0].label, 'Bridges • 川');
			assert.equal(data.grids[0].style.bottom_margin, '18px');
			assert.deepEqual(
				data.grid_cells.map((col) => col.weight),
				[0.6, 0.4],
			);
			assert.equal(data.widgets[0].panels_info.class, 'SiteOrigin_Panels_Widgets_Layout');
			assert.equal(data.widgets[0].panels_data.widgets[0].text, 'Inside the crossing');
			assert.equal(data.widgets[1].title, 'Estuary');
			assert.equal(data.widgets[1].panels_info.label, 'Footbridge');
		};
		await check();
		assert.equal((await post(page, id)).content.raw, old);
		await control(board, 'Undo').click();
		await control(board, 'Use existing content').click();
		await recover.waitFor();
		await control(modal, 'Import content').click();
		assert.equal((await layout(page)).widgets[0].text, old);
		await control(board, 'Undo').click();
		await control(board, 'Use existing content').click();
		await recover.check();
		await control(modal, 'Import layout').click();
		await check();
		await saveClassic(page);
		await board.locator('.sop-card-main').first().waitFor();
		await check();
		assert.equal((await post(page, id)).status, 'draft');
	},
);

test(
	'Portable HTML can be reviewed while mixed content stays together and failed checks are retryable',
	{ skip, timeout: 55000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		const text =
			'<div class="so-content"><div class="so-content-row"><div class="so-content-column" style="flex:1 1 0%"><div class="so-content-item"><p>Archive view</p></div></div></div></div>';
		const mixed = '<p>Introductory note</p>' + text;
		const modal = dialog(page);
		const recover = modal.getByRole('radio', { name: /Recover rows and widgets/ });
		const begin = async (content) => {
			await page.evaluate((value) => {
				const editor = window.tinymce?.get('content');
				editor?.setDirty(false);
				document.querySelector('#content').value = value;
			}, content);
			await control(board, 'Use existing content').click();
		};
		await begin(mixed);
		await modal.getByText(/Some content lies outside/).waitFor();
		assert.equal(await recover.count(), 0);
		await control(modal, 'Import content').click();
		assert.equal((await layout(page)).widgets[0].text, mixed);
		await control(board, 'Undo').click();
		await page.route(
			/siteorigin-panels(?:\/|%2F)v3(?:\/|%2F)reconstruct/i,
			(route) =>
				route.fulfill({
					status: 503,
					contentType: 'application/json',
					body: JSON.stringify({ code: 'busy', message: 'Try the check again.' }),
				}),
			{ times: 1 },
		);
		await begin(text);
		await modal.getByText(/Try the check again/).waitFor();
		assert.equal(await recover.count(), 0);
		await control(modal, 'Try again').click();
		await modal.getByText(/This static copy/).waitFor();
		await recover.check();
		await control(modal, 'Import layout').click();
		const [item] = (await layout(page)).widgets;
		assert.equal(item.panels_info.class, 'WP_Widget_Custom_HTML');
		assert.equal(item.content, '<p>Archive view</p>');
	},
);

test(
	'Filtered widget groups, localized search and contextual shortcuts share the active column',
	{ skip, timeout: 80000 },
	async (t) => {
		const page = await session(t);
		for (const block of [false, true]) {
			const board = block ? await gutenberg(page) : await draft(page);
			if (block) await insert(page);
			await page.evaluate(() => {
				const options = window.panelsOptions;
				options.widget_dialog_tabs = {
					guides: {
						title: 'Guide &amp; notes',
						message: '<strong>Local guides</strong> <img src="">',
						filter: { groups: ['trails'] },
					},
				};
				const widgets = window.SiteOriginPanelsConfig.widgets;
				widgets.WP_Widget_Text.groups = 'trails';
				widgets.WP_Widget_Text.description = 'Café trail';
				widgets.WP_Widget_Custom_HTML.groups = ['trails'];
				widgets.Removed = { name: 'Old listing', installed: false, groups: ['trails'] };
				options.contextual.default_widgets = [
					'WP_Widget_Text',
					'Removed',
					'WP_Widget_Text',
					'Missing',
				];
				options.instant_open = true;
			});
			await control(board, 'Two columns').click();
			await board.locator('.sop-add-widget').last().click();
			const modal = dialog(page);
			const tab = control(modal, 'Guide & notes');
			if (await tab.isVisible()) await tab.click();
			else
				await modal
					.getByRole('combobox', { name: 'Widget group' })
					.selectOption({ label: 'Guide & notes' });
			await modal.getByText('Local guides', { exact: true }).waitFor();
			assert.equal(await modal.locator('.sop-message img,.sop-message strong').count(), 0);
			assert.equal(await modal.locator('[data-so-widget]').count(), 2);
			const search = modal.getByRole('searchbox', { name: 'Search widgets' });
			await search.press('Enter');
			assert.equal(await modal.locator('[data-so-widget]').count(), 2);
			await search.fill('cafe trail');
			assert.equal(await modal.locator('[data-so-widget]').count(), 1);
			await search.press('Enter');
			await textbox(page, 'Title').fill('First guide');
			await apply(page);
			await menu(board, 'Row 1, Column 2 actions', 'Add Text');
			await textbox(page, 'Title').fill('Last guide');
			await apply(page);
			await page.evaluate(() => {
				window.panelsOptions.instant_open = false;
			});
			await board.locator('.sop-card-main').first().click({ button: 'right' });
			const popup = page.locator('.sop-menu-host [role="menu"]');
			const add = popup.getByRole('menuitem', { name: 'Add Text below', exact: true });
			assert.equal(await add.count(), 1);
			assert.equal(await popup.getByText(/Old listing|Missing/).count(), 0);
			await add.click();
			assert.equal(await modal.count(), 0);
			const data = async () =>
				block ? (await getBlocks(page))[0].attributes.panelsData : await layout(page);
			const saved = await data();
			assert.deepEqual(
				saved.widgets.map((item) => item.title),
				['First guide', undefined, 'Last guide'],
			);
			assert.deepEqual(
				saved.widgets.map((item) => item.panels_info.cell),
				[1, 1, 1],
			);
			await control(board, 'Undo').click();
			assert.deepEqual(
				(await data()).widgets.map((item) => item.title),
				['First guide', 'Last guide'],
			);
		}
	},
);

test(
	'Builder and dialog events notify the correct host, expose the live card and isolate old handles',
	{ skip, timeout: 85000 },
	async (t) => {
		const page = await session(t);
		for (const block of [false, true]) {
			const board = block ? await gutenberg(page) : await draft(page);
			if (block) await insert(page);
			await page.evaluate(() => {
				const api = window.SiteOriginPanels;
				const log = (window.builderLog = {
					notices: [],
					opened: [],
					closed: [],
					direct: [],
					errors: [],
				});
				const events = api.events;
				const record = (...values) => log.notices.push(values);
				events.on('row_added', (view, owner) => {
					window.activeBoard = owner;
					record('row', !!view.el?.isConnected, owner === view.builder);
					owner.once('before_user_adds_widget', function () {
						log.direct.push(this === owner);
					});
					owner.model.once('refresh_panels_data', (data) =>
						log.direct.push(data.widgets.length),
					);
				});
				events.on('before_user_adds_widget', () => record('before'));
				events.on('widget_added', (view, owner) => {
					if (!window.firstCard) window.firstCard = view;
					record(
						'added',
						view.model.get('class'),
						!!view.el?.isConnected,
						owner === view.builder,
						view.cell.row.builder === owner,
					);
				});
				events.on('after_user_adds_widget', (model) =>
					record('after', model.get('values').title),
				);
				events.on('widget_sortable_move', () => record('move'));
				events.on('load_panels_data_failed', () => record('invalid'));
				window.jQuery(document).on('open_dialog.siteoriginTest', (event, view) => {
					const kind =
						view instanceof api.dialog.widgets
							? 'pick'
							: view instanceof api.dialog.widget
								? 'edit'
								: 'other';
					log.opened.push([
						kind,
						view.builder === window.activeBoard,
						view.$el.find('.so-panels-dialog').length,
					]);
					view.once('close_dialog', () => log.closed.push(kind));
				});
				wp.hooks.addAction(
					'siteorigin.panels.extensionError',
					'siteorigin-tests/extensions',
					(_error, name) => log.errors.push(name),
				);
				events.once('after_user_adds_widget', () => {
					throw Error('Test extension');
				});
				wp.hooks.addAction(
					'siteorigin.panels.widgetAdded',
					'siteorigin-tests/extensions',
					(view) => {
						const copy = view.model.toJSON();
						copy.values.title = 'Extension scratch value';
					},
				);
			});
			await control(board, 'Two columns').click();
			const state = () => page.evaluate(() => window.builderLog);
			await board.locator('.sop-add-widget').first().click();
			await dialog(page).locator('[data-so-widget="WP_Widget_Text"]').click();
			await control(dialog(page), 'Cancel').click();
			assert.deepEqual((await state()).notices, [['row', true, true]]);
			await addText(page, board, 'Harbour', 'Near the bridge');
			const info = await state();
			assert.deepEqual(info.notices, [
				['row', true, true],
				['before'],
				['added', 'WP_Widget_Text', true, true, true],
				['after', 'Harbour'],
			]);
			assert.deepEqual(info.direct, [true, 1]);
			assert.deepEqual(info.opened, [
				['pick', true, 1],
				['edit', true, 1],
				['pick', true, 1],
				['edit', true, 1],
			]);
			assert.deepEqual(info.closed, ['pick', 'edit', 'pick', 'edit']);
			assert.deepEqual(info.errors, ['after_user_adds_widget']);
			const data = () => page.evaluate(() => window.activeBoard.getData());
			assert.equal((await data()).widgets[0].title, 'Harbour');
			await page.evaluate(() => {
				window.firstCard.model.set('label', 'Original caption');
			});
			await board.getByText('Original caption', { exact: true }).waitFor();
			await board.locator('.sop-card .sop-handle').first().press('Enter');
			await dialog(page).getByRole('combobox', { name: 'Destination' }).selectOption('1');
			await apply(page);
			assert.deepEqual((await state()).notices.at(-1), ['move']);
			assert.equal((await data()).widgets[0].panels_info.cell, 1);
			assert.deepEqual(
				await page.evaluate(() => [
					window.firstCard.model.get('cell'),
					window.firstCard.cell.el.dataset.soColumnIndex,
					window.firstCard.el.isConnected,
					window.activeBoard.model.get('data').widgets[0].panels_info.cell,
				]),
				[1, '1', true, 1],
			);
			await page.evaluate(() => {
				window.firstCard.model.set('label', 'Moved caption');
			});
			await board.getByText('Moved caption', { exact: true }).waitFor();
			await menu(board, 'Moved caption actions', 'Delete widget');
			await control(dialog(page), 'Delete').click();
			await addText(page, board, 'Replacement', 'Still near the bridge.', 1);
			await page.evaluate(() => {
				window.firstCard.model.set('label', 'Stale label');
				window.activeBoard.setData({ grids: 42 });
			});
			assert.deepEqual((await state()).notices.at(-1), ['invalid']);
			const replacement = (await data()).widgets[0];
			assert.equal(replacement.title, 'Replacement');
			assert.notEqual(replacement.panels_info.label, 'Stale label');
		}
	},
);

test(
	'Same-tab clipboard crosses from classic to Gutenberg and restores a Page Builder 2 row only after review',
	{ skip, timeout: 75000 },
	async (t) => {
		const page = await session(t);
		await page.addInitScript(() => {
			window.deviceReads = 0;
			Object.defineProperty(navigator, 'clipboard', {
				configurable: true,
				value: {
					writeText: async () => {
						throw Error('Storage disabled for this test');
					},
					readText: async () => {
						window.deviceReads++;
						throw Error('Permission denied for this test');
					},
				},
			});
		});
		const from = await draft(page);
		await control(from, 'One column').click();
		await addText(page, from, 'From the coast', 'Between sea and mountain.');
		const id = await saveClassic(page);
		await from.locator('.sop-card-main').waitFor();
		const original = (await layout(page)).widgets[0];
		await menu(from, 'Text actions', 'Copy');
		const old = {
			thingType: 'row-model',
			label: 'Old route',
			color_label: 3,
			style: { bottom_margin: '18px' },
			cells: [
				{ weight: 0.3, style: { padding: '8px' }, widgets: [] },
				{
					weight: 0.7,
					widgets: [
						{
							class: 'WP_Widget_Text',
							style: { font_color: '#143c21' },
							widget_id: 'archived',
							values: { title: 'Trail map', text: 'A printed map', filter: true },
						},
					],
				},
			],
		};
		await page.evaluate(
			(row) =>
				localStorage.setItem(
					'panels_clipboard_' + window.panelsOptions.user,
					JSON.stringify(row),
				),
			old,
		);
		let board = await gutenberg(page);
		await insert(page);
		await control(board, 'Two columns').click();
		await menu(board, 'Row 1, Column 2 actions', 'Paste');
		const modal = dialog(page);
		const current = control(modal, 'Use the last item copied in this editor');
		const previous = control(modal, 'Review the Page Builder 2 clipboard');
		await current.waitFor();
		assert.equal(await page.evaluate(() => window.deviceReads), 0);
		await control(modal, 'Read device clipboard').click();
		await modal.getByText(/Clipboard access is unavailable/).waitFor();
		assert.equal(await page.evaluate(() => window.deviceReads), 1);
		await current.click();
		const data = async () => (await getBlocks(page))[0].attributes.panelsData;
		assert.equal((await data()).widgets.length, 0);
		await apply(page);
		const pasted = (await data()).widgets[0];
		assert.equal(pasted.title, original.title);
		assert.equal(pasted.panels_info.cell, 1);
		assert.notEqual(pasted.panels_info.widget_id, original.panels_info.widget_id);
		await control(board, 'History').click();
		await modal.getByText('Widget pasted', { exact: true }).waitFor();
		await control(modal, 'Close').last().click();
		await menu(board, 'More layout actions', 'Paste');
		await control(modal, 'Clear saved copy').click();
		assert.equal(await current.count(), 0);
		await previous.click();
		await control(modal, 'Cancel').click();
		assert.equal((await data()).grids.length, 1);
		await menu(board, 'More layout actions', 'Paste');
		await previous.click();
		await apply(page);
		const nextId = await saveBlock(page);
		board = await gutenberg(page, nextId);
		await board.waitFor();
		const content = await data();
		assert.deepEqual(
			content.grid_cells.map((cell) => cell.weight),
			[0.5, 0.5, 0.3, 0.7],
		);
		assert.equal(content.grids[1].label, 'Old route');
		assert.equal(content.grids[1].style.bottom_margin, '18px');
		assert.equal(content.widgets[1].panels_info.style.font_color, '#143c21');
		assert.equal(content.widgets[1].title, 'Trail map');
		assert.equal(content.widgets[1].panels_info.grid, 1);
		assert.notEqual(content.widgets[1].panels_info.widget_id, 'archived');
		assert.deepEqual(
			await page.evaluate(() =>
				JSON.parse(localStorage.getItem('panels_clipboard_' + window.panelsOptions.user)),
			),
			old,
		);
		assert.equal((await post(page, id)).status, 'draft');
		if (await board.locator('.sop-preview-edit').count())
			await board.locator('.sop-preview-edit').click();
		await menu(board, 'More layout actions', 'Paste');
		await previous.waitFor();
		assert.equal(await current.count(), 0);
	},
);

test(
	'Column and row controls move styled groups, copy into another editor and leave a usable source',
	{ skip, timeout: 75000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		const original = {
			grids: [{ cells: 2 }, { cells: 1 }],
			grid_cells: [
				{ grid: 0, index: 0, weight: 0.3, style: { padding: '7px', class: 'ridge' } },
				{ grid: 0, index: 1, weight: 0.7, style: { padding: '17px' } },
				{ grid: 1, index: 0, weight: 1 },
			],
			widgets: ['Creek', 'Hill', 'Lake'].map((title, n) => ({
				title,
				text: 'View from the ' + title,
				filter: true,
				panels_info: {
					grid: 0,
					cell: n < 2 ? 0 : 1,
					id: n,
					class: 'WP_Widget_Text',
					widget_id: 'route-' + n,
					style: { font_color: '#115577' },
				},
			})),
		};
		await page.evaluate((data) => window.soPanelsBuilderView.setData(data), original);
		const at = (row, column) => 'Row ' + row + ', Column ' + column + ' actions';
		const modal = dialog(page);
		const select = (name, index) =>
			modal.getByRole('combobox', { name, exact: true }).selectOption(String(index));
		const titles = (data) => data.widgets.map((widget) => widget.title);
		const ids = (data) => data.widgets.map((widget) => widget.panels_info.widget_id);
		await menu(board, at(1, 1), 'Move column…');
		await select('Position', 1);
		await apply(page);
		const moved = await layout(page);
		assert.deepEqual(titles(moved), ['Lake', 'Creek', 'Hill']);
		assert.deepEqual(
			moved.grid_cells.map((item) => item.weight),
			[0.7, 0.3, 1],
		);
		assert.deepEqual(moved.grid_cells[1].style, original.grid_cells[0].style);
		await menu(board, at(1, 2), 'Duplicate column');
		const doubled = await layout(page);
		assert.deepEqual(titles(doubled), ['Lake', 'Creek', 'Hill', 'Creek', 'Hill']);
		assert.equal(new Set(ids(doubled)).size, 5);
		await menu(board, at(1, 3), 'Delete column');
		await control(modal, 'Cancel').click();
		assert.deepEqual(await layout(page), doubled);
		await menu(board, at(1, 3), 'Delete column');
		await control(modal, 'Delete').click();
		assert.deepEqual(titles(await layout(page)), titles(moved));
		await control(board, 'Undo').click();
		assert.deepEqual(await layout(page), doubled);
		await control(board, 'Undo').click();
		assert.deepEqual(await layout(page), moved);
		await menu(board, at(1, 1), 'Move column…');
		await select('Destination', 1);
		await select('Position', 0);
		await apply(page);
		const across = await layout(page);
		assert.deepEqual(
			across.grids.map((row) => row.cells),
			[1, 2],
		);
		assert.deepEqual(titles(across), titles(original));
		assert.equal(across.widgets[2].panels_info.grid, 1);
		await menu(board, at(1, 1), 'Move column…');
		await select('Destination', 2);
		await modal.getByText('Row 1 will keep one empty column.').waitFor();
		await apply(page);
		const newRow = await layout(page);
		assert.deepEqual(
			newRow.grids.map((row) => row.cells),
			[1, 2, 1],
		);
		assert.deepEqual(
			newRow.widgets.map((w) => w.panels_info.grid),
			[1, 2, 2],
		);
		await menu(board, 'Row 3 actions', 'Move row to…');
		await select('Position', 0);
		await apply(page);
		const first = await layout(page);
		assert.deepEqual(
			first.grids.map((row) => row.cells),
			[1, 1, 2],
		);
		assert.deepEqual(ids(first), ids(original));
		assert.deepEqual(first.grid_cells[0].style, original.grid_cells[0].style);
		await saveClassic(page);
		await menu(board, at(1, 1), 'Copy column');
		const destination = await gutenberg(page);
		await insert(page);
		await control(destination, 'Two columns').click();
		await menu(destination, at(1, 1), 'Paste');
		await control(modal, 'Use the last item copied in this editor').click();
		await modal.getByText('Column with 2 widgets').waitFor();
		assert.equal(await modal.getByRole('combobox', { name: 'Position' }).inputValue(), '1');
		const data = async () => (await getBlocks(page))[0].attributes.panelsData;
		assert.equal((await data()).widgets.length, 0);
		await apply(page);
		const pasted = await data();
		assert.deepEqual(titles(pasted), ['Creek', 'Hill']);
		assert.equal(pasted.grids[0].cells, 3);
		assert.deepEqual(
			pasted.widgets.map((w) => w.panels_info.cell),
			[1, 1],
		);
		assert.ok(ids(pasted).every((id) => !ids(original).includes(id)));
		assert.equal(pasted.grid_cells[1].style.padding, '7px');
		await menu(destination, at(1, 3), 'Paste');
		await control(modal, 'Use the last item copied in this editor').click();
		await select('Destination', 1);
		await apply(page);
		const saved = await saveBlock(page);
		await gutenberg(page, saved);
		const restored = await data();
		assert.deepEqual(titles(restored), ['Creek', 'Hill', 'Creek', 'Hill']);
		assert.equal(new Set(ids(restored)).size, 4);
		assert.deepEqual(
			restored.widgets.map((w) => w.panels_info.grid),
			[0, 0, 1, 1],
		);
		assert.equal(restored.grid_cells[3].style.padding, '7px');
	},
);

test(
	'Widgets Bundle visual editor captures the final keystroke and preserves original HTML in both editors',
	{ skip, timeout: 75000 },
	async (t) => {
		const page = await session(t);
		for (const block of [false, true]) {
			let board = block ? await gutenberg(page) : await draft(page);
			const enabled = await page.evaluate(() =>
				window.SiteOriginWidgets?.hasWidget('SiteOrigin_Widget_Editor_Widget'),
			);
			if (!enabled)
				return t.skip(
					'Activate SiteOrigin Editor in Widgets Bundle to exercise the visual editor.',
				);
			if (block) await insert(page);
			await control(board, 'One column').click();
			await board.locator('.sop-add-widget').first().click();
			await dialog(page)
				.locator('[data-so-widget="SiteOrigin_Widget_Editor_Widget"]')
				.click();
			const rich = dialog(page).locator('[data-field="text"] .sowb-rich-editor');
			const html = control(rich, 'HTML');
			const editor = rich.locator('textarea');
			await html.click();
			const original = '<p>Black <em>oystercatcher</em></p>';
			await editor.fill(original);
			await control(rich, 'Visual').click();
			const body = rich.frameLocator('.sowb-visual iframe').locator('body');
			await body.getByText('oystercatcher').waitFor();
			await body.click();
			await page.keyboard.press('Control+End');
			await page.keyboard.type(' off the rocks');
			await apply(page);
			const value = async () => {
				const layoutData = block
					? (await getBlocks(page))[0].attributes.panelsData
					: await layout(page);
				return layoutData.widgets[0].text;
			};
			await board.locator('.sop-card-main').waitFor();
			assert.match(await value(), /off the rocks/);
			await board.locator('.sop-card-main').click();
			await html.click();
			const source = '<p>  Morning <strong>light</strong>  </p>' + '\n\n' + '[gull id="73"]';
			await editor.fill(source);
			await apply(page);
			assert.equal(await value(), source);
			if (block) board = await gutenberg(page, await saveBlock(page));
			else await saveClassic(page);
			await board.waitFor();
			assert.equal(await value(), source);
			if (await board.locator('.sop-preview-edit').count())
				await board.locator('.sop-preview-edit').click();
			await board.locator('.sop-card-main').click();
			await control(rich, 'Visual').click();
			await body.getByText('light').waitFor();
			await html.click();
			assert.equal(
				await editor.inputValue(),
				source,
				'An untouched visual tab must not normalize source markup',
			);
			await apply(page);
			assert.equal(await value(), source);
		}
	},
);

test(
	'Gutenberg moves across Layout blocks share one WordPress undo and a changed destination cancels the transfer',
	{ skip, timeout: 70000 },
	async (t) => {
		const page = await session(t);
		let board = await gutenberg(page);
		const sample = (title) => ({
			grids: [{ cells: 1 }],
			grid_cells: [{ grid: 0, index: 0, weight: 1, style: { padding: '6px' } }],
			widgets: [
				{
					title,
					text: 'View from the ' + title,
					filter: true,
					panels_info: {
						grid: 0,
						cell: 0,
						id: 0,
						class: 'WP_Widget_Text',
						widget_id: 'route-' + title,
						style: { font_color: '#115577' },
					},
				},
			],
		});
		await page.evaluate(
			({ first, second, name }) => {
				wp.data.dispatch('core/editor').editPost({ title: 'Between layouts' });
				wp.data
					.dispatch('core/block-editor')
					.insertBlocks([
						wp.blocks.createBlock(name, { panelsData: first, builder_id: 'trail' }),
						wp.blocks.createBlock('core/paragraph', { content: 'Interlude' }),
						wp.blocks.createBlock(name, { panelsData: second, builder_id: 'road' }),
					]);
			},
			{ first: sample('Hill'), second: sample('Sea'), name: blockName },
		);
		const blocks = async () => (await getBlocks(page)).filter((b) => b.name === blockName);
		const summarize = async () =>
			(await blocks()).map((b) => b.attributes.panelsData.widgets.map((w) => w.title));
		const modal = dialog(page);
		const choices = modal.getByRole('combobox', { name: 'Layout block', exact: true });
		async function choose(controlName, item) {
			await menu(board, controlName, item);
			assert.equal(await choices.locator('option').count(), 2);
			await choices.selectOption({ index: 1 });
		}
		const edit = async () => {
			await board.waitFor();
			if (await board.locator('.sop-preview-edit').count())
				await board.locator('.sop-preview-edit').click();
		};
		const undo = async () => page.evaluate(() => wp.data.dispatch('core/editor').undo());
		const original = [['Hill'], ['Sea']];
		await edit();
		await choose('Text actions', 'Move to…');
		assert.deepEqual(await summarize(), original);
		await apply(page);
		assert.deepEqual(await summarize(), [[], ['Sea', 'Hill']]);
		await undo();
		assert.deepEqual(await summarize(), original);
		await page.evaluate(() => wp.data.dispatch('core/editor').redo());
		assert.deepEqual(await summarize(), [[], ['Sea', 'Hill']]);
		await undo();

		await choose('Row 1, Column 1 actions', 'Move column…');
		await modal.getByRole('checkbox', { name: 'Keep a copy in this layout' }).check();
		await apply(page);
		assert.deepEqual(await summarize(), [['Hill'], ['Sea', 'Hill']]);
		const copied = (await blocks())[1].attributes.panelsData;
		assert.equal(copied.grids[0].cells, 2);
		assert.equal(copied.grid_cells[1].style.padding, '6px');
		assert.notEqual(copied.widgets[1].panels_info.widget_id, 'route-Hill');
		await undo();
		assert.deepEqual(await summarize(), original);
		await choose('Row 1 actions', 'Move row to…');
		const destination = (await blocks())[1].clientId;
		await page.evaluate(
			({ id, data }) => {
				wp.data
					.dispatch('core/block-editor')
					.updateBlockAttributes(id, { panelsData: data });
			},
			{ id: destination, data: sample('Bay') },
		);
		await apply(page);
		await modal.getByText(/could not be updated together/).waitFor();
		assert.deepEqual(await summarize(), [['Hill'], ['Bay']]);
		await control(modal, 'Cancel').click();
		await choose('Row 1 actions', 'Move row to…');
		await modal.getByRole('combobox', { name: 'Position' }).selectOption('0');
		await apply(page);
		assert.deepEqual(await summarize(), [[], ['Hill', 'Bay']]);
		assert.equal((await blocks())[0].attributes.panelsData.grids.length, 0);
		await undo();
		assert.deepEqual(await summarize(), [['Hill'], ['Bay']]);
		await page.evaluate(() => wp.data.dispatch('core/editor').redo());
		const id = await saveBlock(page);
		board = await gutenberg(page, id);
		await board.waitFor();
		assert.equal((await getBlocks(page))[1].attributes.content, 'Interlude');
		assert.deepEqual(
			(await blocks()).map((block) => block.attributes.builder_id),
			['trail', 'road'],
		);
		assert.deepEqual(await summarize(), [[], ['Hill', 'Bay']]);
		assert.equal(
			(await blocks())[1].attributes.panelsData.widgets[0].panels_info.widget_id,
			'route-Hill',
		);
	},
);

test(
	'Live editor keeps real CSS breakpoints on narrow RTL screens, including keyboard and passive embed controls',
	{ skip, timeout: 75000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await control(board, 'Two columns').click();
		await addText(page, board, 'Ocean trails', 'Leave early and follow the coast.');
		await addText(page, board, 'Mountain path', 'Look back over the bay.', 1);
		await page.evaluate(() => {
			document.documentElement.dir = 'rtl';
			document.body.classList.add('rtl');
		});
		let embeds = 0;
		await page.route(url('wp-content/pb-embed-demo/'), async (route) => {
			embeds++;
			await route.abort();
		});
		await page.route(previewRequest, async (route) => {
			const response = await route.fetch();
			const data = await response.json();
			data.html = data.html.replace(
				'Look back over the bay.',
				'Look back over the bay.<iframe width="600" height="320" title="Coast map" src="' +
					url('wp-content/pb-embed-demo/') +
					'"></iframe>',
			);
			await route.fulfill({ response, json: data });
		});
		await control(board, 'Live editor').click();
		const modal = dialog(page);
		const frame = page.frameLocator('iframe.sop-frame');
		const element = modal.locator('iframe.sop-frame');
		const embed = frame.locator('[data-so-embed]');
		await embed.waitFor();
		assert.match(await embed.innerText(), /Coast map/);
		assert.equal(await frame.locator('iframe').count(), 0);
		assert.equal(await frame.locator('html').getAttribute('dir'), 'rtl');
		assert.ok(await frame.locator('html').getAttribute('lang'));
		const measure = async (width) => {
			await page.waitForFunction((width) => {
				const frame = document.querySelector('iframe.sop-frame');
				const holder = frame?.parentElement;
				return (
					frame?.contentWindow?.innerWidth === width &&
					frame.getBoundingClientRect().height > 30 &&
					Math.abs(
						frame.getBoundingClientRect().width - Math.min(width, holder.clientWidth),
					) <= 1
				);
			}, width);
			const sized = await element.evaluate((frame) => {
				const boxes = Array.from(
					frame.contentDocument.querySelectorAll('.panel-grid-cell'),
					(el) => el.getBoundingClientRect(),
				);
				const host = frame.closest('.sop-dialog');
				return {
					stacked: boxes[0].top < boxes[1].top,
					overflow: host.scrollWidth - host.clientWidth,
				};
			});
			assert.ok(sized.overflow <= 1);
			return sized;
		};
		assert.equal((await measure(1280)).stacked, false);
		await page.setViewportSize({ width: 320, height: 560 });
		assert.equal((await measure(1280)).stacked, false);
		await control(modal, 'Mobile').click();
		assert.equal((await measure(390)).stacked, true);
		await control(modal, 'Tablet').click();
		await measure(820);
		const fit = control(modal, 'Fit preview to window');
		await fit.click();
		assert.equal(await element.evaluate((el) => el.getBoundingClientRect().width), 820);
		assert.equal(
			await element.evaluate(
				(el) => el.parentElement.scrollWidth > el.parentElement.clientWidth,
			),
			true,
		);
		await fit.click();
		await control(modal, 'Mobile').click();
		await control(modal, 'Toggle editing panel').click();
		await measure(390);
		await embed.click();
		assert.equal(await textbox(page, 'Title').inputValue(), 'Mountain path');
		await control(dialog(page), 'Cancel').click();
		await frame.getByRole('button', { name: /Edit widget 1/ }).press('Space');
		assert.equal(await textbox(page, 'Title').inputValue(), 'Ocean trails');
		await control(dialog(page), 'Cancel').click();
		await frame.getByRole('button', { name: /Edit widget 1/ }).press('Escape');
		await board.waitFor();
		assert.equal(await element.count(), 0);
		assert.equal(embeds, 0);
	},
);

test(
	'Only nested panes accept the historical JSON empty string across import, history and clipboard',
	{ skip, timeout: 80000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		const modal = dialog(page);
		const source = await form(page).inputValue();
		for (const raw of ['', '""', null, 'null']) {
			assert.deepEqual(
				await page.evaluate((value) => {
					const view = window
						.jQuery('.siteorigin-panels-data-field')
						.first()
						.data('builder');
					view.model.loadPanelsData(value);
					return [view.model.loadFailed, view.model.getPanelsData()];
				}, raw),
				[true, null],
			);
			await control(board.locator('.so-panels-load-failed-notice'), 'Dismiss').click();
			assert.equal(await form(page).inputValue(), source);
			assert.equal(await form(page).isDisabled(), true);
		}
		await control(board, 'History').click();
		assert.equal(await modal.locator('.sop-history__list button').count(), 1);
		await modal.getByText('Current', { exact: true }).waitFor();
		await modal.getByText('The layout was empty at this point.').waitFor();
		await control(modal, 'Close').last().click();
		const outer = {
			grids: [{ cells: 1 }],
			grid_cells: [{ grid: 0, index: 0, weight: 1 }],
			widgets: [
				{
					panels_data: '""',
					builder_id: 'route-example',
					panels_info: {
						class: 'SiteOrigin_Panels_Widgets_Layout',
						label: 'Routes',
						widget_id: 'routes',
						grid: 0,
						cell: 0,
						id: 0,
					},
				},
			],
		};
		await page.evaluate(
			(data) =>
				wp.hooks.addFilter(
					'siteorigin.panels.libraryActions',
					'editor-test/nested-empty',
					(_, { onImport }) =>
						wp.element.createElement(
							'button',
							{ type: 'button', onClick: () => onImport(data) },
							'Import route',
						),
				),
			outer,
		);
		await menu(board, 'More layout actions', 'Layouts and import');
		await control(modal, 'Import route').click();
		await apply(page);
		const item = board.locator('.sop-card-main');
		const nested = modal.locator('[data-so-editor="field"]').first();
		async function openBlank(index) {
			await item.nth(index).click();
			await control(nested, 'One column').waitFor();
			assert.equal(await modal.locator('.so-panels-load-failed-notice').count(), 0);
		}
		await openBlank(0);
		await control(modal, 'Cancel').click();
		assert.equal((await layout(page)).widgets[0].panels_data, '""');
		await control(board, 'History').click();
		await modal.getByText('Original', { exact: true }).click();
		await modal.getByText('The layout was empty at this point.').waitFor();
		await control(modal, 'Restore').click();
		assert.equal((await layout(page)).widgets.length, 0);
		await control(board, 'Undo').click();
		await openBlank(0);
		await control(modal, 'Cancel').click();
		await menu(board, 'Routes actions', 'Copy');
		await menu(board, 'Routes actions', 'Paste below');
		await control(modal, 'Use the last item copied in this editor').click();
		await apply(page);
		await openBlank(1);
		await control(nested, 'One column').click();
		await addText(page, nested, 'Winter walks', 'The path to the rocks.');
		await apply(page);
		await saveClassic(page);
		await item.first().waitFor();
		assert.equal(await item.count(), 2);
		await openBlank(0);
		await control(modal, 'Cancel').click();
		const saved = await layout(page);
		const parse = (value) => (typeof value === 'string' ? JSON.parse(value) : value);
		assert.equal(parse(saved.widgets[1].panels_data).widgets[0].title, 'Winter walks');
		await menu(board, 'Row 1 actions', 'Delete row');
		await control(modal, 'Delete').click();
		await control(board, 'History').click();
		await modal.getByText('Original', { exact: true }).click();
		await control(modal, 'Restore').click();
		assert.deepEqual(await layout(page), saved);
		await item.last().click();
		await nested.getByText('Winter walks', { exact: true }).waitFor();
	},
);
test(
	'A broken inner layout retains all seven original widget records after copy and paste',
	{ skip, timeout: 50000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		const inner = {
			grids: [{ cells: 1 }],
			grid_cells: [{ grid: 0, index: 0, weight: 1 }],
			widgets: Array.from({ length: 7 }, (_, i) => ({
				text: 'Stop ' + i,
				panels_info: { class: 'WP_Widget_Text', grid: i === 2 ? 15 : 0, cell: 0, id: i },
			})),
		};
		const outer = {
			grids: [{ cells: 1 }],
			grid_cells: [{ grid: 0, index: 0, weight: 1 }],
			widgets: [
				{
					panels_data: inner,
					builder_id: 'river',
					panels_info: {
						class: 'SiteOrigin_Panels_Widgets_Layout',
						label: 'River',
						grid: 0,
						cell: 0,
						id: 0,
					},
				},
			],
		};
		await page.evaluate((data) => window.soPanelsBuilderView.setData(data), outer);
		const modal = dialog(page);
		const cards = board.locator('.sop-card-main');
		async function inspect(index) {
			await cards.nth(index).click();
			await modal.locator('.so-panels-load-failed-notice').waitFor();
			assert.equal(await modal.locator('.sop-card-main').count(), 0);
			assert.equal(await modal.locator('.sop-main-actions .sop-primary').count(), 0);
			const received = page.waitForEvent('download');
			await control(modal, 'Download original data').click();
			assert.deepEqual(
				JSON.parse(await readFile(await (await received).path(), 'utf8')),
				inner,
			);
			await control(modal, 'Close').last().click();
		}
		await inspect(0);
		await menu(board, 'River actions', 'Copy');
		await menu(board, 'River actions', 'Paste below');
		await control(modal, 'Use the last item copied in this editor').click();
		await apply(page);
		await inspect(1);
		assert.deepEqual(
			(await layout(page)).widgets.map((item) => item.panels_data),
			[inner, inner],
		);
	},
);

test(
	'Compact dialog search, RTL arrows and responsive style resets preserve settings from unavailable extensions',
	{ skip, timeout: 71000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		const modal = dialog(page);
		const search = modal.getByRole('searchbox').first();
		const geometry = async (select) =>
			select.evaluate((el) => {
				const style = getComputedStyle(el);
				const size = parseFloat(style.backgroundSize) || 0;
				const padding = parseFloat(style.paddingInlineEnd);
				const rtl = style.direction === 'rtl';
				return {
					arrow: style.backgroundImage !== 'none',
					fits: size + 9 <= padding,
					side: rtl
						? style.backgroundPositionX === '9px'
						: style.backgroundPositionX.includes('100%'),
					padding,
					overflow: el.offsetWidth - el.parentElement.clientWidth,
				};
			});
		await menu(board, 'More layout actions', 'Layouts and import');
		assert.equal(await search.evaluate((el) => el.offsetHeight), 32);
		await control(modal, 'Cancel').click();
		await control(board, 'Two columns').click();
		const prefix = 'widget-categories[5]';
		const html =
			'<label>Region<select class="widefat" name="' +
			prefix +
			'[region]"><option value="coast">Along the Cape Peninsula</option></select></label>' +
			'<select aria-label="Seasons" multiple name="' +
			prefix +
			'[season][]"><option>Winter</option></select>';
		await page.route(/siteorigin-panels\/v3\/form\b/, (route) =>
			route.fulfill({ json: { prefix, html } }),
		);
		await board.locator('.sop-add-widget').first().click();
		assert.equal(await search.evaluate((el) => el.offsetHeight), 32);
		await modal.locator('[data-so-widget="WP_Widget_Categories"]').click();
		const option = modal.getByRole('combobox', { name: 'Region' });
		const multiple = modal.getByRole('listbox', { name: 'Seasons' });
		for (const dir of ['ltr', 'rtl']) {
			await page.evaluate((dir) => {
				document.documentElement.dir = dir;
			}, dir);
			const single = await geometry(option);
			assert.ok(single.arrow && single.fits && single.side, JSON.stringify(single));
			const multi = await geometry(multiple);
			assert.equal(multi.arrow, false);
			assert.equal(multi.padding, 8);
		}
		await control(modal, 'Cancel').click();
		const keep = { hidden_option: 'keep', extension_opaque: { values: [3, 'river'] } };
		const style = {
			...keep,
			background_image_size: 'extra_wide',
			padding: '9px',
			tablet_padding: '3%',
			mobile_padding: '6px',
			box_shadow: true,
			box_shadow_offset_horizontal: '10px',
		};
		await page.evaluate((style) => {
			wp.hooks.addFilter('siteorigin.panels.styleFields', 'editor-test/sizing', (fields) => ({
				...fields,
				hidden_option: { type: 'hidden' },
				background_image_size: {
					...fields.background_image_size,
					options: {
						...fields.background_image_size.options,
						extra_wide: 'Cape Peninsula original panoramic photograph '.repeat(10),
					},
				},
			}));
			const view = window.soPanelsBuilderView;
			const data = view.getData();
			data.grids[0].style = style;
			view.setData(data);
		}, style);
		await control(board, 'Styles for Row 1').click();
		await search.fill('Background image size');
		const imageSize = modal.locator('[data-so-style-field="background_image_size"] select');
		assert.equal(await imageSize.inputValue(), 'extra_wide');
		for (const width of [1280, 360]) {
			await page.setViewportSize({ width, height: 850 });
			assert.ok((await geometry(imageSize)).overflow <= 1);
			assert.ok(await modal.evaluate((el) => el.scrollWidth <= el.clientWidth + 1));
		}
		await control(modal, 'Reset styles').click();
		await control(modal, 'Cancel').click();
		assert.equal(await imageSize.inputValue(), 'extra_wide');
		await control(modal, 'Reset styles').click();
		await control(modal, 'Reset styles').click();
		await apply(page);
		assert.deepEqual((await layout(page)).grids[0].style, keep);
		await control(board, 'Undo').click();
		assert.deepEqual((await layout(page)).grids[0].style, style);
	},
);

test(
	'Live edits match a fresh renderer after structural changes, responsive styling and zero-gap resizing',
	{ skip, timeout: 92000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		const content = {
			grids: [
				{ cells: 2, style: { gutter: '24px', padding: '8px' } },
				{ cells: 1, style: { background: '#f4f3f2' } },
			],
			grid_cells: [
				{ grid: 0, index: 0, weight: 0.5 },
				{ grid: 0, index: 1, weight: 0.5 },
				{ grid: 1, index: 0, weight: 1 },
			],
			widgets: ['Creek', 'Bay', 'Rock'].map((title, index) => ({
				title,
				text: 'Visit ' + title + ' at noon.',
				filter: true,
				panels_info: {
					label: title,
					class: 'WP_Widget_Text',
					grid: index === 2 ? 1 : 0,
					cell: index === 1 ? 1 : 0,
					id: index,
					widget_id: 'trail-' + index,
					style: { padding: '5px' },
				},
			})),
		};
		await page.evaluate((data) => window.soPanelsBuilderView.setData(data), content);
		await control(board, 'Live editor').click();
		const live = page.locator('.sop-live-editor'),
			frame = page.locator('iframe.sop-frame');
		const modal = dialog(page);
		async function fresh() {
			await frame.waitFor();
			await page.waitForFunction(
				() =>
					document.querySelector('iframe.sop-frame')?.getAttribute('aria-busy') ===
					'false',
			);
			const data = await layout(page);
			const state = await frame.evaluate(async (el, panelsData) => {
				const response = await wp.apiFetch({
					path: '/siteorigin-panels/v3/preview',
					method: 'POST',
					data: { postId: SiteOriginPanelsConfig.postId, panelsData },
				});
				const doc = el.contentDocument;
				const root = doc.querySelector('main[data-so-preview]').cloneNode(true);
				root.querySelectorAll('[data-so-edit]').forEach((node) =>
					['role', 'tabindex', 'data-so-edit', 'aria-label'].forEach((name) =>
						node.removeAttribute(name),
					),
				);
				const template = doc.createElement('template');
				template.innerHTML = response.html;
				const generated = doc.querySelector('style[data-so-managed]').textContent;
				const incoming = template.innerHTML,
					actual = root.innerHTML;

				return {
					cssMatches: generated === response.css,
					markupMatches: actual === incoming,
					editable: Array.from(doc.querySelectorAll('[data-so-edit]'), (node) =>
						Number(node.dataset.soEdit),
					),
				};
			}, data);
			assert.deepEqual(state, {
				cssMatches: true,
				markupMatches: true,
				editable: data.widgets.map((_, index) => index),
			});
		}
		const preview = page.frameLocator('iframe.sop-frame');
		await preview.getByText('Creek', { exact: true }).waitFor();
		await fresh();
		const field = (key) => modal.locator('[data-so-style-field="' + key + '"]');
		await control(live, 'Styles for Row 1').click();
		await modal.getByRole('searchbox').fill('Column gap');
		await field('gutter').getByRole('textbox').fill('0px');
		await modal.getByRole('searchbox').fill('padding');
		for (const [name, value] of [
			['padding', '17px'],
			['tablet_padding', '11px'],
			['mobile_padding', '7px'],
		])
			await field(name).getByRole('textbox').fill(value);
		await modal.getByRole('searchbox').fill('Column order');
		await field('collapse_order').getByRole('combobox').selectOption('right-top');
		await apply(page);
		await fresh();
		const style = (await layout(page)).grids[0].style;
		assert.deepEqual(
			[
				style.gutter,
				style.padding,
				style.tablet_padding,
				style.mobile_padding,
				style.collapse_order,
			],
			['0px', '17px', '11px', '7px', 'right-top'],
		);
		await control(modal, 'Mobile').click();
		const position = async () =>
			preview
				.locator('.so-panel[data-so-edit]')
				.evaluateAll((items) => items.map((item) => item.getBoundingClientRect().top));
		await page.waitForFunction(
			() => document.querySelector('iframe.sop-frame')?.contentWindow.innerWidth === 390,
		);
		const mobile = await position();
		assert.ok(
			mobile[1] < mobile[0],
			'The right column appears above the left on narrow screens',
		);
		await control(modal, 'Desktop').click();
		await control(live, 'Edit Row 1').click();
		await modal.getByRole('separator').first().press('Shift+ArrowRight');
		await apply(page);
		assert.equal((await layout(page)).grid_cells[0].weight, 0.55);
		await fresh();
		await menu(live, 'Creek actions', 'Move to…');
		await modal.getByRole('combobox', { name: 'Destination' }).selectOption('1');
		await apply(page);
		await fresh();
		const moved = preview.locator('[data-so-edit="1"]');
		await moved.press('Enter');
		assert.equal(await textbox(page, 'Title').inputValue(), 'Creek');
		await textbox(page, 'Title').fill('Upper creek');
		await apply(page);
		await fresh();
		await preview.getByText('Upper creek', { exact: true }).waitFor();
		await menu(live, 'Bay actions', 'Duplicate');
		await fresh();
		await control(live, 'Undo').click();
		await fresh();
		await menu(live, 'Bay actions', 'Widget styles');
		await modal.getByRole('searchbox').fill('Padding');
		await field('padding').getByRole('textbox').fill('13px');
		await apply(page);
		await fresh();
		await menu(live, 'Row 1, Column 2 actions', 'Column styles');
		await modal.getByRole('searchbox').fill('Padding');
		await field('padding').getByRole('textbox').fill('14px');
		await apply(page);
		await fresh();
		await menu(live, 'Row 1 actions', 'Move down');
		await fresh();
		await menu(live, 'Row 1 actions', 'Duplicate row');
		await fresh();
		await menu(live, 'Row 2 actions', 'Delete row');
		await control(modal, 'Delete').click();
		await fresh();
		await addText(page, live, 'Another path', 'A route along the shore.', 1);
		await fresh();
		await menu(live, 'Bay actions', 'Delete widget');
		await control(modal, 'Delete').click();
		await fresh();
		const final = (await layout(page)).widgets;
		assert.deepEqual(
			final.map((widget) => widget.title),
			['Rock', 'Another path', 'Upper creek'],
		);
		await preview.getByText('Upper creek', { exact: true }).click();
		assert.equal(await textbox(page, 'Title').inputValue(), 'Upper creek');
	},
);
