import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip } from './session.mjs';
import { composingInput, keepControl } from './editor-ime.mjs';
import {
	focused,
	control,
	dialog,
	textbox,
	apply,
	layout,
	draft,
	classicSaveReady,
	saveClassic,
	saveBlock,
	addText,
	menu,
	gutenberg,
	getBlocks,
	insert,
	post,
} from './editor-page.mjs';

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
					window.contextActions.push([
						context,
						model.get('class'),
						action,
						model.get('cell_index'),
					]);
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
			['widget', 'WP_Widget_Text', 'tag', 0],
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
		const launcher = control(board, 'Tagged widget actions');
		await navigationShortcuts(launcher, 'ArrowDown', () =>
			launcher.getAttribute('aria-expanded'),
		);
		await card.evaluate((node) => {
			const Key = node.ownerDocument.defaultView.KeyboardEvent;
			node.dispatchEvent(
				new Key('keydown', {
					key: 'F10',
					ctrlKey: true,
					shiftKey: true,
					bubbles: true,
					cancelable: true,
				}),
			);
		});
		assert.equal(await launcher.getAttribute('aria-expanded'), 'false');
		await page.evaluate(() => {
			wp.hooks.addFilter('siteorigin.panels.menuActions', 'test/menu-letters', (items) => [
				...items,
				{ label: 'Étage', priority: 2, disabled: true, run() {} },
				{ label: 'Éclair', priority: 3, run() {} },
			]);
		});
		const item = (name) => popup.getByRole('menuitem', { name, exact: true });
		const move = async (key, name) => {
			await page.keyboard.press(key);
			await focused(item(name));
		};
		const resize = async (size) => {
			await page.setViewportSize(size);
			// A real resize closes any open menu. Deliver the resize event
			// before opening the next menu inside the iframe.
			await page.evaluate(() => new Promise((done) => requestAnimationFrame(done)));
		};
		await resize({ width: 960, height: 460 });
		await launcher.press('ArrowUp');
		await focused(item('Delete widget'));
		assert.ok(
			await item('Delete widget').evaluate((target) => {
				const rect = target.getBoundingClientRect();
				const menu = target.closest('[role="menu"]').getBoundingClientRect();
				return rect.bottom <= menu.bottom && menu.bottom <= innerHeight;
			}),
		);
		await navigationShortcuts(item('Delete widget'), 'ArrowDown', () =>
			popup.locator(':focus').innerText(),
		);
		await move('ArrowDown', 'Tag this widget');
		await move('e', 'Éclair');
		await move('d', 'Duplicate');
		await move('d', 'Delete widget');
		await move('Home', 'Tag this widget');
		await move('ArrowUp', 'Delete widget');
		await page.keyboard.press('Escape');
		await focused(launcher);
		await resize(viewport);
		await page.evaluate(() => {
			wp.hooks.addFilter('siteorigin.panels.menuActions', 'test/disabled-menu', (items) =>
				items.map((entry) => ({ ...entry, disabled: true })),
			);
		});
		await launcher.press('ArrowDown');
		await focused(popup);
		await page.keyboard.press('Escape');
		await focused(launcher);
		await page.evaluate(() => {
			wp.hooks.removeFilter('siteorigin.panels.menuActions', 'test/disabled-menu');
			wp.hooks.removeFilter('siteorigin.panels.menuActions', 'test/menu-letters');
		});
		assert.equal(await page.evaluate(() => window.contextActions.length), 1);
		await control(board, 'Live editor').click();
		await dialog(page).locator('.sop-card-main').click({ button: 'right' });
		await popup.getByRole('menuitem', { name: 'Duplicate', exact: true }).click();
		assert.equal(await dialog(page).locator('.sop-card-main').count(), 2);
	},
);

test(
	'Duplicate commands copy a widget or a row in place and remain in menus on small screens',
	{ skip, timeout: 50000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await control(board, 'One column').click();
		await addText(page, board, 'Coastal path', 'Follow the bay.');
		const original = await layout(page);
		const widget = control(board, 'Duplicate widget · Text');
		const row = control(board, 'Duplicate row · Row 1');
		await widget.click();
		const copied = (await layout(page)).widgets;
		assert.equal(copied.length, 2);
		assert.equal(copied[1].text, copied[0].text);
		assert.notEqual(copied[1].panels_info.widget_id, copied[0].panels_info.widget_id);
		await control(board, 'Undo').click();
		assert.deepEqual(await layout(page), original);
		await row.press('Enter');
		const repeated = await layout(page);
		assert.equal(repeated.grids.length, 2);
		assert.equal(repeated.widgets[1].panels_info.grid, 1);
		await control(board, 'Undo').click();
		assert.deepEqual(await layout(page), original);
		await page.setViewportSize({ width: 320, height: 680 });
		await row.waitFor({ state: 'hidden' });
		await widget.waitFor({ state: 'hidden' });
		await menu(board, 'Text actions', 'Duplicate');
		assert.equal((await layout(page)).widgets.length, 2);
		await menu(board, 'Row 1 actions', 'Duplicate row');
		assert.equal((await layout(page)).widgets.length, 4);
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
		await control(board, 'Row 1 actions').click();
		await page.getByRole('menuitem', { name: 'Copy row' }).waitFor();
		assert.equal(await page.getByRole('menuitem', { name: 'Add row below…' }).count(), 0);
		await page.keyboard.press('Escape');
		assert.equal(await board.locator('.sop-duplicate').count(), 0);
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
							clip: { label: 'Custom clip', type: 'text' },
						},
			);
			wp.hooks.addFilter('siteorigin.panels.styleControl', 'test/clip', (control, field) => {
				if (field.name !== 'clip') return control;
				return wp.element.createElement(
					'button',
					{
						type: 'button',
						onClick: () => {
							const proposal = {
								...field.style,
								clip: 213,
								clip_fallback: 'movie.mp4',
							};
							field.onChangeStyle(proposal);
							// Extensions can keep references after the callback returns.
							proposal.clip = 0;
							field.style.cuts.print = 'changed';
						},
					},
					'Use sample clip',
				);
			});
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
		await control(dialog(page), 'Use sample clip').click();
		await apply(page);
		const result = (await layout(page)).grids[0].style;
		assert.equal(result.background_image_size, 'thumbnail');
		assert.deepEqual(result.cuts, { print: 'print', mobile: 'mobile' });
		assert.equal(result.corner, 'square');
		assert.equal(result.clip, 213);
		assert.equal(result.clip_fallback, 'movie.mp4');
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
		await navigationShortcuts(divider, 'ArrowLeft', () => layout(page));
		assert.equal(
			await divider.getAttribute('aria-keyshortcuts'),
			'ArrowLeft ArrowRight Shift+ArrowLeft Shift+ArrowRight Home End',
		);
		await divider.press('ArrowLeft');
		assert.ok(Math.abs((await layout(page)).grid_cells[0].weight - 0.51) < 1e-7);
		await divider.press('End');
		assert.ok(Math.abs((await layout(page)).grid_cells[0].weight - 0.95) < 1e-7);
		await divider.press('Shift+ArrowRight');
		assert.ok(Math.abs((await layout(page)).grid_cells[0].weight - 0.9) < 1e-7);
		await divider.press('Home');
		assert.ok(Math.abs((await layout(page)).grid_cells[0].weight - 0.05) < 1e-7);
		assert.ok(await divider.evaluate((el) => el === el.ownerDocument.activeElement));
		await divider.press('Shift+ArrowLeft');
		assert.ok(Math.abs((await layout(page)).grid_cells[0].weight - 0.1) < 1e-7);
		await classicSaveReady(page);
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
		// The target is several screens below the closing dialog on phones.
		// Let WordPress return focus before scrolling to the last cell.
		await dialog(page).waitFor({ state: 'hidden' });
		await board.locator('.sop-add-widget').nth(31).scrollIntoViewIfNeeded();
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
	'Classic setup notifies ready listeners about the post before nested forms',
	{ skip, timeout: 40000 },
	async (t) => {
		const page = await session(t);
		await page.addInitScript(() => {
			document.addEventListener('DOMContentLoaded', () => {
				if (!document.querySelector('[data-so-post]')) return;
				const nested = document.createElement('div');
				nested.id = 'sample-layout';
				nested.dataset.soBuilder = '';
				nested.dataset.soNested = '';
				const field = document.createElement('textarea');
				field.hidden = true;
				field.disabled = true;
				field.name = 'test[layout]';
				field.value = 'false';
				nested.append(field);
				document.body.prepend(nested);
				const trace = (window.setupTrace = { events: [], errors: [] });
				window.jQuery(($) => {
					wp.hooks.addAction(
						'siteorigin.panels.extensionError',
						'siteorigin-tests/setup',
						(error, name) => {
							if (error.message === 'Example listener') trace.errors.push(name);
						},
					);
					$(document).one('before_panels_setup', (_, view) => {
						trace.events.push(['before', !!view.el.closest('[data-so-post]')]);
						throw Error('Example listener');
					});
					$(document).one('panels_setup', (_, view, api) => {
						trace.events.push([
							'first',
							view === window.soPanelsBuilderView,
							api === window.SiteOriginPanels,
							view.currentData,
						]);
						throw Error('Example listener');
					});
					$(document).on('panels_setup', (_, view) => {
						if (view.el.closest('#sample-layout')) trace.events.push(['nested']);
					});
				});
			});
		});
		const board = await draft(page);
		await page.waitForFunction(() =>
			window.setupTrace?.events.some(([type]) => type === 'nested'),
		);
		assert.deepEqual(await page.evaluate(() => window.setupTrace), {
			events: [['before', true], ['first', true, true, ''], ['nested']],
			errors: ['before_panels_setup', 'panels_setup'],
		});
		await control(board, 'One column').click();
		assert.equal((await layout(page)).grids.length, 1);
		assert.equal(await page.locator('#sample-layout textarea').isDisabled(), true);
	},
);

