import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readFile } from 'node:fs/promises';
import { session, skip, url } from './session.mjs';
import {
	control,
	dialog,
	textbox,
	apply,
	form,
	layout,
	classicEditorReady,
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
} from './editor-page.mjs';

test(
	'Apply and Undo stay inside the active nested builder and widget dialog',
	{ skip, timeout: 65000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		const modal = dialog(page);
		await control(board, 'One column').click();
		await board.locator('.sop-add-widget').click();
		await modal.locator('[data-so-widget="SiteOrigin_Panels_Widgets_Layout"]').click();
		const nested = modal.locator('[data-so-editor="field"]').first();
		await control(nested, 'One column').click();
		const inner = nested.locator('.sop-add-widget');
		await inner.evaluate((field) =>
			field.addEventListener('keydown', (event) => event.preventDefault(), { once: true }),
		);
		await inner.dispatchEvent('keydown', {
			key: 'z',
			ctrlKey: true,
			bubbles: true,
			cancelable: true,
		});
		assert.ok(await inner.isVisible(), 'A handled command does not undo the row');
		await inner.press('ControlOrMeta+z');
		await control(nested, 'One column').press('ControlOrMeta+Shift+z');
		await inner.waitFor();
		// Dispatch without the button's default action. Only the parent
		// handler could mistakenly interpret this as Apply on the outer form.
		await inner.dispatchEvent('keydown', {
			key: 'Enter',
			ctrlKey: true,
			bubbles: true,
			cancelable: true,
		});
		assert.equal(await inner.isVisible(), true);
		assert.equal((await layout(page)).widgets.length, 0);
		await inner.click();
		await modal.locator('[data-so-widget="WP_Widget_Text"]').click();
		const title = textbox(page, 'Title');
		await control(modal, 'Label').click();
		const label = textbox(page, 'Widget label');
		await label.fill('Morning ferry');
		await label.press('Enter');
		assert.ok(await title.evaluate((field) => field.ownerDocument.activeElement === field));
		await title.fill('Tide tables');
		// An extension can use the same key for its local suggestions.
		await title.evaluate((field) =>
			field.addEventListener('keydown', (e) => e.preventDefault(), { once: true }),
		);
		await title.dispatchEvent('keydown', {
			key: 'Enter',
			metaKey: true,
			bubbles: true,
			cancelable: true,
		});
		assert.equal(await title.isVisible(), true);
		await title.press('ControlOrMeta+Enter');
		await nested.getByText('Morning ferry', { exact: true }).waitFor();
		assert.equal((await layout(page)).widgets.length, 0);
		await apply(page);
		assert.equal((await layout(page)).widgets[0].panels_data.widgets[0].title, 'Tide tables');
		// The Live Editor itself is also a portal. Its builder still owns
		// history when no child dialog is in front.
		await control(board, 'Live editor').click();
		const live = modal.locator('.sop-live-editor');
		const addRow = control(live, 'Add row').first();
		await addRow.press('ControlOrMeta+z');
		assert.equal((await layout(page)).widgets.length, 0);
		await addRow.press('ControlOrMeta+Shift+z');
		assert.equal((await layout(page)).widgets.length, 1);
		await addRow.click();
		const rowLabel = textbox(page, 'Row label');
		await rowLabel.press('Enter');
		const next = control(modal, 'No color');
		if (await next.count())
			assert.ok(
				await next.evaluate((button) => button.ownerDocument.activeElement === button),
			);
		else
			assert.ok(
				await rowLabel.evaluate((field) => field.ownerDocument.activeElement !== field),
			);
		await page.keyboard.press('Escape');
		await live.waitFor();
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
		// Emulate the delayed permalink row above a scrolled builder. The
		// document behind the dialog must stay put while its height changes.
		const drift = await page.evaluate(async () => {
			const slug = document.getElementById('edit-slug-box');
			if (!slug) return 0;
			const before = window.scrollY;
			const row = document.createElement('div');
			row.style.height = '43px';
			slug.after(row);
			await new Promise((resolve) =>
				requestAnimationFrame(() => requestAnimationFrame(resolve)),
			);
			const after = window.scrollY;
			row.remove();
			return Math.abs(after - before);
		});
		assert.ok(drift < 1, 'A changing permalink must not move the modal click target');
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
		assert.equal(await page.getByRole('link', { name: 'Review recovery options' }).count(), 0);
		assert.equal(await form(page).inputValue(), raw);
		assert.equal(await form(page).isDisabled(), true);
		assert.equal(await page.locator('#postdivrich').evaluate((el) => el.hidden), false);
		assert.equal(await page.locator('.sop-modal').count(), 0);
		assert.equal(await page.locator('[data-so-post] .sop-toolbar').count(), 0);
		await classicEditorReady(page);
		const [downloaded] = await Promise.all([
			page.waitForEvent('download'),
			control(page, 'Download original data').click(),
		]);
		assert.match(
			downloaded.suggestedFilename(),
			/^siteorigin-original-\d{4}-\d{2}-\d{2}\.json$/,
		);
		assert.equal(await readFile(await downloaded.path(), 'utf8'), raw);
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
		const restricted = Object.fromEntries(
			[
				'addRow',
				'editRow',
				'moveRow',
				'deleteRow',
				'addWidget',
				'editWidget',
				'moveWidget',
				'deleteWidget',
				'prebuilt',
				'history',
				'liveEditor',
			].map((key) => [key, false]),
		);
		// Simulate a third-party widget's public field contract. Its original
		// code is not needed or executed by the test.
		const panes = [original, '', invalid]
			.map(
				(value, i) =>
					'<section class="siteorigin-page-builder-widget" data-type="layout_widget" data-builder-supports="' +
					JSON.stringify(i === 0 ? restricted : []).replaceAll('"', '&quot;') +
					'">' +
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
				const view = window.jQuery(el).data('builder');
				const model = view.model;
				let refreshed = false;
				model.on('refresh_panels_data', () => {
					refreshed = true;
				});
				// A provider may serialize the model while saving an unrelated field.
				// Mutating its copy must not affect the pane or the submitted value.
				const copy = model.getPanelsData();
				copy.widgets.length = 0;
				model.refreshPanelsData();
				return [
					model.loadFailed,
					model.trustedData,
					refreshed,
					view.getData(),
					model.getPanelsData(),
				];
			}),
			[true, true, false, null, invalid],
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
		assert.equal(await roots.first().locator('.sop-card-main').isDisabled(), true);
		assert.equal(await control(roots.first(), 'Add row').count(), 0);
		assert.equal(await control(roots.first(), 'Live editor').count(), 0);
		assert.deepEqual(
			await roots.first().evaluate((el) => {
				const builder = window.jQuery(el).data('builderView');
				builder.displayAddRowDialog();
				builder.displayAddWidgetDialog();
				builder.displayAddPrebuiltDialog();
				builder.displayHistoryDialog();
				builder.displayLiveEditor();
				builder.setData({});
				builder.undo();
				builder.redo();
				return [
					builder.supports('rowAction'),
					builder.supports('widgetAction'),
					builder.getData().widgets[0].title,
				];
			}),
			[false, false, 'Original title'],
		);
		assert.equal(await page.locator('.sop-modal').count(), 1);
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
	'Pane setup skips widget templates, finds a wrapped field and releases only its own controller',
	{ skip, timeout: 45000 },
	async (t) => {
		const page = await session(t);
		await draft(page);
		const before = await form(page).inputValue();
		await page.evaluate(() => {
			const holder = document.createElement('form');
			holder.id = 'test-pane-owner';
			holder.innerHTML = `
				<input type="hidden" class="widget-id" value="walk-__i__">
				<div class="widget-content siteorigin-page-builder-widget">
					<section id="walk-pane">
						<div class="siteorigin-widget-field-repeater-item-html">
							<input type="hidden" class="panels-data" name="template" value="false">
						</div>
						<div><input type="hidden" class="panels-data" name="route" value="false"></div>
					</section>
				</div>`;
			document.body.prepend(holder);
			window.jQuery('#walk-pane').soPanelsSetupBuilderWidget();
		});
		const owner = page.locator('#test-pane-owner');
		const field = owner.locator('[name="route"]');
		assert.equal(await owner.locator('[data-so-root]').count(), 0);
		assert.deepEqual(
			await field.evaluate((input) => {
				const $ = window.jQuery;
				input.form.querySelector('.widget-id').value = 'walk-17';
				$(document).trigger('widget-added', [$(input.form)]);
				const view = $(input).data('builder');
				$(document).trigger('widget-added', [$(input.form)]);
				return [
					!!view && view === $('#walk-pane').data('builderView'),
					view?.model.getPanelsData(),
				];
			}),
			[true, { grids: [], grid_cells: [], widgets: [] }],
		);
		await control(owner, 'One column').click();
		assert.equal(JSON.parse(await field.inputValue()).grids.length, 1);
		await owner.evaluate(() => {
			window
				.jQuery('#walk-pane')
				.soPanelsSetupBuilderWidget(
					{ builderType: 'walk-route', builderSupports: { deleteRow: false } },
					true,
				);
		});
		assert.deepEqual(
			await field.evaluate((input) => {
				const $ = window.jQuery;
				const prior = $(input).data('builder');
				$(document).trigger('widget-updated', [$(input.form)]);
				const same = prior === $(input).data('builder');
				const replacement = input.cloneNode();
				replacement.value = 'false';
				input.replaceWith(replacement);
				$(document).trigger('widget-updated', [$(replacement.form)]);
				const next = $(replacement).data('builder');
				return [
					same,
					!!$(input).data('builder'),
					next !== prior,
					next?.config.builderType,
					next?.supports('deleteRow'),
					next?.model.getPanelsData(),
				];
			}),
			[true, false, true, 'walk-route', false, { grids: [], grid_cells: [], widgets: [] }],
		);
		await control(owner, 'One column').click();
		assert.equal(JSON.parse(await field.inputValue()).grids.length, 1);
		assert.deepEqual(
			await field.evaluate((input) => {
				const $ = window.jQuery;
				const prior = $(input).data('builder');
				input.value = '{"grids":';
				$('#walk-pane').soPanelsSetupBuilderWidget({}, true);
				prior.remove();
				const view = $(input).data('builder');
				return [
					view !== prior,
					view.model.loadFailed,
					view.model.trustedData,
					view.model.getPanelsData(),
				];
			}),
			[true, true, false, null],
		);
		await owner.locator('.so-panels-load-failed-notice').waitFor();
		assert.equal(await field.isDisabled(), true);
		assert.equal(await field.inputValue(), '{"grids":');
		await field.evaluate((input) => {
			input.value = '{}';
			window.jQuery('#walk-pane').soPanelsSetupBuilderWidget({}, true);
		});
		await control(owner, 'One column').waitFor();
		assert.equal(await field.isDisabled(), false);
		assert.equal(await owner.locator('[data-so-root]').count(), 1);
		assert.equal(await owner.locator('[name="template"]').inputValue(), 'false');
		assert.equal(await form(page).inputValue(), before);
		assert.equal(await form(page).isDisabled(), true);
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
			const host = await page.evaluate(() => {
				window.styleOwners = [];
				wp.hooks.addFilter(
					'siteorigin.panels.styleFields',
					'test/nested',
					(fields, context) => ({
						...fields,
						origin: { type: 'text', label: context.builderType },
					}),
				);
				wp.hooks.addFilter(
					'siteorigin.panels.styleControl',
					'test/nested',
					(control, field) =>
						field.name === 'origin'
							? wp.element.createElement(
									'span',
									{ 'data-style-owner': field.context.builderType },
									field.label,
								)
							: control,
				);
				wp.hooks.addAction('siteorigin.panels.setupStyleFields', 'test/nested', (view) =>
					window.styleOwners.push([
						view.builderType,
						view.builder.config.builderType,
						view.widgetClass,
					]),
				);
				return SiteOriginPanelsConfig.builderType;
			});
			const checkOwner = async (builderType, widgetClass) => {
				await control(dialog(page), 'Styles').click();
				const marker = dialog(page).locator('[data-style-owner]');
				assert.equal(await marker.textContent(), builderType);
				assert.equal(await marker.getAttribute('data-style-owner'), builderType);
				assert.deepEqual(await page.evaluate(() => window.styleOwners.at(-1)), [
					builderType,
					builderType,
					widgetClass,
				]);
			};
			await nested.locator('.sop-card-main').first().click();
			await checkOwner(enabled ? 'layout_slider_builder' : 'layout_widget', 'WP_Widget_Text');
			await control(dialog(page), 'Cancel').click();
			await checkOwner(host, type);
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
	'Gutenberg protects damaged widget records and keeps escaped classes editable',
	{ skip, timeout: 60000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		const canvas = (await page.locator('iframe[name="editor-canvas"]').count())
			? page.frameLocator('iframe[name="editor-canvas"]')
			: page;
		const info = { class: 'WP_Widget_Text', grid: 0, cell: 0 };
		const data = (widget) => ({
			grids: [{ cells: 1 }],
			grid_cells: [{ grid: 0, weight: 1 }],
			widgets: [
				{ text: 'Preserve the first record', panels_info: info },
				{ text: 'Tide times', ...widget },
			],
		});
		const damaged = [
			data({ panels_info: { ...info, class: 'Class with spaces' } }),
			data({ panels_info: 'partial', info }),
		];

		const notices = canvas.locator('[data-so-layout-owner] .so-panels-load-failed-notice');

		for (const [i, source] of damaged.entries()) {
			await insert(page, { panelsData: source });
			await notices.nth(i).waitFor();
			assert.equal(
				await notices.nth(i).getByRole('link', { name: 'Review recovery options' }).count(),
				0,
			);
			const [file] = await Promise.all([
				page.waitForEvent('download'),
				control(notices.nth(i), 'Download original data').click(),
			]);
			assert.deepEqual(JSON.parse(await readFile(await file.path(), 'utf8')), source);
			assert.deepEqual((await getBlocks(page))[i].attributes.panelsData, source);
		}
		assert.equal(await board.count(), 0);
		const escaped = '&#92;WP_Widget_Text';
		await page.evaluate(() => wp.data.dispatch('core/block-editor').resetBlocks([]));
		await insert(page, { panelsData: data({ panels_info: { ...info, class: escaped } }) });
		await board.waitFor();
		if (await board.locator('.sop-preview-edit').count())
			await board.locator('.sop-preview-edit').click();
		await board.locator('.sop-card-main').nth(1).click();
		await textbox(page, 'Text').fill('Tide times updated');
		await apply(page);
		assert.equal(
			(await getBlocks(page))[0].attributes.panelsData.widgets[1].panels_info.class,
			escaped,
		);
		const saved = await saveBlock(page);
		await gutenberg(page, saved);
		const [block] = await getBlocks(page);
		const [first, second] = block.attributes.panelsData.widgets;
		assert.equal(first.text, 'Preserve the first record');
		assert.equal(second.text, 'Tide times updated');
		// WordPress stores the resolved class when the instance changes.
		assert.equal(second.panels_info.class, 'WP_Widget_Text');
	},
);

for (const mode of ['Classic', 'Gutenberg']) {
	test(
		mode + ' offers the current post’s recovery tools alongside the original download',
		{ skip, timeout: 75000 },
		async (t) => {
			const page = await session(t);
			const source = {
				grids: [{ cells: 1 }],
				grid_cells: [{ grid: 0, index: 0, weight: 1 }],
				widgets: [
					{
						title: 'Island guide',
						text: 'Recover a misplaced note',
						panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0, id: 0 },
					},
				],
			};
			const missing = structuredClone(source);
			missing.widgets[0].panels_info.grid = 7;
			let id;
			let notice;
			if (mode === 'Classic') {
				const board = await draft(page);
				await page.evaluate((value) => window.soPanelsBuilderView.setData(value), source);
				await board.locator('.sop-card-main').waitFor();
				id = await saveClassic(page);
				await board.locator('.sop-card-main').waitFor();
				await page.evaluate((value) => {
					const host = document.querySelector('[data-so-post]');
					window.SiteOriginPanels.get(host).remove();
					host.querySelector('textarea').value = JSON.stringify(value);
					window.SiteOriginPanels.mount(host);
				}, missing);
				notice = page.locator('[data-so-post] .so-panels-load-failed-notice');
				await notice.waitFor();
				assert.equal(await form(page).isDisabled(), true);
				assert.deepEqual(await layout(page), missing);
			} else {
				const board = await gutenberg(page);
				await insert(page, { panelsData: source });
				await board.waitFor();
				id = await saveBlock(page);
				const existing = await gutenberg(page, id);
				await existing.waitFor();

				const canvas = (await page.locator('iframe[name="editor-canvas"]').count())
					? page.frameLocator('iframe[name="editor-canvas"]')
					: page;
				await page.evaluate((value) => {
					const block = wp.data.select('core/block-editor').getBlocks()[0];
					wp.data
						.dispatch('core/block-editor')
						.updateBlockAttributes(block.clientId, { panelsData: value });
				}, missing);
				notice = canvas.locator('[data-so-layout-owner] .so-panels-load-failed-notice');
				await notice.waitFor();
				assert.deepEqual((await getBlocks(page))[0].attributes.panelsData, missing);
			}
			const review = notice.getByRole('link', { name: 'Review recovery options' });
			const address = new URL(await review.getAttribute('href'));
			assert.equal(address.origin, new URL(page.url()).origin);
			assert.ok(address.pathname.endsWith('/wp-admin/tools.php'));
			assert.equal(address.searchParams.get('post'), String(id));
			assert.equal(
				address.href,
				await page.evaluate(() => window.SiteOriginPanelsConfig.toolsUrl),
			);
			assert.equal(await review.getAttribute('target'), '_blank');
			assert.equal(await control(notice, 'Download original data').isEnabled(), true);
			const saved = await post(page, id);
			assert.equal(saved.status, 'draft');
			assert.match(saved.content.raw, /Recover a misplaced note/);
		},
	);
}
