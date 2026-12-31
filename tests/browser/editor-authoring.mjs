import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readFile } from 'node:fs/promises';
import { session, skip } from './session.mjs';
import { keepControl } from './editor-ime.mjs';
import './editor-locked.mjs';
import './editor-files.mjs';
import {
	blockName,
	control,
	dialog,
	focused,
	textbox,
	apply,
	form,
	layout,
	draft,
	saveClassic,
	addText,
	menu,
	gutenberg,
	getBlocks,
	isolatedClipboard,
	post,
	insert,
	saveBlock,
} from './editor-page.mjs';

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
		assert.equal(download.suggestedFilename(), 'builder-browser-test.json');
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
		// A delayed preview must not move Insert from under a pointer
		// between pressing down and releasing the button.
		const preview = /siteorigin-panels(?:%2f|\/)v3(?:%2f|\/)preview\b/i;
		let release;
		const hold = new Promise((resolve) => (release = resolve));
		await page.route(
			preview,
			async (route) => {
				if (new URL(route.request().url()).origin !== new URL(page.url()).origin)
					return route.abort();
				const response = await route.fetch({ maxRedirects: 0 });
				await hold;
				await route.fulfill({ response });
			},
			{ times: 1 },
		);
		await dialog(page).locator('.sop-starter').click();
		const submit = control(dialog(page), 'Insert');
		try {
			await submit.click({ trial: true });
			const box = await submit.boundingBox();
			await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
			await page.mouse.down();
		} finally {
			release();
		}
		await dialog(page)
			.frameLocator('.sop-frame')
			.getByText('Make room for the outdoors')
			.waitFor();
		assert.equal(await form(page).isDisabled(), true);
		await page.mouse.up();
		await submit.waitFor({ state: 'hidden', timeout: 3000 });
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

for (const surface of ['Classic', 'Live Editor', 'Gutenberg']) {
	test(
		surface + ' inserts rows below a selection and keeps widget placement through moves',
		{ skip, timeout: 65000 },
		async (t) => {
			const page = await session(t);
			const block = surface === 'Gutenberg';
			const labels = ['Intro', 'Middle', 'End'];
			const panelsData = {
				grids: labels.map((label) => ({ label, cells: 2 })),
				grid_cells: labels.flatMap((_, grid) =>
					[0, 1].map((index) => ({ grid, index, weight: 0.5 })),
				),
				widgets: [
					{
						title: 'After the insert',
						text: 'Keep this in the final row.',
						panels_info: { class: 'WP_Widget_Text', grid: 2, cell: 1, id: 0 },
					},
				],
			};
			let board = block ? await gutenberg(page) : await draft(page);
			if (block) {
				await insert(page, { panelsData });
				await board.waitFor();
				if (await board.locator('.sop-preview-edit').count())
					await board.locator('.sop-preview-edit').click();
			} else {
				await page.evaluate((data) => window.soPanelsBuilderView.setData(data), panelsData);
				await board.locator('.sop-card-main').waitFor();
				await saveClassic(page);
				await board.waitFor();
			}
			if (surface === 'Live Editor') {
				await control(board, 'Live editor').click();
				board = page.locator('.sop-live-editor');
			}
			const toolbar = board.locator('.sop-toolbar');
			const data = async () =>
				block ? (await getBlocks(page))[0].attributes.panelsData : layout(page);
			const order = async () => (await data()).grids.map((item) => item.label);
			const activate = () => control(board, 'Add widget to Middle, Column 2').focus();
			async function row(label) {
				await dialog(page)
					.getByRole('combobox', { name: 'Number of columns' })
					.selectOption('2');
				await textbox(page, 'Row label').fill(label);
				await apply(page);
				await control(board, 'Edit ' + label).waitFor();
			}
			async function widget(grid, cell) {
				await control(toolbar, 'Add widget').click();
				await dialog(page).locator('[data-so-widget="WP_Widget_Text"]').click();
				await textbox(page, 'Title').fill('New card');
				await apply(page);
				const added = (await data()).widgets.find((item) => item.title === 'New card');
				assert.deepEqual([added.panels_info.grid, added.panels_info.cell], [grid, cell]);
				await control(toolbar, 'Undo').click();
			}
			await widget(2, 0);
			const before = await data();
			await activate();
			await control(toolbar, 'Add row').press('Enter');
			await row('Inserted');
			assert.deepEqual(await order(), ['Intro', 'Middle', 'Inserted', 'End']);
			assert.equal((await data()).widgets[0].panels_info.grid, 3);
			await control(toolbar, 'Undo').click();
			assert.deepEqual(await data(), before);
			await control(toolbar, 'Redo').click();
			await widget(2, 0);
			await activate();
			await control(board, 'Move Middle').press('ArrowUp');
			assert.deepEqual(await order(), ['Middle', 'Intro', 'Inserted', 'End']);
			await widget(0, 1);
			await control(board, 'Intro actions').press('Shift+F10');
			await page.getByRole('menuitem', { name: 'Add row below…' }).press('Enter');
			await row('By menu');
			assert.deepEqual(await order(), ['Middle', 'Intro', 'By menu', 'Inserted', 'End']);
			await activate();
			await board.locator('.sop-insert-row').click();
			await row('Last');
			assert.deepEqual(await order(), [
				'Middle',
				'Intro',
				'By menu',
				'Inserted',
				'End',
				'Last',
			]);
		},
	);
}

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
		// Original and the new Restore entry refer to the same snapshot.
		await control(board, 'History').click();
		await dialog(page).getByText('Original', { exact: true }).click();
		assert.ok(await control(dialog(page), 'Restore').isDisabled());
		await control(dialog(page), 'Close').last().click();
		assert.deepEqual(await page.evaluate(() => window.builderChanges), [1, 0]);
		await control(board, 'Undo').click();
		assert.equal((await snapshot()).widgets[0].panels_info.cell, 1);
		await control(board, 'Redo').click();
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