test(
	'Standalone extensions keep typed forms, custom panes and invalid data separate',
	{ skip, timeout: 45000 },
	async (t) => {
		const page = await session(t);
		await gutenberg(page);
		await page.evaluate(() => {
			const form = document.createElement('form');
			form.className = 'siteorigin-panels-builder-form';
			form.id = 'test-standalone';
			form.dataset.type = 'catalog_template';
			form.dataset.builderSupports = '{"prebuilt":false}';
			form.dataset.postId = '112';
			form.innerHTML = `
				<div class="siteorigin-panels-builder-container so-panels-loading"></div>
				<section id="test-pane"><input type="hidden" class="panels-data" name="before" value="false"></section>
				<input type="hidden" name="panels_data" value="[]">`;
			document.body.append(form);
			window.jQuery('#test-pane').soPanelsSetupBuilderWidget({
				builderType: 'catalog_heading',
				builderSupports: { addRow: false },
			});
		});
		await page.waitForFunction(
			() => !!window.soPanelsBuilderView && !!window.jQuery('#test-pane').data('builderView'),
		);
		assert.deepEqual(
			await page.evaluate(() => {
				const form = document.querySelector('#test-standalone');
				const main = window.soPanelsBuilderView;
				const pane = window.jQuery('#test-pane');
				const child = pane.data('builderView');
				const metadata = [
					main.config.postId,
					main.config.builderType,
					main.supports('prebuilt'),
					child.config.builderType,
					child.supports('addRow'),
				];
				form.addEventListener('submit', (event) => event.preventDefault());
				form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
				pane.soPanelsSetupBuilderWidget({ builderType: 'catalog_footer' }, true);
				return [
					metadata,
					child.el.isConnected,
					JSON.parse(form.elements.panels_data.value),
					form.elements.before.value,
					form.querySelectorAll('[data-so-root]').length,
				];
			}),
			[
				[112, 'catalog_template', false, 'catalog_heading', false],
				false,
				{ grids: [], grid_cells: [], widgets: [] },
				'false',
				2,
			],
		);
		await page.waitForFunction(
			() =>
				window.jQuery('#test-pane').data('builderView')?.config.builderType ===
				'catalog_footer',
		);
		await page.evaluate(() => {
			window
				.jQuery('#test-pane')
				.data('builderView')
				.setData({
					grids: [{ cells: 1, label: 'Saved aside' }],
					grid_cells: [{ grid: 0, weight: 1 }],
					widgets: [],
				});
		});
		await page.waitForFunction(() =>
			document.querySelector('#test-pane input').value.includes('Saved aside'),
		);
		assert.deepEqual(
			await page.evaluate(() => {
				const form = document.querySelector('#test-standalone');
				const host = form.querySelector('.siteorigin-panels-builder-container');
				const before = form.elements.panels_data.value;
				window.soPanelsBuilderView.remove();
				form.elements.panels_data.value = '{"grids":';
				const failed = window.SiteOriginPanels.mount(host);
				form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
				return [
					JSON.parse(before),
					failed.model.loadFailed,
					form.elements.panels_data.value,
					form.elements.panels_data.disabled,
					new FormData(form).has('panels_data'),
					JSON.parse(form.elements.before.value).grids[0].label,
				];
			}),
			[
				{ grids: [], grid_cells: [], widgets: [] },
				true,
				'{"grids":',
				true,
				false,
				'Saved aside',
			],
		);
	},
);

