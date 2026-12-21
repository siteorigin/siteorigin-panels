import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip } from './session.mjs';
import {
	addText,
	apply,
	blockName,
	control,
	dialog,
	draft,
	gutenberg,
	layout,
	menu,
	saveClassic,
	textbox,
} from './editor-page.mjs';

test(
	'Extension mistakes leave the editor mounted, preserve Undo and keep a failed widget save open',
	{ skip, timeout: 90000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await page.evaluate(() => {
			const hooks = wp.hooks;
			window.reports = [];
			hooks.addAction('siteorigin.panels.extensionError', 'test/report', (error, name) => {
				window.reports.push([name, error.message]);
				throw Error('The reporting extension also failed');
			});
			for (const key of ['fieldChanged', 'changed']) {
				hooks.addAction('siteorigin.panels.' + key, 'test/after', () => {
					throw Error('After editing');
				});
			}
			hooks.addFilter('siteorigin.panels.beforeApplyWidget', 'test/save', (proposed) => {
				proposed.instance.title = 'Outside mutation';
				throw Error('Please revise this field');
			});
		});
		await control(board, 'One column').click();
		const first = await layout(page);
		await addText(page, board, 'Clifftop', 'West of the bay');
		const modal = dialog(page);
		await modal.getByText('Please revise this field', { exact: true }).waitFor();
		assert.equal(await textbox(page, 'Title').inputValue(), 'Clifftop');
		assert.deepEqual(await layout(page), first);
		await page.evaluate(() => {
			wp.hooks.removeFilter('siteorigin.panels.beforeApplyWidget', 'test/save');
			wp.hooks.addFilter('siteorigin.panels.beforeApplyWidget', 'test/decline', () => false);
		});
		await apply(page);
		await modal.getByText(/widget could not be saved/).waitFor();
		assert.deepEqual(await layout(page), first);
		await page.evaluate(() => {
			wp.hooks.removeFilter('siteorigin.panels.beforeApplyWidget', 'test/decline');
			wp.hooks.addFilter('siteorigin.panels.beforeApplyWidget', 'test/accept', (value) => {
				window.chosen = value;
				return value;
			});
		});
		await apply(page);
		await board.locator('.sop-card-main').waitFor();
		await page.evaluate(() => {
			window.chosen.instance.title = 'Late answer';
		});
		const second = await layout(page);
		assert.equal(second.widgets[0].title, 'Clifftop');
		await control(board, 'Undo').click();
		assert.deepEqual(await layout(page), first);
		await control(board, 'Redo').click();
		assert.deepEqual(await layout(page), second);
		const reports = await page.evaluate(() => window.reports);
		for (const key of ['changed', 'fieldChanged', 'beforeApplyWidget'])
			assert.ok(
				reports.some(([name]) => name === key),
				key,
			);
		await saveClassic(page);
		await board.locator('.sop-card-main').waitFor();
		assert.equal((await layout(page)).widgets[0].title, 'Clifftop');
	},
);

test(
	'Optional library, style and menu controls fail locally and a failed conversion keeps the original widget',
	{ skip, timeout: 110000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await control(board, 'One column').click();
		await addText(page, board, 'Jetty', 'Ends at the harbor');
		const source = await layout(page);
		const modal = dialog(page);
		const notice = modal.getByText(/An extension could not load/).first();
		await page.evaluate(() => {
			window.reports = [];
			wp.hooks.addAction('siteorigin.panels.extensionError', 'test/report', (_, name) =>
				window.reports.push(name),
			);
			wp.hooks.addFilter('siteorigin.panels.menuActions', 'test/menu', (items) => {
				items[0].label = 'Overwritten';
				throw Error('Menu failed');
			});
			wp.hooks.addFilter('siteorigin.panels.libraryActions', 'test/library', () => {
				throw Error('Library failed');
			});
			wp.hooks.addFilter('siteorigin.panels.styleFields', 'test/styles', (fields) => {
				delete fields.background;
				throw Error('Styles failed');
			});
		});
		await menu(board, 'More layout actions', 'Layouts and import');
		await notice.waitFor();
		assert.ok((await modal.locator('.sop-starter').count()) > 0);
		await control(modal, 'Cancel').click();
		await control(board, 'Edit Row 1').click();
		await control(modal, 'Row styles').click();
		await notice.waitFor();
		await control(modal, 'Cancel').click();
		assert.deepEqual(await layout(page), source);
		await page.evaluate(() => {
			wp.hooks.removeFilter('siteorigin.panels.menuActions', 'test/menu');
			wp.hooks.addFilter('siteorigin.panels.menuActions', 'test/async', (items) => [
				...items,
				{
					label: 'Extension command',
					run: async () => {
						throw Error('Async menu failed');
					},
				},
			]);
			wp.hooks.removeFilter('siteorigin.panels.styleFields', 'test/styles');
			wp.hooks.addFilter('siteorigin.panels.styleFields', 'test/controls', (fields) => ({
				...fields,
				route_probe: { type: 'text', label: 'Route setting' },
			}));
			wp.hooks.addFilter('siteorigin.panels.styleControl', 'test/controls', (node, field) => {
				if (field.name !== 'route_probe') return node;
				function BrokenControl() {
					throw Error('React control failed');
				}
				return wp.element.createElement(BrokenControl);
			});
		});
		await menu(board, 'More layout actions', 'Extension command');
		await control(board, 'Edit Row 1').click();
		await control(modal, 'Row styles').click();
		const search = modal.getByRole('searchbox');
		await search.fill('Route setting');
		await notice.waitFor();
		await search.fill('Background color');
		await textbox(page, 'Background color').fill('#226688');
		await apply(page);
		assert.equal((await layout(page)).grids[0].style.background, '#226688');
		await control(board, 'Undo').click();
		assert.deepEqual(await layout(page), source);
		const reports = await page.evaluate(() => window.reports);
		for (const key of ['libraryActions', 'styleFields', 'styleControl'])
			assert.ok(reports.includes(key), key);
		assert.equal(reports.filter((name) => name === 'menuActions').length, 2);
		await saveClassic(page);
		await gutenberg(page);
		const fallback = await page.evaluate((data) => {
			wp.hooks.addFilter(
				'siteorigin.panels.convertWidget',
				'test/conversion',
				(_result, _name, instance) => {
					instance.title = 'Changed';
					throw Error('Conversion failed');
				},
			);
			const api = window.SiteOriginPanels;
			const group = api.asGroup(api.read(data));
			return group.innerBlocks[0].innerBlocks[0].innerBlocks[0];
		}, source);
		assert.equal(fallback.name, blockName);
		assert.equal(fallback.attributes.panelsData.widgets[0].title, 'Jetty');
	},
);