const catalogRequest = /siteorigin-panels(?:%2f|\/)v3(?:%2f|\/)library\b/i;
const catalogSource = (page) => dialog(page).getByRole('combobox', { name: 'Browse layouts' });

test(
	'Layout reviews restore the chosen item after a retry and respect a newer keyboard destination',
	{ skip, timeout: 65000 },
	async (t) => {
		const page = await session(t, { reducedMotion: 'reduce' });
		const board = await gutenberg(page);
		await insert(page);
		await page.evaluate(() => {
			window.SiteOriginPanelsConfig.layoutSources = {
				sample: { title: 'Sample catalog', external: false },
			};
		});
		const source = {
			grids: [{ cells: 1 }],
			grid_cells: [{ grid: 0, weight: 1 }],
			widgets: [],
		};
		let count = 0;
		let resume;
		const pause = new Promise((resolve) => (resume = resolve));
		await page.route(catalogRequest, async (route) => {
			const url = new URL(route.request().url());
			if ((url.searchParams.get('rest_route') || url.pathname).endsWith('/item')) {
				await pause;
				return route.fulfill({ json: { panelsData: source } });
			}
			count++;
			if (count === 1)
				return route.fulfill({ status: 503, json: { message: 'Try again later' } });
			const items = [
				{ id: 'first', title: 'River' },
				{ id: 'trail [海]', title: 'Garden' },
			];
			// The list can change order while its preview is open.
			if (count > 2) items.reverse();
			return route.fulfill({ json: { items, max_num_pages: 1 } });
		});
		const original = await getBlocks(page);
		await menu(board, 'More layout actions', 'Layouts and import');
		const modal = dialog(page);
		const back = control(modal, 'Choose another');
		await catalogSource(page).selectOption('sample');
		await control(modal, 'Retry').press('Enter');
		const choice = (title) =>
			modal.locator('.sop-catalog-item button').filter({ hasText: title });
		await focused(choice('River'));
		const cancel = control(modal, 'Cancel');
		try {
			await choice('Garden').press('Enter');
			await focused(modal.locator('.sop-busy'));
			await cancel.focus();
		} finally {
			resume();
		}
		await back.waitFor();
		await focused(cancel);
		await back.press('Enter');
		await focused(choice('Garden'));

		await catalogSource(page).selectOption('');
		const starter = modal.locator('.sop-starter').nth(1);
		await starter.press('Enter');
		await focused(back);
		await page.keyboard.press('Enter');
		await focused(starter);
		await control(modal, 'Clipboard').press('Enter');
		await modal.locator('textarea.sop-code').fill(JSON.stringify(source));
		const review = control(modal, 'Review before inserting');
		await review.press('Enter');
		await focused(back);
		await page.keyboard.press('Enter');
		await focused(review);
		await cancel.press('Enter');
		await modal.waitFor({ state: 'hidden' });
		assert.deepEqual(await getBlocks(page), original);
	},
);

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
		let resume;
		const pause = new Promise((resolve) => (resume = resolve));
		let disabling = 0;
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
				if (!enabled && ++disabling === 1) {
					await pause;
					return route.fulfill({
						status: 503,
						json: { message: 'Unable to update this preference.' },
					});
				}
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
					categories: { 'so-travel': 'Travel', 'so-local': 'Local' },
					niches: { 'so-hiking': 'Hiking', 'so-cafe': 'Café &amp; market' },
					items: Array.from({ length: 4 }, (_, offset) => ({
						id: 'sample-' + index + '-' + offset,
						type: 'directory-demo',
						title: 'Sample ' + index + ' · ' + offset,
						description: 'Available &amp; ready',
						access: 'Public',
						category: offset === 3 ? 'so-local' : 'so-travel',
						niches: [
							' so-hiking so-cafe',
							' so-cafe',
							' so-hiking',
							['so-hiking', 'so-cafe'],
						][offset],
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
		await control(modal, 'Enable and browse').press('Enter');
		await modal.getByText('Sample 1 · 3', { exact: true }).waitFor();
		const query = modal.getByRole('searchbox', { name: 'Search layouts' });
		await focused(query);
		const category = modal.getByRole('combobox', { name: 'Category', exact: true });
		const hike = modal.getByRole('checkbox', { name: 'Hiking' });
		const cafe = modal.getByRole('checkbox', { name: 'Café & market' });
		const results = () => modal.locator('.sop-catalog-item strong').allTextContents();
		await category.selectOption('so-travel');
		await hike.check();
		assert.deepEqual(await results(), ['Sample 1 · 0', 'Sample 1 · 2']);
		await cafe.check();
		assert.deepEqual(await results(), ['Sample 1 · 0']);
		await modal.getByText('1 layout on this page', { exact: true }).waitFor();
		await category.selectOption('so-local');
		assert.deepEqual(await results(), ['Sample 1 · 3']);
		await control(modal, 'Clear filters').press('Enter');
		await focused(category);
		assert.equal((await results()).length, 4);
		await hike.check();
		assert.deepEqual(requests, [
			['consent', true],
			['list', 1, ''],
		]);
		const next = control(modal, 'Next');
		await next.press('Enter');
		await modal.getByText('Sample 2 · 3', { exact: true }).waitFor();
		await focused(next);
		assert.equal(await modal.locator('.sop-catalog-item').count(), 4);
		assert.equal(await hike.isChecked(), false);
		await cafe.check();
		const chosen = modal
			.locator('.sop-catalog-item button')
			.filter({ hasText: 'Sample 2 · 3' });
		await chosen.press('Enter');
		await focused(control(modal, 'Choose another'));
		await page.keyboard.press('Enter');
		await modal.getByText('Sample 2 · 3', { exact: true }).waitFor();
		await focused(chosen);
		assert.equal(await cafe.isChecked(), true);
		assert.deepEqual(await results(), ['Sample 2 · 0', 'Sample 2 · 1', 'Sample 2 · 3']);
		assert.deepEqual(requests.slice(-2), [
			['item', 'sample-2-3'],
			['list', 2, ''],
		]);
		await query.fill('sun & sea');
		await keepControl(query, [
			{ key: 'Enter', ctrlKey: true, altKey: true },
			{ key: 'Enter', shiftKey: true },
			{ key: 'Enter', metaKey: true },
			{ key: 'Enter', repeat: true },
			{ key: 'Enter', handled: true },
			{ key: 'Enter', keyCode: 229 },
			{ key: 'Enter', isComposing: true },
		]);
		assert.deepEqual(requests.at(-1), ['list', 2, '']);
		await query.press('Enter');
		await modal.getByText('Sample 1 · 3', { exact: true }).waitFor();
		assert.equal(await cafe.isChecked(), false);
		assert.equal((await results()).length, 4);
		assert.deepEqual(requests.at(-1), ['list', 1, 'sun & sea']);
		await next.press('Enter');
		await modal.getByText('Sample 2 · 3', { exact: true }).waitFor();
		await focused(next);
		await page.keyboard.press('Enter');
		await modal.getByText('Sample 3 · 3', { exact: true }).waitFor();
		await focused(control(modal, 'Previous'));
		const disable = control(modal, 'Disable online layouts');
		const before = requests.length;
		try {
			await disable.press('Enter');
			await focused(modal.locator('.sop-busy'));
			assert.equal(await query.count(), 0);
			assert.equal(await control(modal, 'Previous').count(), 0);
			assert.equal(await modal.locator('.sop-catalog-item').count(), 0);
		} finally {
			resume();
		}
		await modal.getByText(/Unable to update this preference/).waitFor();
		await focused(disable);
		assert.equal(await modal.locator('.sop-catalog-item').count(), 0);
		await page.keyboard.press('Enter');
		await control(modal, 'Enable and browse').waitFor();
		await focused(control(modal, 'Enable and browse'));
		assert.deepEqual(requests.slice(before), [
			['consent', false],
			['consent', false],
		]);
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
	'Paste below a columnless row offers a usable destination in Classic and a nested Layout Builder',
	{ skip, timeout: 55000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await isolatedClipboard(page);
		const bare = { cells: 0, label: 'Empty' };
		const original = {
			grids: [{ cells: 1, label: 'Coast' }, bare],
			grid_cells: [{ grid: 0, weight: 1 }],
			widgets: [
				{
					title: 'Bay',
					text: 'Path',
					panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0 },
				},
				{
					panels_info: { class: 'SiteOrigin_Panels_Widgets_Layout', grid: 0, cell: 0 },
					panels_data: { grids: [bare], grid_cells: [], widgets: [] },
				},
			],
		};
		await page.evaluate((data) => window.soPanelsBuilderView.setData(data), original);
		await menu(board, 'Text actions', 'Copy');
		const modal = dialog(page);
		async function review(root, expected) {
			await menu(root, 'Empty actions', 'Paste below');
			await control(modal, 'Use the last item copied in this editor').click();
			const selected = modal
				.getByRole('combobox', { name: 'Destination' })
				.locator('option:checked');
			assert.equal(await selected.textContent(), expected);
		}
		await review(board, 'Coast · Column 1');
		await control(modal, 'Cancel').click();
		assert.deepEqual(await layout(page), original);
		await review(board, 'Coast · Column 1');
		await apply(page);
		assert.equal((await layout(page)).widgets[2].panels_info.grid, 0);
		await control(board, 'Undo').click();
		assert.deepEqual(await layout(page), original);
		await board.locator('.sop-card-main').last().click();
		const child = modal.locator('[data-so-editor="field"]').first();
		await review(child, 'New row at the end');
		await apply(page);
		await child.locator('.sop-card-main').waitFor();
		assert.deepEqual(await layout(page), original);
		await control(child, 'Undo').click();
		assert.equal(await child.locator('.sop-row-label').count(), 1);
		await control(child, 'Redo').click();
		await apply(page);
		const nested = (await layout(page)).widgets[1].panels_data;
		assert.deepEqual(nested.grids[0], bare);
		assert.equal(nested.widgets[0].title, 'Bay');
		assert.equal(nested.widgets[0].panels_info.grid, 1);
		await control(board, 'Undo').click();
		assert.deepEqual(await layout(page), original);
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
						await new Promise((done) => (window.endClipboardRead = done));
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
		const paste = modal.getByRole('textbox', {
			name: 'Paste a copied row, column, widget or layout',
		});
		await focused(paste);
		assert.equal(await page.evaluate(() => window.deviceReads), 0);
		const device = control(modal, 'Read device clipboard');
		await device.press('Enter');
		await focused(modal.locator('.sop-busy'));
		await page.evaluate(() => window.endClipboardRead());
		await modal.getByText(/Clipboard access is unavailable/).waitFor();
		await focused(device);
		assert.equal(await page.evaluate(() => window.deviceReads), 1);
		await current.press('Enter');
		await focused(control(modal, 'Choose another'));
		await page.keyboard.press('Enter');
		await focused(current);
		await page.keyboard.press('Enter');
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
		await control(modal, 'Clear saved copy').press('Enter');
		assert.equal(await current.count(), 0);
		await focused(paste);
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
		// Wait for Gutenberg to paint the two cards in its canvas before
		// inspecting the editor store from the parent document.
		await destination.locator('.sop-card').nth(1).waitFor();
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
		await destination.locator('.sop-card').nth(3).waitFor();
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
	'Export uses the latest edited title and separates Layout blocks inside Groups',
	{ skip, timeout: 50000 },
	async (t) => {
		const page = await session(t);
		const first = await gutenberg(page);
		const sample = (title) => ({
			grids: [{ cells: 1 }],
			grid_cells: [{ grid: 0, weight: 1 }],
			widgets: [
				{
					title,
					text: 'Map',
					panels_info: { class: 'WP_Widget_Text', id: 0, grid: 0, cell: 0 },
				},
			],
		});
		const start = sample('First'),
			nested = sample('Inside');
		await page.evaluate(
			({ name, start, nested }) => {
				window.SiteOriginPanelsConfig.settings['layout-block-default-mode'] = 'edit';
				wp.data.dispatch('core/editor').editPost({ title: 'The coastal path' });
				const create = wp.blocks.createBlock;
				wp.data
					.dispatch('core/block-editor')
					.insertBlocks([
						create(name, { panelsData: start }),
						create('core/group', {}, [
							create('core/paragraph', { content: 'Map' }),
							create(name, { panelsData: nested }),
						]),
					]);
			},
			{ name: blockName, start, nested },
		);
		await first.waitFor();
		const canvas = (await page.locator('iframe[name="editor-canvas"]').count())
			? page.frameLocator('iframe[name="editor-canvas"]')
			: page;
		const second = canvas.locator('[data-so-editor="block"]').nth(1);
		async function check(run, filename, data) {
			const [file] = await Promise.all([page.waitForEvent('download'), run()]);
			// WebKit on macOS returns decomposed accents for downloaded files.
			assert.equal(file.suggestedFilename().normalize('NFC'), filename);
			assert.deepEqual(JSON.parse(await readFile(await file.path(), 'utf8')), data);
		}
		await check(
			() => menu(first, 'More layout actions', 'Export layout'),
			'the-coastal-path-0.json',
			start,
		);
		await page.evaluate(() =>
			wp.data.dispatch('core/editor').editPost({ title: 'Café & 海岸' }),
		);
		await menu(second, 'More layout actions', 'Layouts and import');
		await check(
			() => control(dialog(page), 'Export layout').click(),
			'café-海岸-1-1.json',
			nested,
		);
	},
);

test(
	'Keyboard copy retains both clipboards until the author accepts losing a parent rule',
	{ skip, timeout: 60000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		const visibility = { disable_logged_out: true };
		const data = {
			grids: [{ cells: 2, style: visibility }],
			grid_cells: [
				{ grid: 0, weight: 0.5 },
				{ grid: 0, weight: 0.5 },
			],
			widgets: [0, 1].map((cell) => ({
				title: cell ? 'Carries its own rule' : 'Members only',
				text: 'A route description',
				panels_info: {
					class: 'WP_Widget_Text',
					grid: 0,
					cell,
					id: cell,
					style: cell ? visibility : {},
				},
			})),
		};
		await page.evaluate((value) => window.soPanelsBuilderView.setData(value), data);
		const state = await isolatedClipboard(page);
		const before = await state();
		assert.equal(before.tab.length, 1);
		const stored = await layout(page);
		const modal = dialog(page);
		const trigger = control(board, 'Text actions').first();
		const copy = async (opener, label) => {
			await opener.press('Enter');
			await page.getByRole('menuitem', { name: label, exact: true }).press('Enter');
		};
		const accept = control(modal, 'Copy anyway');
		await copy(trigger, 'Copy');
		await accept.waitFor();
		await modal.getByText(/visibility rules inherited/).waitFor();
		assert.deepEqual(await state(), before);
		await page.keyboard.press('Escape');
		await modal.waitFor({ state: 'hidden' });
		assert.deepEqual(await state(), before);
		assert.ok(await trigger.evaluate((item) => item.ownerDocument.activeElement === item));
		await copy(control(board, 'Row 1, Column 1 actions'), 'Copy column');
		await accept.waitFor();
		await control(modal, 'Cancel').press('Enter');
		await modal.waitFor({ state: 'hidden' });
		assert.deepEqual(await state(), before);
		await copy(trigger, 'Copy');
		await accept.press('Enter');
		await modal.waitFor({ state: 'hidden' });
		const after = await state();
		assert.equal(after.device.length, 2);
		assert.equal(JSON.parse(after.tab[0][1]).value, after.device[1]);
		const item = JSON.parse(after.device[1]);
		assert.equal(item.siteorigin, 'widget');
		assert.equal(item.content.widgets[0].title, 'Members only');
		assert.equal(after.device[1].includes('disable_logged_out'), false);

		// A row keeps its own visibility rules. So does the second widget.
		await copy(control(board, 'Text actions').last(), 'Copy');
		await copy(control(board, 'Row 1 actions'), 'Copy row');
		const { device } = await state();
		assert.equal(device.length, 4);
		assert.deepEqual(JSON.parse(device[2]).content.widgets[0].panels_info.style, visibility);
		assert.deepEqual(JSON.parse(device[3]).content.grids[0].style, visibility);
		assert.deepEqual(await layout(page), stored);
	},
);

test(
	'Clipboard and custom layout actions see current Group, document and nested widget visibility',
	{ skip, timeout: 65000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		const state = await isolatedClipboard(page);
		const initial = await state();
		const parent = await page.evaluate((name) => {
			const row = (widget, klass, style = {}) => ({
				grids: [{ cells: 1 }],
				grid_cells: [{ grid: 0, weight: 1 }],
				widgets: [{ ...widget, panels_info: { class: klass, grid: 0, cell: 0, style } }],
			});
			const inner = row({ title: 'Club walk', text: 'Along the coast' }, 'WP_Widget_Text');
			const outer = row({ panels_data: inner }, 'SiteOrigin_Panels_Widgets_Layout', {
				disable_logged_out: true,
			});
			const create = wp.blocks.createBlock;
			const block = create(name, { panelsData: outer });
			const group = create('core/group', { siteoriginPremium: { disable_logged_in: true } }, [
				block,
			]);
			wp.data.dispatch('core/block-editor').resetBlocks([group]);
			const config = window.SiteOriginPanelsConfig;
			config.contextualActions = {
				builder: { inspect: { title: 'Check inherited visibility', priority: 1 } },
			};
			window.scopeChecks = [];
			window.postRules = [];
			wp.hooks.addFilter(
				'siteorigin.panels.documentVisibilityRules',
				'test/post-audience',
				(rules, { postId }) => {
					if (postId !== wp.data.select('core/editor').getCurrentPostId()) return rules;
					return [...rules, ...window.postRules];
				},
			);
			wp.hooks.addFilter(
				'siteorigin.panels.libraryActions',
				'test/library-audience',
				(content, details) => {
					window.libraryCheck = details.losesInheritedVisibility;
					return content;
				},
			);
			window.SiteOriginPanels.events.on('contextual_menu_action', (details) => {
				if (details.action === 'inspect')
					window.scopeChecks.push([
						details.getTransfer().siteorigin,
						details.losesInheritedVisibility(),
					]);
			});
			return group.clientId;
		}, blockName);
		await board.waitFor();
		if (await board.locator('.sop-preview-edit').count())
			await board.locator('.sop-preview-edit').click();
		const more = (root, action) => menu(root, 'More layout actions', action);
		const inspect = (root) => more(root, 'Check inherited visibility');
		const modal = dialog(page);
		const cancel = async () => {
			await control(modal, 'Copy anyway').waitFor();
			await control(modal, 'Cancel').click();
		};
		const content = async () => (await getBlocks(page))[0].innerBlocks;
		const original = await content();
		await inspect(board);
		await menu(board, 'Row 1 actions', 'Copy row');
		await cancel();
		await more(board, 'Copy layout');
		await cancel();
		await more(board, 'Layouts and import');
		await page.waitForFunction(() => typeof window.libraryCheck === 'function');
		assert.equal(await page.evaluate(() => window.libraryCheck()), true);
		await control(modal, 'Cancel').click();
		await page.evaluate(
			(id) =>
				wp.data.dispatch('core/block-editor').updateBlockAttributes(id, {
					siteoriginPremium: { disable_mobile: true },
				}),
			parent,
		);
		await inspect(board);
		assert.equal(await page.evaluate(() => window.libraryCheck()), false);
		const native = await page.evaluate(
			() => !!wp.blocks.getBlockType('core/group')?.attributes?.metadata,
		);
		if (native) {
			// Selecting the Layout keeps its controls mounted while editing
			// the parent Group's visibility. Its inline controls collapse,
			// but an existing Live Editor workspace still owns its commands.
			await control(board, 'Live editor').click();
			const live = page.locator('.sop-live-editor');
			await live.waitFor();
			const show = (value) =>
				page.evaluate(
					({ parent, value }) => {
						const editor = wp.data.dispatch('core/block-editor');
						const [layout] = wp.data.select('core/block-editor').getBlocks(parent);
						editor.selectBlock(layout.clientId);
						editor.updateBlockAttributes(parent, {
							metadata: { blockVisibility: value },
						});
						return window.libraryCheck();
					},
					{ parent, value },
				);
			assert.equal(await show(false), true);
			await more(live, 'Copy layout');
			await cancel();
			assert.deepEqual(await state(), initial);
			assert.equal(await show({ viewport: { mobile: false } }), false);
			await page.keyboard.press('Escape');
			await live.waitFor({ state: 'hidden' });
		}
		await page.evaluate(() => {
			window.postRules = [{ toggle_scheduling_toggle_date_to: '2030-01-01' }];
		});
		await inspect(board);
		await more(board, 'Copy layout');
		await cancel();
		await page.evaluate(() => {
			window.postRules = [];
		});
		await board.locator('.sop-card-main').click();
		const field = page.locator('.sop-modal [data-so-editor="field"]').last();
		await inspect(field);
		await more(field, 'Copy layout');
		await cancel();
		await field.waitFor();
		await control(modal, 'Cancel').click();
		assert.deepEqual(await page.evaluate(() => window.scopeChecks), [
			['layout', true],
			['layout', false],
			['layout', true],
			['layout', true],
		]);
		assert.deepEqual(await state(), initial);
		assert.deepEqual(await content(), original);
	},
);

test(
	'Moving widgets across row rules or merging restricted columns requires a targeted confirmation',
	{ skip, timeout: 75000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		const original = {
			grids: [{ cells: 2, style: { disable_logged_out: true } }, { cells: 1 }],
			grid_cells: [
				{ grid: 0, weight: 0.5 },
				{ grid: 0, weight: 0.5 },
				{ grid: 1, weight: 1 },
			],
			widgets: [
				{
					title: 'Club',
					text: 'Club details',
					panels_info: { class: 'WP_Widget_Text', id: 0, grid: 0, cell: 0 },
				},
			],
		};
		await page.evaluate((data) => window.soPanelsBuilderView.setData(data), original);
		const modal = dialog(page);
		const location = async () => {
			const { grid, cell } = (await layout(page)).widgets[0].panels_info;
			return [grid, cell];
		};
		const pick = (name, value) =>
			modal.getByRole('combobox', { name, exact: true }).selectOption(String(value));
		const review = control(modal, 'Move anyway');
		await menu(board, 'Text actions', 'Move to…');
		await pick('Destination', 1);
		await apply(page);
		assert.deepEqual(await location(), [0, 1]);
		assert.equal(await modal.count(), 0);
		await menu(board, 'Text actions', 'Move to…');
		await pick('Destination', 2);
		await apply(page);
		await review.waitFor();
		assert.deepEqual(await location(), [0, 1]);
		await control(modal, 'Cancel').click();
		assert.equal(await modal.getByRole('combobox', { name: 'Destination' }).inputValue(), '2');
		await apply(page);
		await review.click();
		assert.deepEqual(await location(), [1, 0]);
		await control(board, 'Undo').click();
		const drag = () =>
			board.locator('.sop-card .sop-handle').dragTo(board.locator('.sop-column').last());
		await drag();
		await review.waitFor();
		assert.deepEqual(await location(), [0, 1]);
		await page.keyboard.press('Escape');
		await modal.waitFor({ state: 'hidden' });
		await drag();
		await review.click();
		assert.deepEqual(await location(), [1, 0]);
		await control(board, 'Undo').click();
		const current = await layout(page);
		current.grid_cells[1].style = { toggle_scheduling_toggle_date_to: '2028-01-01' };
		await page.evaluate((data) => window.soPanelsBuilderView.setData(data), current);
		await control(board, 'Edit Row 1').click();
		await pick('Number of columns', 1);
		await apply(page);
		await review.waitFor();
		assert.deepEqual(await location(), [0, 1]);
		await control(modal, 'Cancel').click();
		assert.equal(
			await modal.getByRole('combobox', { name: 'Number of columns' }).inputValue(),
			'1',
		);
		await apply(page);
		await review.click();
		assert.deepEqual(await location(), [0, 0]);
		await control(board, 'Undo').click();
		assert.deepEqual(await layout(page), current);
		await control(board, 'Edit Row 1').click();
		await pick('Number of columns', 1);
		await control(modal, 'Duplicate row').click();
		await control(modal, 'Copy anyway').waitFor();
		assert.deepEqual(await layout(page), current);
		await control(modal, 'Copy anyway').click();
		assert.deepEqual(
			(await layout(page)).widgets.map(({ panels_info }) => [
				panels_info.grid,
				panels_info.cell,
			]),
			[
				[0, 1],
				[1, 0],
			],
		);
		await control(board, 'Undo').click();
		assert.deepEqual(await layout(page), current);
	},
);
test(
	'Moving or copying a row between Layout blocks checks their audience again before committing',
	{ skip, timeout: 75000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		const ids = await page.evaluate((name) => {
			const row = (title, siteoriginPremium) =>
				wp.blocks.createBlock(name, {
					siteoriginPremium,
					panelsData: {
						grids: [{ cells: 1 }],
						grid_cells: [{ grid: 0, weight: 1 }],
						widgets: [
							{
								title,
								text: title,
								panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0, id: 0 },
							},
						],
					},
				});
			const settings = { disable_logged_out: true };
			const source = row('Members', settings),
				dest = row('Other', {});
			wp.data.dispatch('core/block-editor').resetBlocks([source, dest]);
			return [source.clientId, dest.clientId];
		}, blockName);
		await board.waitFor();
		if (await board.locator('.sop-preview-edit').count())
			await board.locator('.sop-preview-edit').click();
		const count = async () =>
			(await getBlocks(page)).map((item) => item.attributes.panelsData.widgets.length);
		const modal = dialog(page);
		async function pick(copy = false, panel = board) {
			await menu(panel, 'Row 1 actions', 'Move row to…');
			await modal.getByRole('combobox', { name: 'Layout block' }).selectOption(ids[1]);
			if (copy)
				await modal.getByRole('checkbox', { name: 'Keep a copy in this layout' }).check();
			await apply(page);
		}
		await pick(true);
		await control(modal, 'Copy anyway').waitFor();
		assert.deepEqual(await count(), [1, 1]);
		await control(modal, 'Cancel').click();
		await control(modal, 'Cancel').click();
		await pick();
		await control(modal, 'Move anyway').waitFor();
		assert.deepEqual(await count(), [1, 1]);
		await page.evaluate(
			(id) =>
				wp.data.dispatch('core/block-editor').updateBlockAttributes(id, {
					siteoriginPremium: { disable_logged_out: '1', disable_mobile: true },
				}),
			ids[1],
		);
		await control(modal, 'Move anyway').click();
		await modal.getByText(/could not be updated together/).waitFor();
		assert.deepEqual(await count(), [1, 1]);
		await control(modal, 'Cancel').click();
		await pick();
		await modal.waitFor({ state: 'hidden' });
		assert.deepEqual(await count(), [0, 2]);
		await page.evaluate(() => wp.data.dispatch('core/editor').undo());
		assert.deepEqual(await count(), [1, 1]);
		if (
			await page.evaluate(
				(name) => !!wp.blocks.getBlockType(name).attributes.metadata,
				blockName,
			)
		) {
			await control(board, 'Live editor').click();
			const live = page.locator('.sop-live-editor');
			await live.waitFor();
			await page.evaluate(([source, target]) => {
				const editor = wp.data.dispatch('core/block-editor');
				editor.selectBlock(source);
				editor.updateBlockAttributes(source, {
					siteoriginPremium: {},
					metadata: { blockVisibility: false },
				});
				editor.updateBlockAttributes(target, {
					siteoriginPremium: {},
					metadata: { blockVisibility: { viewport: { mobile: false } } },
				});
			}, ids);
			await pick(true, live);
			await control(modal, 'Copy anyway').waitFor();
			assert.deepEqual(await count(), [1, 1]);
			await control(modal, 'Cancel').click();
			await control(modal, 'Cancel').click();
			await page.evaluate(
				(id) =>
					wp.data
						.dispatch('core/block-editor')
						.updateBlockAttributes(id, { metadata: { blockVisibility: false } }),
				ids[1],
			);
			await pick(true, live);
			await page.getByRole('combobox', { name: 'Layout block' }).waitFor({ state: 'hidden' });
			assert.deepEqual(await count(), [1, 2]);
			await page.keyboard.press('Escape');
			await live.waitFor({ state: 'hidden' });
		}
	},
);

test(
	'Import reviews bind a copy of the chosen document and keep the current settings until a confirmed replacement',
	{ skip, timeout: 65000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		const original = { grids: [], grid_cells: [], widgets: [], extension: { hero: false } };
		const source = {
			grids: [{ cells: 1 }],
			grid_cells: [{ grid: 0, weight: 1 }],
			widgets: [
				{
					title: 'New route',
					text: 'Follow the ridge',
					panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0 },
				},
			],
			extension: { hero: true, code: '007' },
		};
		await page.evaluate(
			({ original, source }) => {
				window.soPanelsBuilderView.setData(original);
				wp.hooks.addFilter(
					'siteorigin.panels.libraryActions',
					'test/portal',
					(_, { onImport }) => {
						window.previousOffer = onImport;
						return wp.element.createElement(
							'button',
							{
								type: 'button',
								onClick: () => {
									const result = structuredClone(source);
									onImport(result);
									result.extension.code = 'modified';
									result.widgets[0].title = 'Changed after review';
								},
							},
							'Review route',
						);
					},
				);
			},
			{ original, source },
		);
		const modal = dialog(page);
		await control(board, 'Layouts').click();
		await control(modal, 'Review route').waitFor();
		await control(modal, 'Import file').click();
		await page.evaluate((other) => window.previousOffer(other), source);
		await control(modal, 'Choose file').waitFor();
		await control(modal, 'Library').click();
		await control(modal, 'Review route').click();
		await modal.getByText(/Inserting rows keeps/).waitFor();
		await apply(page);
		const inserted = await layout(page);
		assert.deepEqual(inserted.extension, original.extension);
		assert.equal(inserted.widgets[0].title, 'New route');
		await control(board, 'Undo').click();
		assert.deepEqual(await layout(page), original);
		await control(board, 'Layouts').click();
		await control(modal, 'Review route').click();
		await control(modal, 'Replace').click();
		const replace = control(modal, 'Replace layout');
		assert.ok(await replace.isDisabled());
		await modal.getByRole('checkbox', { name: /Replace the current layout/ }).check();
		assert.ok(await replace.isEnabled());
		await page.evaluate((other) => {
			other.extension.code = 'Late answer';
			window.previousOffer(other);
		}, source);
		await replace.click();
		assert.deepEqual(await layout(page), source);
		await control(board, 'Undo').click();
		assert.deepEqual(await layout(page), original);
		await control(board, 'Redo').click();
		assert.deepEqual(await layout(page), source);
	},
);