test(
	'Extension layout positions insert before and after the current page in both editors',
	{ skip, timeout: 75000 },
	async (t) => {
		const page = await session(t);
		for (const block of [false, true]) {
			const board = block ? await gutenberg(page) : await draft(page);
			if (block) await insert(page);
			await page.evaluate(() => {
				window.siteoriginPanels.events.once('row_added', (_, owner) => {
					window.targetBuilder = owner;
				});
			});
			await control(board, 'One column').click();
			await page.waitForFunction(() => !!window.targetBuilder);
			const load = async (title, position) => {
				await page.evaluate(
					({ title, position }) => {
						const model = window.targetBuilder.model;
						const value = {
							grids: [{ label: title, cells: 1 }],
							grid_cells: [{ grid: 0, weight: 1 }],
							widgets: [
								{
									title,
									text: 'Walk to ' + title,
									panels_info: {
										id: 0,
										grid: 0,
										cell: 0,
										class: 'WP_Widget_Text',
										widget_id: 'trail',
										labels: { fr: {}, en: { 0: title }, ar: [] },
									},
								},
							],
						};
						model.loadPanelsData(value, position);
						value.widgets[0].title = 'Modified input';
					},
					{ title, position },
				);
				await board
					.locator('.sop-card-main')
					.getByText(title, { exact: true })
					.first()
					.waitFor();
			};
			const check = async (expected) => {
				const data = block
					? (await getBlocks(page))[0].attributes.panelsData
					: await layout(page);
				assert.deepEqual(
					data.grids.map((row) => row.label),
					expected,
				);
				assert.deepEqual(
					data.widgets.map((widget) => widget.title),
					expected,
				);
				assert.deepEqual(
					data.widgets.map((widget) => Number(widget.panels_info.grid)),
					expected.map((_, i) => i),
				);
				assert.equal(
					new Set(data.widgets.map((widget) => widget.panels_info.widget_id)).size,
					expected.length,
				);
				const middle = data.widgets.find((item) => item.title === 'Middle');
				assert.equal(middle.panels_info.widget_id, 'trail');
				assert.deepEqual(middle.panels_info.labels, {
					fr: {},
					en: { 0: 'Middle' },
					ar: [],
				});
				assert.deepEqual(
					await page.evaluate(() => window.targetBuilder.model.getPanelsData()),
					data,
				);
			};
			await load('Middle', 'replace');
			await load('North', 'before');
			await check(['North', 'Middle']);
			await load('South', 'after');
			await check(['North', 'Middle', 'South']);
			await control(board, 'Undo').click();
			await check(['North', 'Middle']);
			await control(board, 'Undo').click();
			await check(['Middle']);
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
					window.firstCard.model.get('cell_index'),
					window.firstCard.cell.el.dataset.soColumnIndex,
					window.firstCard.el.isConnected,
					window.activeBoard.model.get('data').widgets[0].panels_info.cell,
				]),
				[1, 0, '1', true, 1],
			);
			assert.ok(
				await page.evaluate(() => {
					const row = window.firstCard.cell.row.el;
					const field = row.ownerDocument.createElement('input');
					field.type = 'hidden';
					row.before(field);
					try {
						return (
							window.firstCard.cell.row.el === row &&
							row.contains(window.firstCard.el)
						);
					} finally {
						field.remove();
					}
				}),
				'A field inserted by another extension must not change the row lookup',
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
		const keep = {
			hidden_option: 'keep',
			extension_opaque: { values: [3, 'river'] },
			box_shadow_grain: 12,
			box_shadow_hover_opacity: 37,
		};
		const style = {
			...keep,
			background_image_size: 'extra_wide',
			padding: '9px',
			tablet_padding: '3%',
			mobile_padding: '6px',
			box_shadow: true,
			box_shadow_color: '#026',
			box_shadow_opacity: 0,
			box_shadow_offset_horizontal: '10px',
			box_shadow_hover: true,
			box_shadow_hover_color: '#055',
		};
		await page.evaluate((style) => {
			wp.hooks.addFilter('siteorigin.panels.styleFields', 'editor-test/sizing', (fields) => ({
				...fields,
				hidden_option: { type: 'hidden' },
				box_shadow_hover_opacity: { type: 'hidden' },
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
		await focused(search);
		await apply(page);
		assert.deepEqual((await layout(page)).grids[0].style, keep);
		await control(board, 'Undo').click();
		assert.deepEqual((await layout(page)).grids[0].style, style);
	},
);

test(
	'Filtered row counts preserve stored columns, step through valid choices and respect disabled controls',
	{ skip, timeout: 65000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		const modal = dialog(page);
		const count = modal.getByRole('combobox', { name: 'Number of columns' });
		await control(board, 'Three columns').click();
		await addText(page, board, 'Last column', 'Saved deliberately.', 2);
		const original = await layout(page);
		await page.evaluate(() => {
			window.SiteOriginPanelsConfig.columnCount = {
				min: 2,
				max: 7,
				step: 2,
				disabled: false,
			};
		});
		await control(board, 'Edit Row 1').click();
		assert.equal(await count.inputValue(), '3');
		assert.deepEqual(await count.locator('option:enabled').allTextContents(), ['2', '4', '6']);
		await textbox(page, 'Row label').fill('Stored row');
		await apply(page);
		const preserved = await layout(page);
		assert.deepEqual(preserved.grid_cells, original.grid_cells);
		assert.deepEqual(preserved.widgets, original.widgets);
		await board
			.locator('.sop-row')
			.first()
			.getByRole('button', { name: /^Edit Stored row/ })
			.click();
		await control(modal, 'Add a column').click();
		assert.equal(await count.inputValue(), '4');
		await control(modal, 'Add a column').click();
		assert.equal(await count.inputValue(), '6');
		assert.equal(await control(modal, 'Add a column').isDisabled(), true);
		await control(modal, 'Remove a column').click();
		await apply(page);
		const changed = await layout(page);
		assert.equal(changed.grid_cells.length, 4);
		assert.deepEqual(changed.widgets, original.widgets);
		await page.evaluate(() => {
			window.SiteOriginPanelsConfig.columnCount = {
				min: 5,
				max: 11,
				step: 3,
				disabled: true,
			};
		});
		await board
			.locator('.sop-row')
			.first()
			.getByRole('button', { name: /^Edit Stored row/ })
			.click();
		assert.equal(await count.inputValue(), '4');
		assert.equal(await count.isDisabled(), true);
		for (const label of ['Add a column', 'Remove a column'])
			assert.equal(await control(modal, label).isDisabled(), true);
		await apply(page);
		assert.equal((await layout(page)).grid_cells.length, 4);
		await page.evaluate(() => window.soPanelsBuilderView.setData({}));
		assert.equal(await control(board, 'One column').count(), 0);
		await control(board, '5 columns').click();
		assert.equal((await layout(page)).grid_cells.length, 5);
		await control(board, 'Add row').first().click();
		assert.equal(await count.inputValue(), '5');
		assert.equal(await count.isDisabled(), true);
	},
);

test(
	'Filtered layout tabs can rename or hide saved layouts and JSON transfer without hiding starters or clipboard',
	{ skip, timeout: 50000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		const modal = dialog(page);
		await page.evaluate(() => {
			const config = window.SiteOriginPanelsConfig;
			config.layouts = { shore: { name: 'Shoreline guide' } };
			config.layoutSources = {
				clone_page: { title: 'From a page', external: false },
				clone_post: { title: 'From a post', external: false },
			};
			config.layoutTabs = { prebuilt: 'Route library', import: 'Transfer a file' };
		});
		await control(board, 'Two columns').click();
		await menu(board, 'More layout actions', 'Layouts and import');
		const source = modal.getByRole('combobox', { name: 'Browse layouts' });
		assert.deepEqual(await source.locator('option').allTextContents(), [
			'Route library',
			'From a page',
			'From a post',
		]);
		await modal.getByText('Shoreline guide', { exact: true }).waitFor();
		await control(modal, 'Transfer a file').click();
		assert.equal(await control(modal, 'Choose file').isVisible(), true);
		assert.equal(await control(modal, 'Export layout').isEnabled(), true);
		await page.evaluate(() => {
			window.SiteOriginPanelsConfig.layoutTabs = {};
		});
		await control(modal, 'Cancel').click();
		await control(board, 'More layout actions').click();
		assert.equal(await page.getByRole('menuitem', { name: 'Export layout' }).count(), 0);
		await page.getByRole('menuitem', { name: 'Layouts', exact: true }).click();
		assert.equal(await control(modal, 'Import file').count(), 0);
		assert.equal(await control(modal, 'Transfer a file').count(), 0);
		assert.equal(await control(modal, 'Export layout').count(), 0);
		assert.equal(await modal.getByText('Shoreline guide', { exact: true }).count(), 0);
		assert.equal(await modal.locator('.sop-starter').count(), 4);
		assert.deepEqual(await source.locator('option').allTextContents(), [
			'Starter layouts',
			'From a page',
			'From a post',
		]);
		await control(modal, 'Clipboard').click();
		assert.equal(await modal.locator('input[type="file"]').count(), 0);
		await control(modal, 'Cancel').click();
		await control(board, 'Undo').click();
		await control(board, 'One column').waitFor();
	},
);

test(
	'Context actions can export the selected layout, keyed row, column or widget without editing it',
	{ skip, timeout: 45000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		const row = 'café';
		const source = {
			grids: { first: { cells: 1 }, [row]: { cells: 2, custom: 'row detail' } },
			grid_cells: [
				{ grid: 'first', weight: 1 },
				{ grid: row, weight: 0.4 },
				{ grid: row, weight: 0.6, style: { padding: '31px' } },
			],
			widgets: [0, 1].map((cell) => ({
				title: 'Text ' + cell,
				text: 'Contents ' + cell,
				panels_info: {
					class: 'WP_Widget_Text',
					grid: row,
					cell,
					id: cell,
					label: 'Item ' + cell,
				},
			})),
		};
		await page.evaluate((data) => {
			window.SiteOriginPanelsConfig.contextualActions = Object.fromEntries(
				['builder', 'row', 'cell', 'widget'].map((name) => [
					name,
					{ snapshot: { title: 'Save selection', priority: 1 } },
				]),
			);
			window.snapshots = [];
			const api = window.SiteOriginPanels;
			api.events.on('contextual_menu_action', ({ getTransfer }) => {
				const first = getTransfer();
				first.content.widgets[0].text = 'Local change';
				window.snapshots.push(getTransfer());
			});
			wp.hooks.addFilter(
				'siteorigin.panels.menuActions',
				'test/snapshot',
				(items, { getTransfer }) => {
					window.filterSnapshot = api.decodeTransfer(getTransfer());
					return items;
				},
			);
			// This is a stored map. A new import would intentionally reindex
			// its row references for the destination post.
			const host = document.querySelector('[data-so-post]');
			api.get(host).remove();
			host.querySelector('textarea').value = JSON.stringify(data);
			api.mount(host);
		}, source);
		await control(board, 'Item 1 actions').waitFor();
		for (const command of [
			'More layout actions',
			'Row 2 actions',
			'Row 2, Column 2 actions',
			'Item 1 actions',
		]) {
			await menu(board, command, 'Save selection');
			assert.deepEqual(
				await page.evaluate(() => window.snapshots.at(-1)),
				await page.evaluate(() => window.filterSnapshot),
			);
		}
		const saved = await page.evaluate(() => window.snapshots);
		assert.deepEqual(
			saved.map((item) => item.siteorigin),
			['layout', 'row', 'column', 'widget'],
		);
		assert.deepEqual(
			saved.map((item) => item.version),
			[1, 1, 1, 1],
		);
		assert.deepEqual(saved[0].content, source);
		assert.deepEqual(saved[1].content.grids, { [row]: source.grids[row] });
		assert.deepEqual(saved[1].content.widgets, source.widgets);
		assert.deepEqual(saved[2].content.grid_cells[0].style, source.grid_cells[2].style);
		for (const { content } of saved.slice(2)) {
			assert.equal(content.grid_cells.length, 1);
			assert.equal(content.widgets.length, 1);
			assert.equal(content.widgets[0].text, 'Contents 1');
			assert.deepEqual(content.widgets[0].panels_info, {
				...source.widgets[1].panels_info,
				grid: 0,
				cell: 0,
				id: 0,
			});
		}
		assert.deepEqual(await layout(page), source);
	},
);

test(
	'Column percentages commit on blur, respect RTL and preserve every widget during count previews',
	{ skip, timeout: 55000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		const source = {
			grids: [{ cells: 3 }],
			grid_cells: [0.2, 0.5, 0.3].map((weight, index) => ({
				grid: 0,
				index,
				weight,
				style: { padding: index + 10 + 'px' },
			})),
			widgets: [0, 1, 2].map((cell) => ({
				title: 'Column ' + cell,
				text: 'Content ' + cell,
				panels_info: { class: 'WP_Widget_Text', grid: 0, cell, id: cell },
			})),
		};
		await page.evaluate((data) => window.soPanelsBuilderView.setData(data), source);
		const modal = dialog(page);
		const count = modal.getByRole('combobox', { name: 'Number of columns' });
		const exact = modal.getByText('Exact widths and ratios', { exact: true });
		const field = modal.locator('.sop-width').first();
		const width = field.locator('input');
		await control(board, 'Edit Row 1').click();
		await count.selectOption('1');
		await count.selectOption('5');
		await count.selectOption('3');
		await exact.click();
		for (const dir of ['ltr', 'rtl']) {
			await modal.evaluate((el, dir) => el.setAttribute('dir', dir), dir);
			const unit = field.locator('div');
			const box = await unit.boundingBox();
			await unit.click({
				position: { x: dir === 'rtl' ? 5 : box.width - 5, y: box.height / 2 },
			});
			assert.equal(
				await width.evaluate((input) => input === input.ownerDocument.activeElement),
				true,
			);
			await width.fill('35.5');
			await width.press('Enter');
			assert.equal(Number(await width.inputValue()), 35.5);
		}
		await width.fill('41.25');
		await apply(page);
		const saved = await layout(page);
		assert.ok(Math.abs(saved.grid_cells[0].weight - 0.4125) < 0.00001);
		assert.ok(
			Math.abs(saved.grid_cells[1].weight / saved.grid_cells[2].weight - 5 / 3) < 0.00001,
		);
		assert.deepEqual(
			saved.grid_cells.map((c) => c.style),
			source.grid_cells.map((c) => c.style),
		);
		assert.deepEqual(saved.widgets, source.widgets);
		await control(board, 'Edit Row 1').click();
		await exact.click();
		await modal.getByRole('spinbutton', { name: 'Ratio', exact: true }).fill('1.5');
		await control(modal, 'Reverse ratio').click();
		await control(modal, 'Apply ratio').click();
		await control(modal, 'Apply ratio').click();
		await apply(page);
		const applied = await layout(page);
		for (const i of [0, 1])
			assert.ok(
				Math.abs(applied.grid_cells[i + 1].weight / applied.grid_cells[i].weight - 1.5) <
					0.00001,
			);
		assert.equal(applied.grids[0].ratio, 1.5);
		assert.equal(applied.grids[0].ratio_direction, 'right');
		await saveClassic(page);
		await board.waitFor();
		assert.deepEqual(
			(await layout(page)).grid_cells.map((c) => c.style),
			source.grid_cells.map((c) => c.style),
		);
	},
);

test(
	'Recent widgets follow one account and dashboard across classic and block editors',
	{ skip, timeout: 55000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await control(board, 'One column').click();
		await addText(page, board, 'Morning', 'This text belongs in the page only.');
		await saveClassic(page);
		const block = await gutenberg(page);
		await insert(page);
		await control(block, 'One column').click();
		const modal = dialog(page);
		const open = async () => {
			await block.locator('.sop-add-widget').first().click();
			await modal.locator('[data-so-widget="WP_Widget_Text"]').waitFor();
		};
		const recent = modal
			.locator('option[value="recent"]')
			.or(modal.getByRole('button', { name: 'Recent', exact: true }));
		const close = async () => {
			await page.keyboard.press('Escape');
			await modal.waitFor({ state: 'hidden' });
		};
		await open();
		assert.equal(await recent.count(), 1);
		const group = modal.getByRole('combobox', { name: 'Widget group' });
		if (await group.count()) await group.selectOption('recent');
		else await recent.click();
		assert.deepEqual(
			await modal
				.locator('[data-so-widget]')
				.evaluateAll((choices) => choices.map((item) => item.dataset.soWidget)),
			['WP_Widget_Text'],
		);
		await close();
		const initial = await page.evaluate(() => ({
			id: Number(window.panelsOptions.user),
			url: window.SiteOriginPanelsConfig.ajaxUrl,
		}));
		assert.ok(initial.id > 0);
		const values = await page.evaluate(() =>
			Object.keys(localStorage)
				.filter((key) => key.startsWith('siteorigin.panels.recent.'))
				.map((key) => JSON.parse(localStorage.getItem(key))),
		);
		assert.deepEqual(values, [['WP_Widget_Text']]);
		// Simulate only a browser preference namespace change. No user or
		// site setting on the test installation is changed.
		for (const { id, url } of [
			{ ...initial, id: initial.id + 1 },
			{ ...initial, url: '/another-site/wp-admin/admin-ajax.php' },
			{ ...initial, id: 0 },
			initial,
		]) {
			await page.evaluate(
				({ id, url }) => {
					window.panelsOptions.user = id;
					window.SiteOriginPanelsConfig.ajaxUrl = url;
				},
				{ id, url },
			);
			await open();
			assert.equal(await recent.count(), id === initial.id && url === initial.url ? 1 : 0);
			await close();
		}
	},
);

/** A focus inside the Gutenberg canvas is useful only while the canvas
 * itself has focus. A retained activeElement in a background iframe
 * would otherwise hide a failed return from a WordPress modal. */
async function navigateChoices(page, popup, search, rtl) {
	const list = popup.locator('.sop-library__grid');
	const buttons = list.locator('[data-so-widget]');
	const button = buttons.first();
	if (rtl) await list.evaluate((grid) => grid.setAttribute('dir', 'rtl'));
	const count = await buttons.count();
	const status = popup.locator(
		'.sop-counter[aria-live="polite"][aria-atomic="true"] .sop-sr-only',
	);
	assert.equal((await status.textContent()).trim(), count + ' widgets');
	const columns = () =>
		buttons.evaluateAll((items) =>
			items.findIndex((item) => item.offsetTop !== items[0].offsetTop),
		);
	const width = await columns();
	assert.ok(width > 1 && width < count);
	const visible = async (key, item) => {
		assert.ok(
			await item.evaluate((node) => {
				const box = node.getBoundingClientRect();
				const header = node.closest('.sop-library').querySelector('.sop-library__filter');
				const body = node.closest('.sop-dialog__body');
				return (
					box.top >= header.getBoundingClientRect().bottom &&
					box.bottom <= body.getBoundingClientRect().bottom
				);
			}),
			key + ' should leave focus visible below the filter',
		);
	};
	const move = async (key, item, afterShortcut = false) => {
		await page.keyboard.press(key);
		await focused(item);
		if (item !== search) await visible(key, item);
		if (afterShortcut) {
			// WebKit can keep scrolling after Control+Option+Down. Check
			// visibility both immediately and after the next paint.
			await item.evaluate(
				() =>
					new Promise((resolve) =>
						requestAnimationFrame(() => requestAnimationFrame(resolve)),
					),
			);
			await visible(key, item);
		}
	};
	const owns = (item) => () => item.evaluate((node) => node.ownerDocument.activeElement === node);
	await navigationShortcuts(search, 'ArrowDown', owns(search));
	await move('ArrowDown', button, true);
	await navigationShortcuts(button, 'ArrowDown', owns(button));
	await move(rtl ? 'ArrowLeft' : 'ArrowRight', buttons.nth(1), true);
	await move(rtl ? 'ArrowRight' : 'ArrowLeft', button);
	await move('ArrowDown', buttons.nth(width));
	await move('ArrowUp', button);
	await move('End', buttons.last());
	await move('Home', button);
	if (rtl) {
		const original = page.viewportSize();
		await page.setViewportSize({ width: 375, height: 680 });
		assert.equal(await columns(), 1);
		await move('ArrowLeft', button);
		await move('ArrowDown', buttons.nth(1));
		await move('ArrowUp', button);
		await page.setViewportSize(original);
	}
	await move('ArrowUp', search);
}

for (const mode of ['Classic', 'Gutenberg']) {
	test(
		mode + ' keeps keyboard focus through the picker, settings, live editor and history',
		{ skip, timeout: 65000 },
		async (t) => {
			const page = await session(t, { reducedMotion: 'reduce' });
			const board = mode === 'Classic' ? await draft(page) : await gutenberg(page);
			if (mode === 'Gutenberg') {
				await insert(page);
				await board.waitFor();
				// After a programmatic insertion Firefox can have a selection in
				// WordPress 6.6's iframe while keyboard focus stays on the body.
				// Enter the tab order before moving to the first builder command.
				await page.keyboard.press('Tab');
			}
			const launch = (name) => control(board, name).first();
			const popup = dialog(page);
			const escape = async (target) => {
				await page.keyboard.press('Escape');
				await popup.waitFor({ state: 'hidden' });
				await focused(target);
			};

			await launch('Add row').press('Enter');
			await focused(popup.getByRole('combobox', { name: 'Number of columns' }));
			await popup.getByRole('heading', { level: 2, name: 'Columns' }).waitFor();
			await escape(launch('Add row'));
			await launch('Add widget').press('Space');
			const search = popup.getByRole('searchbox', { name: 'Search widgets' });
			await focused(search);
			await navigateChoices(page, popup, search, mode === 'Gutenberg');
			await page.keyboard.insertText('WP_Widget_Text!');
			await page.keyboard.press('Backspace');
			assert.equal(await search.inputValue(), 'WP_Widget_Text');
			assert.equal(
				(await popup.locator('.sop-counter .sop-sr-only').textContent()).trim(),
				'1 widget',
			);
			await search.evaluate((input) => {
				for (const option of ['ctrlKey', 'metaKey', 'altKey', 'shiftKey', 'isComposing'])
					input.dispatchEvent(
						new KeyboardEvent('keydown', {
							key: 'Enter',
							bubbles: true,
							cancelable: true,
							[option]: true,
						}),
					);
			});
			await focused(search);
			await page.keyboard.press('ArrowDown');
			await focused(popup.locator('[data-so-widget="WP_Widget_Text"]'));
			await page.keyboard.press('Backspace');
			await focused(popup.locator('[data-so-widget="WP_Widget_Text"]'));
			await page.keyboard.press('Enter');
			await focused(textbox(page, 'Title'));
			await page.keyboard.insertText('Mountain route');
			await page.keyboard.press('Control+Enter');
			const card = board.locator('.sop-card-main').first();
			await card.waitFor();
			assert.ok((await card.textContent()).includes('Mountain route'));
			await focused(launch('Add widget'));
			await card.press('Backspace');
			await focused(card);
			await card.press('Enter');
			await focused(textbox(page, 'Title'));
			await escape(card);

			await launch('History').press('Enter');
			await focused(popup.locator('.sop-history__list [aria-pressed="true"]'));
			await escape(launch('History'));
			const compact = !(await launch('Layouts').isVisible());
			const layouts = launch(compact ? 'More layout actions' : 'Layouts');
			await layouts.press('Enter');
			if (compact)
				await page.getByRole('menuitem', { name: 'Layouts and import' }).press('Enter');
			await focused(popup.getByRole('searchbox', { name: 'Search layouts' }));
			await popup.getByRole('heading', { level: 2, name: 'Starter layouts' }).waitFor();
			await escape(layouts);
			await launch('Live editor').press('Enter');
			await focused(control(popup, 'Add widget').first());
			await escape(launch('Live editor'));
			await launch('Undo').press('Enter');
			await focused(launch('Redo'));
			assert.equal(await card.count(), 0);
			await page.keyboard.press('Enter');
			await focused(launch('Undo'));
			assert.ok((await card.textContent()).includes('Mountain route'));
		},
	);
}

test(
	'An asynchronous WordPress widget form respects intervening keyboard navigation',
	{ skip, timeout: 50000 },
	async (t) => {
		const page = await session(t, { reducedMotion: 'reduce' });
		const board = await draft(page);
		const popup = dialog(page);
		const launch = control(board, 'Add widget').first();
		const calendar = popup.locator('[data-so-widget="WP_Widget_Calendar"]');
		const title = popup.locator('.sop-legacy-form input[name$="[title]"]');
		await launch.press('Enter');
		await calendar.press('Enter');
		await focused(title);
		await page.keyboard.press('Escape');
		await popup.waitFor({ state: 'hidden' });

		const path = /siteorigin-panels(?:%2f|\/)v3(?:%2f|\/)form\b/i;
		let release;
		const wait = new Promise((resolve) => (release = resolve));
		await page.route(
			path,
			async (route) => {
				await wait;
				await route.continue();
			},
			{ times: 1 },
		);
		const styles = control(popup, 'Styles');
		try {
			await launch.press('Enter');
			await Promise.all([page.waitForRequest(path), calendar.press('Enter')]);
			await styles.focus();
			await focused(styles);
		} finally {
			release();
		}
		await title.waitFor();
		await popup.locator('.sop-main-actions .sop-primary:enabled').waitFor();
		await focused(styles);
		await page.keyboard.press('Escape');
		await focused(launch);
		assert.equal(await board.locator('.sop-card-main').count(), 0);
	},
);

test(
	'Screen-specific widget choices leave the registered widget and existing instances intact',
	{ skip, timeout: 55000 },
	async (t) => {
		const page = await session(t);
		for (const block of [false, true]) {
			const board = block ? await gutenberg(page) : await draft(page);
			if (block) await insert(page);
			await control(board, 'One column').click();
			await addText(page, board, 'Harbour notes', 'At dawn.');
			await page.evaluate(() => {
				window.panelsOptions.contextual.default_widgets = [
					'WP_Widget_Text',
					'WP_Widget_Custom_HTML',
				];
				wp.hooks.addFilter(
					'siteorigin.panels.widgetVisible',
					'local/editor-test',
					(visible, widget, definition) => {
						if (widget !== 'WP_Widget_Text') return visible;
						definition.name = 'Changed by an extension';
						return false;
					},
				);
			});
			const popup = dialog(page);
			const text = popup.locator('[data-so-widget="WP_Widget_Text"]');
			await board.locator('.sop-add-widget').first().click();
			await popup.locator('[data-so-widget="WP_Widget_Custom_HTML"]').waitFor();
			assert.equal(await text.count(), 0);
			await page.keyboard.press('Escape');
			await control(board, 'Row 1, Column 1 actions').click();
			const menu = page.getByRole('menuitem');
			await menu.filter({ hasText: 'Add Custom HTML' }).first().waitFor();
			assert.equal(await menu.filter({ hasText: 'Add Text' }).count(), 0);
			await page.keyboard.press('Escape');

			await board.locator('.sop-card-main').first().click();
			assert.equal(await textbox(page, 'Title').inputValue(), 'Harbour notes');
			await textbox(page, 'Title').fill('New harbour notes');
			await apply(page);
			await board.getByText('New harbour notes', { exact: true }).waitFor();
			const name = await page.evaluate(() => {
				wp.hooks.removeFilter('siteorigin.panels.widgetVisible', 'local/editor-test');
				return window.SiteOriginPanelsConfig.widgets.WP_Widget_Text.name;
			});
			assert.equal(name, 'Text');
			await board.locator('.sop-add-widget').first().click();
			await text.waitFor();
			await page.keyboard.press('Escape');
		}
	},
);

test(
	'The admin locale controls Turkish search and sorting while composing text keeps dialogs open',
	{ skip, timeout: 65000 },
	async (t) => {
		const page = await session(t, { reducedMotion: 'reduce' });
		for (const block of [false, true]) {
			const board = block ? await gutenberg(page) : await draft(page);
			if (block) await insert(page);
			await page.evaluate(
				(lang) => {
					document.documentElement.lang = lang;
					const config = window.SiteOriginPanelsConfig;
					config.layouts = {
						city: { name: 'İSTANBUL' },
						island: { name: 'IŞIK ROTALARI' },
					};
					const widgets = config.widgets;
					widgets.WP_Widget_Text.name = 'IŞIK ROTALARI';
					widgets.WP_Widget_Custom_HTML.name = 'İÇERİK';
					widgets.WP_Widget_Calendar.name = 'İSTANBUL';
					window.panelsOptions.instant_open = true;
				},
				block ? 'tr_TR' : 'tr-TR',
			);
			await control(board, 'Two columns').click();
			const modal = dialog(page);
			await menu(board, 'More layout actions', 'Layouts and import');
			const layoutSearch = modal.getByRole('searchbox', { name: 'Search layouts' });
			await layoutSearch.fill('ışık');
			await modal.getByText('IŞIK ROTALARI', { exact: true }).waitFor();
			assert.equal(await modal.getByText('İSTANBUL', { exact: true }).count(), 0);
			await control(modal, 'Cancel').click();
			await modal.waitFor({ state: 'hidden' });

			await board.locator('.sop-add-widget').first().click();
			const search = modal.getByRole('searchbox', { name: 'Search widgets' });
			const options = ['WP_Widget_Text', 'WP_Widget_Custom_HTML', 'WP_Widget_Calendar'];
			for (const [q, expected] of [
				['', options],
				['istanbul', [options[2]]],
				['içerik', [options[1]]],
				['ışık', [options[0]]],
			]) {
				await search.fill(q);
				const matches = await modal
					.locator('[data-so-widget]')
					.evaluateAll(
						(entries, ids) =>
							entries
								.map((item) => item.dataset.soWidget)
								.filter((id) => ids.includes(id)),
						options,
					);
				assert.deepEqual(matches, expected);
			}
			await composingInput(search);
			await search.press('Enter');
			const title = textbox(page, 'Title');
			await title.fill('京都の');
			await composingInput(title);
			assert.equal(await board.locator('.sop-card-main').count(), 0);
			const name = '京都の案内 · Café';
			await title.fill(name);
			await title.press('Control+Enter');
			await modal.waitFor({ state: 'hidden' });
			await board.locator('.sop-card-main').waitFor();
			const result = block
				? (await getBlocks(page))[0].attributes.panelsData
				: await layout(page);
			assert.deepEqual(
				result.widgets.map((item) => item.title),
				[name],
			);
		}
	},
);

test(
	'Divider cancellation, precise ratios and narrow columns respect focus in both editors',
	{ skip, timeout: 85000 },
	async (t) => {
		const page = await session(t, {
			viewport: { width: 1536, height: 974 },
			reducedMotion: 'reduce',
		});
		const source = {
			grids: [{ cells: 2, ratio: 2, ratio_direction: 'right' }, { cells: 2 }],
			grid_cells: [
				{ grid: 0, index: 0, weight: 1 / 3 },
				{ grid: 0, index: 1, weight: 2 / 3 },
				{ grid: 1, index: 0, weight: 0.01 },
				{ grid: 1, index: 1, weight: 0.99 },
			],
			widgets: [],
		};
		for (const block of [false, true]) {
			const board = block ? await gutenberg(page) : await draft(page);
			if (block) {
				await insert(page, { panelsData: source });
				await board.waitFor();
				if (await board.locator('.sop-preview-edit').count())
					await board.locator('.sop-preview-edit').click();
			} else await page.evaluate((data) => window.soPanelsBuilderView.setData(data), source);
			const read = async () =>
				block ? (await getBlocks(page))[0].attributes.panelsData : await layout(page);
			const modal = dialog(page);
			const value = async (item) => Number(await item.getAttribute('aria-valuenow'));
			const resize = async (divider, cancel) => {
				await divider.scrollIntoViewIfNeeded();
				const box = await divider.boundingBox();
				const x = box.x + box.width / 2;
				const y = box.y + box.height / 2;
				await page.mouse.move(x, y);
				await page.mouse.down();
				try {
					await page.mouse.move(x + 50, y, { steps: 4 });
					assert.ok((await value(divider)) > 33.33);
					assert.equal(
						await divider.evaluate((e) => e === e.ownerDocument.activeElement),
						true,
					);
					assert.equal((await read()).grid_cells[0].weight, 1 / 3);
					if (cancel) {
						const position = await value(divider);
						await keepControl(divider, [
							{ key: 'Escape', keyCode: 27, isComposing: true },
							{ key: 'Escape', keyCode: 27, ctrlKey: true, altKey: true },
							{ key: 'Escape', keyCode: 27, repeat: true },
						]);
						assert.equal(await value(divider), position);
						await page.keyboard.press('Escape');
						assert.equal(await value(divider), 33.33);
					}
				} finally {
					await page.mouse.up();
				}
			};
			const handle = board.getByRole('separator').first();
			await resize(handle, true);
			assert.equal((await read()).grid_cells[0].weight, 1 / 3);
			await control(board, 'Edit Row 1').click();
			const preview = modal.getByRole('separator');
			await resize(preview, true);
			await modal.getByText('Exact widths and ratios', { exact: true }).click();
			const field = modal.locator('.sop-width input').first();
			await field.fill('17.25');
			await field.press('Escape');
			assert.equal(Number(await field.inputValue()), 33.33);
			await field.fill('');
			await field.fill('33.33');
			await field.press('Enter');
			assert.equal(await field.evaluate((e) => e === e.ownerDocument.activeElement), true);
			await apply(page);
			const saved = await read();
			assert.deepEqual(
				saved.grid_cells.map((cell) => cell.weight),
				source.grid_cells.map((cell) => cell.weight),
			);
			assert.equal(saved.grids[0].ratio, 2);
			assert.equal(saved.grids[0].ratio_direction, 'right');

			await control(board, 'Edit Row 2').click();
			assert.equal(await preview.getAttribute('aria-valuemin'), '1');
			await preview.press('ArrowLeft');
			assert.equal(await value(preview), 1);
			await preview.press('ArrowRight');
			assert.equal(await value(preview), 2);
			await apply(page);
			assert.equal((await read()).grid_cells[2].weight, 0.02);
			await resize(handle, false);
			assert.ok((await read()).grid_cells[0].weight > 1 / 3);
		}
	},
);

test(
	'Gutenberg wraps narrow and unequal columns before the first board paint',
	{ skip, timeout: 50000 },
	async (t) => {
		const page = await session(t, {
			viewport: { width: 1440, height: 960 },
			reducedMotion: 'reduce',
		});
		const board = await gutenberg(page);
		await page.evaluate(() => {
			window.SiteOriginPanelsConfig.settings['layout-block-default-mode'] = 'preview';
		});
		const grid_cells = [0.5, 0.5, 0.02, 0.98].map((weight, i) => ({
			grid: Math.floor(i / 2),
			index: i % 2,
			weight,
		}));
		const widgets = grid_cells.map(({ grid, index }, i) => ({
			title: 'Walk ' + (i + 1),
			text: 'Along the ridge.',
			panels_info: { class: 'WP_Widget_Text', grid, cell: index },
		}));
		await insert(page, {
			panelsData: { grids: [{ cells: 2 }, { cells: 2 }], grid_cells, widgets },
		});
		const edit = board.locator('.sop-preview-edit');
		await edit.waitFor();
		const before = await getBlocks(page);
		await board.evaluate((node) => {
			node.style.maxWidth = '390px';
			const host = node.ownerDocument.defaultView;
			node.firstWrapCount = new Promise((resolve) => {
				const observer = new host.MutationObserver(() => {
					if (node.querySelectorAll('.sop-columns').length !== 2) return;
					observer.disconnect();
					host.requestAnimationFrame(() => {
						resolve(node.querySelectorAll('.sop-columns--wrapped').length);
					});
				});
				observer.observe(node, { childList: true, subtree: true });
			});
		});
		await edit.click();
		await board.locator('.sop-card-main').last().waitFor();
		await board.locator('[data-so-row-index="1"] .sop-columns--wrapped').waitFor();
		assert.equal(await board.evaluate((node) => node.firstWrapCount), 2);
		assert.equal(await board.getByRole('separator').count(), 0);
		await board.evaluate((node) => node.style.removeProperty('max-width'));
		await board.getByRole('separator').waitFor();
		assert.equal(await board.locator('.sop-columns--wrapped').count(), 1);
		assert.equal(await board.locator('.sop-card-main').count(), 4);
		assert.deepEqual(await getBlocks(page), before);
	},
);

test(
	'Five-column rows wrap and return to their measured widths as the editor pane resizes',
	{ skip, timeout: 45000 },
	async (t) => {
		const page = await session(t, {
			viewport: { width: 1550, height: 920 },
			reducedMotion: 'reduce',
		});
		const board = await draft(page);
		await page.evaluate(() =>
			window.soPanelsBuilderView.setData({
				grids: [{ cells: 5 }],
				grid_cells: [0, 1, 2, 3, 4].map((index) => ({ grid: 0, index, weight: 0.2 })),
				widgets: [0, 1, 2, 3, 4].map((cell) => ({
					title: 'View ' + cell,
					text: 'Weather',
					panels_info: { class: 'WP_Widget_Text', grid: 0, cell, id: cell },
				})),
			}),
		);
		const divider = board.getByRole('separator');
		await divider.last().waitFor();
		const original = await layout(page);
		for (let i = 0; i < 4; i++) {
			await board.evaluate((el) => {
				el.style.maxWidth = '525px';
			});
			await board.locator('.sop-columns--wrapped').waitFor();
			assert.equal(await divider.count(), 0);
			await board.evaluate((el) => {
				el.style.removeProperty('max-width');
			});
			await divider.last().waitFor();
			assert.equal(await divider.count(), 4);
			assert.equal(await board.locator('.sop-card-main').count(), 5);
		}
		assert.deepEqual(await layout(page), original);
	},
);

test(
	'Clearing a border color or video returns focus without clearing neighboring settings',
	{ skip, timeout: 55000 },
	async (t) => {
		const page = await session(t);
		const fallback = '/trails.mp4';
		const source = {
			grids: [
				{
					cells: 1,
					style: {
						border_color: '#884499',
						border_thickness: '3px',
						clip: 818,
						clip_fallback: fallback,
					},
				},
			],
			grid_cells: [{ grid: 0, weight: 1 }],
			widgets: [],
		};
		for (const block of [false, true]) {
			const board = block ? await gutenberg(page) : await draft(page);
			await page.evaluate(() => {
				wp.hooks.addFilter(
					'siteorigin.panels.styleFields',
					'editor-test/clip',
					(fields) => ({
						...fields,
						clip: { type: 'video_background', label: 'Clip', group: 'design' },
					}),
				);
				// Use the built-in editor for this fixture, even with Premium present.
				wp.hooks.addFilter(
					'siteorigin.panels.styleControl',
					'editor-test/use-core',
					(control, field) => (field.name === 'clip' ? null : control),
					999,
				);
			});
			if (block) {
				await insert(page, { panelsData: source });
				await board.waitFor();
				const edit = board.locator('.sop-preview-edit');
				if (await edit.count()) await edit.click();
			} else await page.evaluate((data) => window.soPanelsBuilderView.setData(data), source);
			await control(board, 'Styles for Row 1').click();
			const modal = dialog(page);
			await modal.getByRole('searchbox').first().fill('design');
			await control(modal, 'Clear Border color').press('Enter');
			await focused(textbox(page, 'Border color'));
			const clip = modal.locator('[data-so-style-field="clip"]');
			await control(clip, 'Remove selected video').press('Enter');
			await focused(control(clip, 'Choose video'));
			await apply(page);
			const updated = block
				? (await getBlocks(page))[0].attributes.panelsData
				: await layout(page);
			assert.deepEqual(updated.grids[0].style, {
				border_thickness: '3px',
				clip: '0',
				clip_fallback: fallback,
			});
		}
	},
);

for (const mode of ['Classic', 'Gutenberg'])
	test(
		mode + ' restores shadow and background transparency and keeps theme color tokens',
		{ skip, timeout: 65000 },
		async (t) => {
			const page = await session(t);
			const block = mode === 'Gutenberg';
			let board = block ? await gutenberg(page) : await draft(page);
			const style = {
				background: 'rgba(17, 34, 51, 0.4)',
				font_color: 'var(--wp--preset--color--ink)',
				link_color: '#e93',
				box_shadow: true,
				box_shadow_color: '#AB5',
				box_shadow_opacity: 0,
				box_shadow_hover: true,
				box_shadow_hover_color: '#16387280',
			};
			const source = {
				grids: [{ cells: 1, style }],
				grid_cells: [{ grid: 0, weight: 1 }],
				widgets: [
					{
						panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0, id: 0 },
						text: 'Coast',
					},
				],
			};
			if (block) await insert(page, { panelsData: source });
			else await page.evaluate((data) => window.soPanelsBuilderView.setData(data), source);
			const read = async () =>
				(block ? (await getBlocks(page))[0].attributes.panelsData : await layout(page))
					.grids[0].style;
			const modal = dialog(page);
			const picker = (id) =>
				modal.locator('[data-so-style-field="' + id + '"] input[type=color]');
			const slider = (label) =>
				modal.getByRole('slider', { name: label + ' opacity', exact: true });
			async function open() {
				await board.waitFor();
				const edit = board.locator('.sop-preview-edit');
				if (await edit.count()) await edit.click();
				await control(board, 'Styles for Row 1').click();
				await modal.getByRole('searchbox').first().fill('design');
			}
			await page.evaluate(() => {
				window.panelsOptions.wpColorPickerOptions = {
					palettes: [{ name: 'Kelp', color: 'rgba(35,91,70,.35)' }],
				};
				wp.hooks.addFilter(
					'siteorigin.panels.styleFields',
					'editor-test/colors',
					(fields) => ({
						...fields,
						font_color: { ...fields.font_color, alpha: true },
						link_color: { ...fields.link_color, alpha: true },
					}),
				);
			});
			await open();
			assert.equal(await picker('background').inputValue(), '#112233');
			assert.equal(await picker('box_shadow_color').inputValue(), '#aabb55');
			assert.equal(await picker('box_shadow_hover_color').inputValue(), '#163872');
			assert.equal(await slider('Background color').inputValue(), '40');
			assert.equal(await slider('Shadow').inputValue(), '0');
			assert.equal(await slider('Hover shadow').inputValue(), '50');
			const swatch = (id) =>
				picker(id).evaluate((el) => {
					const style = getComputedStyle(el);
					return [
						style.backgroundImage !== 'none',
						style.getPropertyValue('--sop-color-alpha').trim(),
					];
				});
			assert.deepEqual(await swatch('background'), [true, '0.4']);
			assert.deepEqual(await swatch('box_shadow_color'), [true, '0']);
			assert.equal(await slider('Text color').count(), 0, 'A theme token does not imply RGB');
			await apply(page);
			assert.deepEqual(await read(), style);

			// A reset must clear both halves of an old split shadow. A
			// subsequently typed hex color should no longer be transparent.
			await open();
			await control(modal, 'Reset styles').press('Enter');
			await control(modal, 'Reset styles').press('Enter');
			await focused(modal.getByRole('searchbox', { name: 'Search settings' }));
			await modal.getByRole('checkbox', { name: 'Shadow', exact: true }).check();
			await modal
				.locator('[data-so-style-field=box_shadow_color]')
				.getByRole('textbox', { name: 'Color', exact: true })
				.fill('#444444');
			assert.equal(await slider('Shadow').inputValue(), '100');
			await apply(page);
			assert.deepEqual(await read(), { box_shadow: true, box_shadow_color: '#444444' });
			await control(board, 'Undo').press('Enter');
			assert.deepEqual(await read(), style);

			await open();
			await picker('background').fill('#654321');
			assert.equal(
				await textbox(page, 'Background color').inputValue(),
				'rgba(101,67,33,0.4)',
			);
			await slider('Background color').press('ArrowUp');
			assert.equal(await slider('Background color').getAttribute('aria-valuetext'), '41%');
			assert.deepEqual(await swatch('background'), [true, '0.41']);
			await slider('Shadow').press('ArrowUp');
			await slider('Hover shadow').press('Home');
			await control(modal, 'Use Kelp for Link color').click();
			assert.equal(await slider('Link color').inputValue(), '35');
			await apply(page);
			assert.deepEqual(await read(), {
				...style,
				background: 'rgba(101,67,33,0.41)',
				link_color: 'rgba(35,91,70,.35)',
				box_shadow_opacity: 1,
				box_shadow_hover_color: 'rgba(22,56,114,0)',
			});
			if (block) board = await gutenberg(page, await saveBlock(page));
			else await saveClassic(page);
			await open();
			assert.equal(await slider('Background color').inputValue(), '41');
			assert.equal(await slider('Shadow').inputValue(), '1');
			assert.equal(await slider('Hover shadow').inputValue(), '0');
			assert.equal(await textbox(page, 'Text color').inputValue(), style.font_color);
			assert.equal(await textbox(page, 'Link color').inputValue(), 'rgba(35,91,70,.35)');
		},
	);

for (const mode of ['Classic', 'Gutenberg'])
	test(
		mode + ' measurements keep legacy values and use the filtered units only on edit',
		{ skip, timeout: 60000 },
		async (t) => {
			const page = await session(t);
			const block = mode === 'Gutenberg';
			const board = block ? await gutenberg(page) : await draft(page);
			const style = {
				padding: '12  9 3 0',
				gutter: 0,
				bottom_margin: '1.5cm',
				tablet_padding: '0 -1.5dvh',
				mobile_padding: '4q',
			};
			const source = {
				grids: [{ cells: 2, style }],
				grid_cells: [
					{ grid: 0, weight: 0.5 },
					{ grid: 0, weight: 0.5 },
				],
				widgets: [],
			};
			if (block) {
				await insert(page, { panelsData: source });
				await board.waitFor();
				const edit = board.locator('.sop-preview-edit');
				if (await edit.count()) await edit.click();
			} else await page.evaluate((data) => window.soPanelsBuilderView.setData(data), source);
			const read = async () =>
				block ? (await getBlocks(page))[0].attributes.panelsData : layout(page);
			const modal = dialog(page);
			async function open() {
				await control(board, 'Styles for Row 1').click();
				await modal.getByRole('searchbox').first().fill('layout');
			}
			const measure = (field) =>
				modal.locator('[data-so-style-field="' + field + '"] .sop-measure');
			const unit = (field) => measure(field).locator('select');
			const before = await read();
			await page.evaluate(() => {
				window.changes = 0;
				wp.hooks.addAction(
					'siteorigin.panels.changed',
					'editor-test/measurements',
					() => window.changes++,
				);
			});
			await open();
			assert.equal(await unit('bottom_margin').inputValue(), 'cm');
			assert.equal(await unit('tablet_padding').inputValue(), 'dvh');
			assert.equal(await unit('mobile_padding').inputValue(), 'q');
			for (const key of Object.keys(style)) await measure(key).locator('input').press('Tab');
			await apply(page);
			await modal.waitFor({ state: 'hidden' });
			assert.deepEqual(await read(), before);
			assert.equal(await page.evaluate(() => window.changes), 0);

			// Reopen after a theme changes the available choices. Old units stay visible.
			await page.evaluate(() => {
				window.SiteOriginPanelsConfig.measurements = ['rem', 'cqi', '%'];
			});
			await open();
			assert.deepEqual(await unit('padding').locator('option').allTextContents(), [
				'rem',
				'cqi',
				'%',
			]);
			assert.equal(await unit('bottom_margin').inputValue(), 'cm');
			const field = measure('padding').locator('input');
			await field.fill('8 0 -2.25 3');
			await field.press('Tab');
			assert.equal(await field.inputValue(), '8rem 0 -2.25rem 3rem');
			await unit('padding').selectOption('cqi');
			await apply(page);
			await modal.waitFor({ state: 'hidden' });
			assert.deepEqual((await read()).grids[0].style, {
				...style,
				padding: '8cqi 0cqi -2.25cqi 3cqi',
			});
			await control(board, 'Undo').click();
			assert.deepEqual(await read(), before);
		},
	);

for (const mode of ['Classic', 'Gutenberg'])
	test(
		mode +
			' keeps untouched row metadata and protects pending column edits from an accidental close',
		{ skip, timeout: 75000 },
		async (t) => {
			const page = await session(t);
			const isBlock = mode === 'Gutenberg';
			const board = isBlock ? await gutenberg(page) : await draft(page);
			const source = {
				grids: [{ cells: 2, style: null }],
				grid_cells: [
					{ grid: 0, weight: 0.5, index: 0, style: null },
					{ grid: 0, weight: 0.5, index: 1, style: [] },
				],
				widgets: [
					{
						panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0, id: 0 },
						title: 'Headland',
						text: 'Sea and sky',
					},
					{
						panels_info: {
							class: 'SiteOrigin_Panels_Widgets_Layout',
							grid: 0,
							cell: 1,
							id: 1,
						},
						panels_data: '""',
					},
				],
			};
			if (isBlock) {
				await insert(page, { panelsData: source });
				await board.waitFor();
				const edit = board.locator('.sop-preview-edit');
				if (await edit.count()) await edit.click();
			} else await page.evaluate((data) => window.soPanelsBuilderView.setData(data), source);
			await board.locator('.sop-row').waitFor();
			const saved = async () =>
				isBlock ? (await getBlocks(page))[0].attributes.panelsData : layout(page);
			const modal = dialog(page);
			const before = await saved();
			await page.evaluate(() => {
				window.publishedChanges = 0;
				wp.hooks.addAction(
					'siteorigin.panels.changed',
					'editor-test/untouched',
					() => window.publishedChanges++,
				);
			});
			const count = () => page.evaluate(() => window.publishedChanges);
			async function column() {
				await menu(board, 'Row 1, Column 2 actions', 'Column styles');
				await modal.getByRole('searchbox').first().fill('Background color');
				return textbox(page, 'Background color');
			}
			await control(board, 'Styles for Row 1').click();
			await apply(page);
			await modal.waitFor({ state: 'hidden' });
			await column();
			await apply(page);
			await modal.waitFor({ state: 'hidden' });
			await board.locator('.sop-card-main').first().click();
			await apply(page);
			await modal.waitFor({ state: 'hidden' });
			await board.locator('.sop-card-main').nth(1).click();
			await modal.locator('[data-so-editor="field"]').first().waitFor();
			await apply(page);
			await modal.waitFor({ state: 'hidden' });
			assert.equal(await count(), 0);
			assert.deepEqual(await saved(), before);
			const input = await column();
			await input.fill('#225588');
			await input.press('Escape');
			await control(modal, 'Keep editing').click();
			assert.equal(await input.inputValue(), '#225588');
			await page.waitForFunction(
				() => document.activeElement?.getAttribute('aria-label') === 'Background color',
			);
			await control(modal, 'Cancel').click();
			await control(modal, 'Discard changes').click();
			await modal.waitFor({ state: 'hidden' });
			assert.equal(await count(), 0);
			assert.deepEqual(await saved(), before);
			await column();
			await input.fill('#225588');
			await input.fill('');
			await input.press('Escape');
			await modal.waitFor({ state: 'hidden' });
			assert.equal(await count(), 0);
			await column();
			await input.fill('#225588');
			await apply(page);
			await modal.waitFor({ state: 'hidden' });
			assert.equal(await count(), 1);
			assert.equal((await saved()).grid_cells[1].style.background, '#225588');
			await control(board, 'Undo').click();
			assert.deepEqual(await saved(), before);

			// A provider can change a value at Apply time without any typing.
			await page.evaluate(() => {
				wp.hooks.addFilter(
					'siteorigin.panels.beforeApplyWidget',
					'editor-test/record',
					(next) => ({
						...next,
						instance: { ...next.instance, title: 'Recorded at review' },
					}),
				);
			});
			await board.locator('.sop-card-main').first().click();
			await apply(page);
			await modal.waitFor({ state: 'hidden' });
			assert.equal((await saved()).widgets[0].title, 'Recorded at review');
			assert.equal((await saved()).widgets[1].panels_data, '""');

			// Apply and save still needs to save earlier edits to the page,
			// even if the column currently being inspected is unchanged.
			const id = isBlock
				? await page.evaluate(() => wp.data.select('core/editor').getCurrentPostId())
				: Number(await page.locator('#post_ID').inputValue());
			await column();
			await modal.getByRole('checkbox', { name: 'Save all changes now' }).check();
			if (isBlock) {
				await control(modal, 'Apply and save').click();
				await page.waitForFunction(() => {
					const editor = wp.data.select('core/editor');
					return (
						!editor.isSavingPost() &&
						editor.didPostSaveRequestSucceed() &&
						editor.getCurrentPost()?.content?.includes('Recorded at review')
					);
				});
			} else {
				await classicSaveReady(page);
				await Promise.all([
					page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
					control(modal, 'Apply and save').click(),
				]);
				await board.waitFor();
			}
			const persisted = await post(page, id);
			assert.equal(persisted.status, 'draft');
			assert.match(persisted.content.raw, /Recorded at review/);
		},
	);

for (const isBlock of [false, true]) {
	test(
		(isBlock ? 'Gutenberg' : 'Classic') +
			' explains visibility settings without changing button names and follows edits and undo',
		{ skip, timeout: 60000 },
		async (t) => {
			const page = await session(t, { viewport: { width: 1360, height: 930 } });
			const board = isBlock ? await gutenberg(page) : await draft(page);
			await page.evaluate(() => {
				wp.hooks.addFilter(
					'siteorigin.panels.styleFields',
					'test/notice',
					(fields, context) =>
						context.type === 'widget'
							? {
									...fields,
									disable_mobile: { type: 'checkbox', label: 'Hide on phones' },
								}
							: fields,
				);
			});
			const source = {
				grids: [
					{
						cells: 2,
						style: {
							disable_logged_out: true,
							disable_desktop: '0',
							toggle_scheduling: false,
							toggle_scheduling_toggle_date_from: '2026-12-21',
						},
					},
					{ cells: 1, style: { disable_row: false, disable_desktop: 'off' } },
				],
				grid_cells: [
					{ grid: 0, weight: 0.5, style: { disable_tablet: true } },
					{ grid: 0, weight: 0.5 },
					{ grid: 1, weight: 1 },
				],
				widgets: [
					{
						text: 'Summit',
						panels_info: {
							class: 'WP_Widget_Text',
							label: 'Mountain',
							grid: 0,
							cell: 0,
							style: { disable_mobile: true },
						},
					},
					{
						text: 'Ponies',
						siteoriginPremium: {
							toggle_user_role: { enabled: true, roles: { subscriber: true } },
							toggle_scheduling: true,
							toggle_scheduling_toggle_date_to: '2030-05-02',
						},
						panels_info: { class: 'WP_Widget_Text', label: 'Field', grid: 0, cell: 1 },
					},
					{
						text: 'Beach',
						panels_info: {
							class: 'WP_Widget_Text',
							label: 'Coast',
							grid: 1,
							cell: 0,
							style: {
								toggle_user_role: false,
								toggle_user_role_roles: { editor: true },
							},
						},
					},
				],
			};
			if (isBlock) {
				await insert(page, { panelsData: source });
				await board.waitFor();
				const edit = board.locator('.sop-preview-edit');
				if (await edit.count()) await edit.click();
			} else await page.evaluate((data) => window.soPanelsBuilderView.setData(data), source);
			await board.locator('.sop-row').first().waitFor();
			const first = board.locator('.sop-card').first();
			const button = first.locator('.sop-card-main');
			const inspect = (locator) =>
				locator.evaluate(
					(node) =>
						node.ownerDocument.getElementById(node.getAttribute('aria-describedby'))
							?.textContent,
				);
			const check = async () => {
				assert.equal(await board.locator('.so-hidden-row').count(), 1);
				assert.equal(await board.locator('.so-hidden-cell').count(), 1);
				assert.equal(await board.locator('.so-hidden-widget').count(), 2);
				assert.equal(
					await inspect(board.locator('.so-hidden-row .sop-row-label')),
					'Visibility settings · Hide for signed-out visitors',
				);
				assert.equal(
					await inspect(
						board.locator('.so-hidden-cell .sop-column-head .sop-btn').first(),
					),
					'Visibility settings · Hide on tablets',
				);
				assert.equal(await inspect(button), 'Visibility settings · Hide on phones');
				assert.equal(
					await inspect(board.locator('.so-hidden-widget .sop-card-main').nth(1)),
					'Visibility settings · User role rules · Schedule',
				);
				assert.equal(await control(board, 'Row 1').count(), 1);
				assert.equal(await control(board, 'Mountain actions').count(), 1);
				assert.equal(await control(board, 'Edit widget Mountain Summit').count(), 1);
				assert.equal(
					await button.getAttribute('title'),
					'Edit Mountain · Visibility settings · Hide on phones',
				);
			};
			await check();
			const modal = dialog(page);
			await menu(first, 'Mountain actions', 'Widget styles');
			await modal.getByRole('searchbox').first().fill('Hide on phones');
			await modal.getByRole('checkbox', { name: 'Hide on phones', exact: true }).uncheck();
			await apply(page);
			await modal.waitFor({ state: 'hidden' });
			assert.equal(await first.locator('.sop-visibility').count(), 0);
			assert.equal(await button.getAttribute('aria-describedby'), null);
			assert.equal(await button.getAttribute('title'), 'Edit Mountain');
			await control(board, 'Undo').click();
			await first.locator('.sop-visibility').waitFor();
			await check();
			await page.setViewportSize({ width: 390, height: 844 });
			await board.evaluate((node) => node.setAttribute('dir', 'rtl'));
			await button.scrollIntoViewIfNeeded();
			await first.locator('.sop-visibility').waitFor();
			assert.ok(await board.evaluate((node) => node.scrollWidth <= node.clientWidth + 1));
			await button.focus();
			await button.press('Enter');
			await modal.waitFor();
			await control(modal, 'Cancel').click();
			await modal.waitFor({ state: 'hidden' });
			await check();
		},
	);
}

async function navigationShortcuts(handle, key, read) {
	const before = JSON.stringify(await read());
	// Apple VoiceOver navigation uses Control+Option with the arrow keys.
	await handle.press('Control+Alt+' + key);
	assert.ok(JSON.stringify(await read()) === before, key + ' with Control+Option');
	// Construct the remaining combinations in the owning editor so that
	// browser navigation and desktop shortcuts stay outside this check.
	await handle.evaluate((node, key) => {
		const Keyboard = node.ownerDocument.defaultView.KeyboardEvent;
		const handled = new Keyboard('keydown', { bubbles: true, cancelable: true, key });
		handled.preventDefault();
		node.dispatchEvent(handled);
		const commands = [
			{ altKey: true },
			{ metaKey: true },
			{ ctrlKey: true },
			{ isComposing: true },
			{ shiftKey: true, key: key === 'ArrowLeft' ? 'Home' : key },
		];
		for (const command of commands)
			node.dispatchEvent(
				new Keyboard('keydown', { bubbles: true, cancelable: true, key, ...command }),
			);
	}, key);
	assert.ok(JSON.stringify(await read()) === before, key + ' modified or composing');
}

async function longBoard(page, block) {
	const grids = Array.from({ length: 6 }, (_, i) => ({ cells: 1, label: 'Stop ' + i }));
	const data = {
		grids,
		grid_cells: grids.map((_, grid) => ({ grid, weight: 1 })),
		widgets: grids.flatMap((_, grid) =>
			Array.from({ length: grid ? 1 : 12 }, (_, i) => ({
				title: 'Walk ' + grid + '-' + i,
				text: 'On foot',
				panels_info: {
					class: 'WP_Widget_Text',
					grid,
					cell: 0,
					widget_id: grid + '-' + i,
				},
			})),
		),
	};
	const board = block ? await gutenberg(page) : await draft(page);
	if (block) {
		await insert(page, { panelsData: data });
		await board.waitFor();
		const edit = board.locator('.sop-preview-edit');
		if (await edit.count()) await edit.click();
	} else await page.evaluate((data) => window.soPanelsBuilderView.setData(data), data);
	return board;
}

test(
	'Repeated keyboard moves keep the row heading and widget card visible on a long page',
	{ skip, timeout: 85000 },
	async (t) => {
		const page = await session(t, { viewport: { width: 1370, height: 728 } });
		async function move(handles, count, item, total) {
			await handles.first().evaluate((node) => {
				node.scrollIntoView({ block: 'center' });
				node.focus({ preventScroll: true });
			});
			const label = await handles.first().getAttribute('aria-label');
			assert.equal(
				await handles.first().getAttribute('aria-keyshortcuts'),
				'ArrowUp ArrowDown',
			);
			for (let i = 1; i <= count * 2; i++) {
				// A locator press can scroll a handle back into view by itself.
				await page.keyboard.press(i <= count ? 'ArrowDown' : 'ArrowUp');
				const index = i <= count ? i : count * 2 - i;
				const observed = await handles.nth(index).evaluate(async (node) => {
					const doc = node.ownerDocument;
					const view = doc.defaultView;
					await new Promise((done) =>
						view.requestAnimationFrame(() => view.requestAnimationFrame(done)),
					);
					const item = node
						.closest('.sop-card, .sop-row-heading')
						.getBoundingClientRect();
					const box = node.getBoundingClientRect();
					const hit = doc.elementFromPoint(
						box.left + box.width / 2,
						box.top + box.height / 2,
					);
					return {
						label: node.getAttribute('aria-label'),
						focused: doc.activeElement === node,
						announcement: node
							.closest('.sop-board')
							.querySelector('[role="status"][aria-atomic="true"]')?.textContent,
						visible:
							node.contains(hit) &&
							item.top >= -1 &&
							item.bottom <= view.innerHeight + 1,
					};
				});
				assert.deepEqual(
					observed,
					{
						label,
						focused: true,
						announcement:
							'Moved ' + item + ' to position ' + (index + 1) + ' of ' + total,
						visible: true,
					},
					label + ' at ' + index,
				);
			}
		}
		for (const block of [false, true]) {
			const board = await longBoard(page, block);
			if (block) await board.evaluate((node) => node.setAttribute('dir', 'rtl'));
			const read = () => (block ? getBlocks(page) : layout(page));
			const rows = board.locator('.so-row-move');
			const cards = board.locator('.sop-card .sop-handle');
			if (!block) {
				// Let the new post title add its permalink before recording
				// the exact scrolling of each move in the Classic editor.
				await rows.first().focus();
				await classicSaveReady(page);
			}
			await navigationShortcuts(rows.first(), 'ArrowDown', read);
			await navigationShortcuts(cards.first(), 'ArrowDown', read);
			const status = await board
				.locator('.sop-board [role="status"][aria-atomic="true"]')
				.elementHandle();
			await move(rows, 4, 'row', 6);
			await move(cards, 11, 'widget', 12);
			assert.ok(await status.evaluate((node) => node.isConnected));
		}
	},
);

test(
	'Keyboard focus follows a moved item and stays beside a deletion in each canvas',
	{ skip, timeout: 100000 },
	async (t) => {
		const page = await session(t, { viewport: { width: 1370, height: 728 } });
		async function act(target, item, destination) {
			await target.press('Shift+F10');
			await page.getByRole('menuitem', { name: item, exact: true }).press('Enter');
			if (destination !== undefined)
				await dialog(page)
					.getByRole('combobox', { name: 'Destination' })
					.selectOption(String(destination));
			const confirm = destination !== undefined ? 'Move' : 'Delete';
			await control(dialog(page), confirm).press('Enter');
			await control(page, confirm).waitFor({ state: 'hidden' });
		}
		async function focused(target) {
			// Don't use focus(), a screenshot or a locator press here. Each can
			// scroll an otherwise invisible target back into the viewport.
			const state = await target.evaluate(async (node) => {
				const doc = node.ownerDocument;
				const view = doc.defaultView;
				await new Promise((resolve) =>
					view.requestAnimationFrame(() => view.requestAnimationFrame(resolve)),
				);
				const box = node.getBoundingClientRect();
				return {
					focused: node === doc.activeElement,
					visible: node.contains(
						doc.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2),
					),
				};
			});
			assert.deepEqual(state, { focused: true, visible: true }, String(target));
		}
		for (const mode of ['classic', 'block', 'live']) {
			let board = await longBoard(page, mode === 'block');
			if (mode === 'live') {
				await control(board, 'Live editor').press('Enter');
				board = page.locator('.sop-live-editor');
			}
			const row = (n) => board.locator('[data-so-row-index="' + n + '"]');
			const card = (title) => board.locator('.sop-card-main').filter({ hasText: title });
			const column = (r, c) => row(r).locator('.sop-column-head > button').nth(c);
			await act(card('Walk 0-8'), 'Move to…', 5);
			await focused(row(5).locator('.sop-card-main').last());
			await act(card('Walk 5-0'), 'Delete widget');
			await focused(card('Walk 0-8'));
			await act(card('Walk 0-8'), 'Delete widget');
			await focused(row(5).locator('.sop-add-widget'));
			await act(row(5).locator('.sop-row-label'), 'Delete row');
			await focused(row(4).locator('.sop-row-label'));
			await act(column(1, 0), 'Move column…', 4);
			await focused(column(4, 1));
			await act(column(4, 1), 'Delete column');
			await focused(column(4, 0));
			if (mode === 'live') {
				for (let n = 4; n >= 0; n--)
					await act(row(n).locator('.sop-row-label'), 'Delete row');
				await focused(board.locator('.sop-toolbar button:enabled').first());
			}
		}
	},
);

test(
	'Repeated Gutenberg keyboard moves retain the handle and commands on other rows use current data',
	{ skip, timeout: 55000 },
	async (t) => {
		const page = await session(t, { viewport: { width: 1640, height: 960 } });
		const board = await gutenberg(page);
		const rows = ['North', 'East', 'South', 'West'];
		const widgets = [];
		for (const [index, label] of rows.entries()) {
			for (const point of ['A', 'B', 'C']) {
				const title = label + ' ' + point;
				widgets.push({
					title,
					text: 'Walk ' + title,
					panels_info: {
						class: 'WP_Widget_Text',
						widget_id: 'guide-' + widgets.length,
						id: widgets.length,
						grid: index,
						cell: 0,
						label: title,
					},
				});
			}
		}
		await insert(page, {
			panelsData: {
				grids: rows.map((label) => ({ label, cells: 2 })),
				grid_cells: rows.flatMap((_, grid) =>
					[0, 1].map((index) => ({ grid, index, weight: 0.5 })),
				),
				widgets,
			},
		});
		await board.waitFor();
		if (await board.locator('.sop-preview-edit').count())
			await board.locator('.sop-preview-edit').click();
		const data = async () => (await getBlocks(page))[0].attributes.panelsData;
		const focused = async (target) => {
			const current = await target.evaluate(
				(node) => node === node.ownerDocument.activeElement,
			);
			assert.equal(current, true);
		};
		const handles = board.locator('.so-row-move');
		await page.evaluate(() => {
			wp.hooks.addFilter(
				'siteorigin.panels.menuActions',
				'test/later',
				(items, { context }) => {
					if (context === 'widget')
						window.deferredAction = items.find(
							(item) => item.label === 'Duplicate',
						)?.run;
					return items;
				},
			);
		});
		await control(board, 'North A actions').click();
		const actions = page.getByRole('menu', { name: 'North A actions' });
		await actions.waitFor();
		await page.keyboard.press('Escape');
		await actions.waitFor({ state: 'hidden' });
		await handles.first().focus();
		for (const index of [1, 2]) {
			await page.keyboard.press('ArrowDown');
			await board.locator('.sop-row').nth(index).filter({ hasText: 'North' }).waitFor();
			await focused(handles.nth(index));
		}
		assert.deepEqual(
			(await data()).grids.map((row) => row.label),
			['East', 'South', 'North', 'West'],
		);
		const moved = board.locator('.sop-row').nth(2);
		const cards = moved.locator('.sop-card .sop-handle');
		await cards.first().focus();
		for (const index of [1, 2]) {
			await page.keyboard.press('ArrowDown');
			await moved
				.locator('.sop-card-main')
				.nth(index)
				.getByText('North A', { exact: true })
				.first()
				.waitFor();
			await focused(cards.nth(index));
		}
		assert.deepEqual(
			(await data()).widgets.slice(6, 9).map((item) => item.title),
			['North B', 'North C', 'North A'],
		);
		const divider = moved.getByRole('separator');
		await divider.focus();
		await page.keyboard.press('ArrowRight');
		assert.equal(await divider.getAttribute('aria-valuenow'), '51');
		await focused(divider);
		const preceding = await data();
		await page.evaluate(() => window.deferredAction());
		assert.deepEqual(
			await data(),
			preceding,
			'An old extension command must not act at a reused address',
		);
		await menu(board, 'West B actions', 'Duplicate');
		const after = await data();
		assert.equal(after.widgets.length, widgets.length + 1);
		assert.equal(after.widgets.at(-2).title, 'West B');
		assert.deepEqual(after.widgets.slice(0, 11), preceding.widgets.slice(0, 11));
		assert.deepEqual(after.grid_cells, preceding.grid_cells);
		await control(board, 'Undo').click();
		assert.deepEqual(await data(), preceding);
	},
);

test(
	'A replaced layout dismisses contextual confirmations and invalidates delayed toolbar actions',
	{ skip, timeout: 60000 },
	async (t) => {
		const page = await session(t, { reducedMotion: 'reduce' });
		const board = await draft(page);
		const install = async (title) => {
			await page.evaluate(
				(title) =>
					window.soPanelsBuilderView.setData({
						grids: [{ cells: 1 }],
						grid_cells: [{ grid: 0, weight: 1 }],
						widgets: [
							{
								title,
								text: 'Visit ' + title,
								panels_info: {
									class: 'WP_Widget_Text',
									label: title,
									grid: 0,
									cell: 0,
								},
							},
						],
					}),
				title,
			);
			await control(board, title + ' actions').waitFor();
		};
		await install('North');
		await page.evaluate(() => {
			window.SiteOriginPanelsConfig.contextualActions = {
				builder: { prepare: { title: 'Prepare layout', priority: 1 } },
				widget: { review: { title: 'Review text', priority: 1, confirm: true } },
			};
			window.observed = [];
			window.SiteOriginPanels.events.on('contextual_menu_action', ({ action, builder }) => {
				const value = builder.getData();
				window.observed.push([action, value.widgets[0].title]);
				if (action === 'prepare') window.finishLayout = () => builder.setData(value);
			});
			wp.hooks.addFilter(
				'siteorigin.panels.menuActions',
				'test/later-toolbar',
				(items, { context }) => {
					if (context === 'builder')
						window.runLater = items.find((item) => item.label === 'Prepare layout').run;
					return items;
				},
			);
		});
		const trigger = 'More layout actions';
		await menu(board, trigger, 'Prepare layout');
		await menu(board, 'North actions', 'Review text');
		const confirmation = control(dialog(page), 'Continue');
		await confirmation.waitFor();
		await install('East');
		await confirmation.waitFor({ state: 'hidden' });
		await control(board, 'East actions').click();
		const popup = page.locator('.sop-menu-host [role="menu"]');
		await popup.waitFor();
		await install('West');
		await popup.waitFor({ state: 'hidden' });
		await board.locator('.sop-card-main').click();
		const field = textbox(page, 'Title');
		await field.fill('Current edit');
		await page.evaluate(() => {
			window.runLater();
			window.finishLayout();
		});
		const runs = () => page.evaluate(() => window.observed);
		assert.deepEqual(await runs(), [['prepare', 'North']]);
		assert.equal(await field.inputValue(), 'Current edit');
		await apply(page);
		assert.equal((await layout(page)).widgets[0].title, 'Current edit');
		const label = await board
			.locator('.sop-card .sop-actions-menu button')
			.getAttribute('aria-label');
		await menu(board, label, 'Review text');
		await confirmation.click();
		assert.deepEqual(await runs(), [
			['prepare', 'North'],
			['review', 'Current edit'],
		]);
	},
);