test(
	'Staging a transfer validates first and keeps the device clipboard and destination untouched until review',
	{ skip, timeout: 70000 },
	async (t) => {
		const page = await session(t);
		await page.addInitScript(() => {
			window.clipboardRequests = 0;
			Object.defineProperty(navigator, 'clipboard', {
				configurable: true,
				get() {
					window.clipboardRequests++;
					return undefined;
				},
			});
		});
		const source = await draft(page);
		const transfer = JSON.stringify({
			siteorigin: 'widget',
			version: 1,
			content: {
				grids: [{ cells: 1 }],
				grid_cells: [{ grid: 0, weight: 1 }],
				widgets: [
					{
						title: 'High route',
						text: 'Trail notes',
						extension: { original: true },
						panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0, id: 0 },
					},
				],
			},
		});
		const result = await page.evaluate((text) => {
			const stage = window.SiteOriginPanels.stageTransfer;
			const before = window.clipboardRequests;
			const stored = stage(text);
			const invalid = [
				null,
				{},
				'{"grids":',
				'{"grids":[],"grid_cells":[],"widgets":[]}',
				text.replace('"version":1', '"version":3'),
			];
			const rejected = invalid.every((value) => {
				try {
					stage(value);
					return false;
				} catch {
					return true;
				}
			});
			return { stored, rejected, requests: window.clipboardRequests - before };
		}, transfer);
		assert.deepEqual(result, { stored: 'tab', rejected: true, requests: 0 });
		assert.equal(await source.locator('.sop-card-main').count(), 0);
		const board = await gutenberg(page);
		await insert(page);
		await control(board, 'Two columns').click();
		const read = async () => (await getBlocks(page))[0].attributes.panelsData;
		const modal = dialog(page);
		const paste = () => menu(board, 'Row 1, Column 2 actions', 'Paste');
		const saved = control(modal, 'Use the last item copied in this editor');
		const user = await page.evaluate(() => {
			const prev = window.panelsOptions.user;
			window.panelsOptions.user = Number(prev) + 1;
			return prev;
		});
		await paste();
		await control(modal, 'Cancel').waitFor();
		assert.equal(await saved.count(), 0);
		await control(modal, 'Cancel').click();
		await page.evaluate((value) => {
			window.panelsOptions.user = value;
		}, user);
		await paste();
		await saved.click();
		assert.equal((await read()).widgets.length, 0);
		await control(modal, 'Cancel').click();
		await modal.waitFor({ state: 'hidden' });
		assert.equal((await read()).widgets.length, 0);
		const fallback = await page.evaluate((text) => {
			const before = window.clipboardRequests;
			const original = Storage.prototype.setItem;
			Storage.prototype.setItem = () => {
				throw Error('Store unavailable');
			};
			try {
				const stored = window.SiteOriginPanels.stageTransfer(
					text.replace('High route', 'River path'),
				);
				return { stored, requests: window.clipboardRequests - before };
			} finally {
				Storage.prototype.setItem = original;
			}
		}, transfer);
		assert.deepEqual(fallback, { stored: 'editor', requests: 0 });
		await paste();
		await saved.click();
		assert.equal((await read()).widgets.length, 0);
		await apply(page);
		const [widget] = (await read()).widgets;
		assert.equal(widget.title, 'River path');
		assert.equal(widget.panels_info.cell, 1);
		assert.deepEqual(widget.extension, { original: true });
	},
);
