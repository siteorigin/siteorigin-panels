import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip, url } from './session.mjs';
import { keepControl } from './editor-ime.mjs';
import './editor-preview-position.mjs';
import './editor-live-nested.mjs';
import {
	blockName,
	control,
	dialog,
	focused,
	textbox,
	apply,
	layout,
	draft,
	addText,
	menu,
	gutenberg,
	insert,
} from './editor-page.mjs';

const previewRequest = /siteorigin-panels(?:%2f|\/)v3(?:%2f|\/)preview\b/i;

async function previewCommands(target, frame) {
	await keepControl(
		target,
		[
			{ key: 'Enter', keyCode: 229 },
			{ key: 'Enter', ctrlKey: true, altKey: true },
			{ key: 'Enter', shiftKey: true },
			{ key: 'Enter', repeat: true },
			{ key: ' ', altKey: true },
			{ key: ' ', handled: true },
			{ key: 'Escape', metaKey: true },
			{ key: 'Escape', repeat: true },
			{ key: 'Escape', isComposing: true },
			{ key: 'Escape', handled: true },
		],
		frame,
	);
	await focused(target);
}

// Send a delayed event directly to the previous document. It must not
// replace the open form or dismiss the workspace underneath the form.
async function pendingKeys(frame) {
	await frame.evaluate(async (element) => {
		const target = element.contentDocument.querySelector('[data-so-edit="0"]');
		for (const key of ['Enter', 'Escape']) {
			target.dispatchEvent(
				new element.contentWindow.KeyboardEvent('keydown', {
					key,
					bubbles: true,
					cancelable: true,
				}),
			);
			await new Promise((done) => requestAnimationFrame(done));
		}
	});
}

test(
	'Gutenberg keeps a widget draft isolated from the inline preview and returns to Edit layout',
	{ skip, timeout: 65000 },
	async (t) => {
		const page = await session(t, { reducedMotion: 'reduce' });
		const board = await gutenberg(page);
		await page.evaluate(() => {
			window.SiteOriginPanelsConfig.settings['layout-block-default-mode'] = 'preview';
		});
		await insert(page, {
			panelsData: {
				grids: [{ cells: 1 }],
				grid_cells: [{ grid: 0, weight: 1 }],
				widgets: ['Lighthouse', 'Pier'].map((title) => ({
					title,
					text: 'At high tide.',
					panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0 },
				})),
			},
		});
		const target = board.frameLocator('iframe.sop-frame').locator('[data-so-edit="1"]');
		const frame = board.locator('iframe.sop-frame');
		const edit = board.locator('.sop-preview-edit');
		await previewCommands(target, frame);
		await target.press('Enter');
		const title = textbox(page, 'Title');
		assert.equal(await title.inputValue(), 'Pier');
		await title.fill('Market pier');
		await pendingKeys(frame);
		await focused(title);
		assert.equal(await title.inputValue(), 'Market pier');
		await title.press('Control+Enter');
		await target.getByText('Market pier', { exact: true }).waitFor();
		await focused(edit);
		await page.keyboard.press('Enter');
		await focused(control(board, 'Add widget').first());
		const cards = board.locator('.sop-card-main');
		assert.match(await cards.nth(0).innerText(), /Lighthouse/);
		assert.match(await cards.nth(1).innerText(), /Market pier/);
		await control(
			page.locator('.block-editor-block-toolbar:visible').first(),
			'Preview layout',
		).press('Enter');
		await target.getByText('Market pier', { exact: true }).waitFor();
		await focused(
			control(page.locator('.block-editor-block-toolbar:visible').first(), 'Edit layout'),
		);
	},
);

test(
	'Undo cancels all sibling previews after the block editor update and Redo loads them again',
	{ skip, timeout: 60000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		await page.evaluate((name) => {
			const { createBlock } = wp.blocks;
			const children = ['South', 'West', 'East'].map((title) =>
				createBlock(name, {
					panelsData: {
						grids: [{ cells: 1 }],
						grid_cells: [{ grid: 0, weight: 1 }],
						widgets: [
							{
								title,
								text: 'Map',
								panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0 },
							},
						],
					},
				}),
			);
			const api = wp.apiFetch;
			const pending = (window.siblingPreviews = {
				signals: [],
				undoing: false,
				interrupted: [],
				release: () => (wp.apiFetch = api),
			});
			wp.apiFetch = Object.assign((options) => {
				if (!options.path?.endsWith('/preview')) return api(options);
				const { signal } = options;
				pending.signals.push(signal);
				return new Promise((resolve, reject) => {
					signal.addEventListener('abort', () => {
						if (pending.undoing) pending.interrupted.push('abort');
						reject(new DOMException('Closed', 'AbortError'));
					});
				});
			}, api);
			wp.data
				.dispatch('core/block-editor')
				.insertBlocks(createBlock('core/group', {}, children));
		}, blockName);
		await page.waitForFunction(
			() => window.siblingPreviews.signals.filter((signal) => !signal.aborted).length === 3,
		);
		await page.evaluate(() => {
			const pending = window.siblingPreviews;
			pending.release();
			pending.undoing = true;
			wp.data.dispatch('core/editor').undo();
			pending.undoing = false;
		});
		await board.waitFor({ state: 'hidden' });
		await page.waitForFunction(() =>
			window.siblingPreviews.signals.every((signal) => signal.aborted),
		);
		assert.deepEqual(await page.evaluate(() => window.siblingPreviews.interrupted), []);
		await page.evaluate(() => wp.data.dispatch('core/editor').redo());
		await board.frameLocator('.sop-frame').getByText('South', { exact: true }).waitFor();
	},
);

test(
	'Sibling Gutenberg previews resize independently when late content changes during a reflow',
	{ skip, timeout: 60000 },
	async (t) => {
		const page = await session(t);
		await gutenberg(page);
		const source = await page.evaluate((name) => {
			window.SiteOriginPanelsConfig.settings['layout-block-default-mode'] = 'preview';
			const create = wp.blocks.createBlock;
			const items = ['North', 'East', 'South'].map((title) =>
				create(name, {
					panelsData: {
						grids: [{ cells: 1 }],
						grid_cells: [{ grid: 0, weight: 1 }],
						widgets: [
							{
								title,
								text: 'Trail',
								panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0 },
							},
						],
					},
				}),
			);
			wp.data.dispatch('core/block-editor').insertBlocks(create('core/group', {}, items));
			return wp.data.select('core/block-editor').getBlocks();
		}, blockName);
		await page.waitForFunction(() => {
			const canvas =
				document.querySelector('iframe[name="editor-canvas"]')?.contentDocument || document;
			const frames = [...canvas.querySelectorAll('iframe.sop-frame')];
			return (
				frames.length === 3 &&
				frames.every((el) =>
					el.contentDocument?.querySelector('main[data-so-preview] .so-panel'),
				)
			);
		});
		const sizes = await page.evaluate(async () => {
			const canvas =
				document.querySelector('iframe[name="editor-canvas"]')?.contentDocument || document;
			const frames = [...canvas.querySelectorAll('iframe.sop-frame')];
			const values = [];
			for (const heights of [
				[290, 220, 340],
				[170, 300, 240],
				[370, 190, 275],
			]) {
				frames.forEach((frame, i) => {
					// Late image dimensions and responsive sidebars can change
					// the preview and its container in the same animation frame.
					const root = frame.contentDocument.querySelector('main[data-so-preview]');
					root.style.boxSizing = 'border-box';
					root.style.minHeight = heights[i] + 'px';
					frame.closest('.sop-builder').style.width = heights[i] + 120 + 'px';
				});
				const read = () => frames.map((frame) => frame.parentElement.clientHeight);
				for (let i = 0; i < 90; i++) {
					await new Promise((resolve) => requestAnimationFrame(resolve));
					if (read().every((height, j) => height === heights[j] + 4)) break;
				}
				values.push(read());
			}
			return values;
		});
		assert.deepEqual(sizes, [
			[294, 224, 344],
			[174, 304, 244],
			[374, 194, 279],
		]);
		assert.deepEqual(
			await page.evaluate(() => wp.data.select('core/block-editor').getBlocks()),
			source,
		);
	},
);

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
	'Live Editor keeps Desktop outside wide tablet breakpoints on a narrow display',
	{ skip, timeout: 50000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await control(board, 'One column').click();
		await addText(page, board, 'Bay', 'The upper path.');
		// Scope the unusually wide breakpoints to this editor tab.
		await page.evaluate(() => {
			Object.assign(window.SiteOriginPanelsConfig.settings, {
				'mobile-width': 4500,
				'tablet-width': 5120,
				'tablet-layout': true,
			});
		});
		await control(board, 'Live editor').click();
		await page.setViewportSize({ width: 390, height: 844 });
		const live = dialog(page);
		async function measure(width) {
			const result = await page.waitForFunction((width) => {
				const frame = document.querySelector('.sop-viewport--fit iframe.sop-frame');
				const view = frame?.contentWindow;
				if (view?.innerWidth !== width || frame.getAttribute('aria-busy') !== 'false')
					return;
				const bounds = frame.getBoundingClientRect();
				const fitted = Math.min(width, frame.parentElement.clientWidth);
				if (Math.abs(bounds.width - fitted) > 1 || bounds.height < 30) return;
				return {
					mobile: view.matchMedia('(max-width: 4500px)').matches,
					tablet: view.matchMedia('(min-width: 4501px) and (max-width: 5120px)').matches,
					area: view.innerWidth * view.innerHeight,
				};
			}, width);
			const { mobile, tablet, area } = await result.jsonValue();
			assert.ok(area <= 4096 * 4096);
			return { mobile, tablet };
		}
		assert.deepEqual(await measure(5121), { mobile: false, tablet: false });
		await control(live, 'Tablet').click();
		assert.deepEqual(await measure(4501), { mobile: false, tablet: true });
		await control(live, 'Mobile').click();
		assert.deepEqual(await measure(390), { mobile: true, tablet: false });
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
		const theme = url('wp-content/pb-preview-theme.css');
		await page.route(theme, (route) =>
			route.fulfill({ contentType: 'text/css', body: 'img{max-width:170px;height:37px}' }),
		);
		await page.evaluate((theme) => {
			document.documentElement.dir = 'rtl';
			document.body.classList.add('rtl');
			window.SiteOriginPanelsConfig.previewStyles.push(theme);
		}, theme);
		let embeds = 0;
		await page.route(url('wp-content/pb-embed-demo/'), async (route) => {
			embeds++;
			await route.abort();
		});
		await page.route(previewRequest, async (route) => {
			const response = await route.fetch();
			const data = await response.json();
			// The page has a right-to-left locale independent of the admin.
			data.previewDir = 'rtl';
			data.previewLang = 'ar';
			data.html = '<img alt="" data-theme-size width="94" height="76">' + data.html;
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
		const sizing = await frame.locator('[data-theme-size]').evaluate((image) => {
			const style = getComputedStyle(image);
			return [style.maxWidth, style.height];
		});
		assert.deepEqual(sizing, ['170px', '37px']);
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

test(
	'The inline Gutenberg preview follows the canvas viewport while retaining the block content width',
	{ skip, timeout: 70000 },
	async (t) => {
		const page = await session(t, { viewport: { width: 1440, height: 990 } });
		const board = await gutenberg(page);
		const theme = await page.evaluate(() => {
			const config = window.SiteOriginPanelsConfig;
			config.settings['layout-block-default-mode'] = 'preview';
			// A global stylesheet may contain text resembling end tags. It
			// belongs in a managed style node, never in the HTML source.
			config.previewThemeCss =
				(config.previewThemeCss || '') +
				'/* </style><div data-so-leak></div> */\n:root{--so-test-theme:905}';
			return config.previewThemeCss;
		});
		const panelsData = {
			grids: [{ cells: 2, style: { gutter: '24px' } }],
			grid_cells: [
				{ grid: 0, weight: 0.5 },
				{ grid: 0, weight: 0.5 },
			],
			widgets: ['Harbour', 'Lagoon'].map((title, cell) => ({
				title,
				text: '<p>Along the shoreline.</p>',
				panels_info: { class: 'WP_Widget_Text', grid: 0, cell, id: cell },
			})),
		};
		await insert(page, { panelsData });
		await board.evaluate((node) => {
			node.style.width = 'min(548px, 100%)';
		});
		const preview = board.frameLocator('iframe.sop-frame');
		await preview.locator('[data-so-edit="1"]').waitFor();
		assert.equal(await preview.locator('style[data-so-theme]').textContent(), theme);
		assert.equal(await preview.locator('[data-so-leak]').count(), 0);
		assert.equal(
			await preview
				.locator('html')
				.evaluate((el) => getComputedStyle(el).getPropertyValue('--so-test-theme').trim()),
			'905',
		);
		async function measure(mobile) {
			// The Gutenberg sidebar animates the canvas width on resize.
			// Sample one settled frame, including its geometry, atomically.
			const snapshot = await page.waitForFunction((mobile) => {
				const owner =
					document.querySelector('iframe[name="editor-canvas"]')?.contentDocument ||
					document;
				const el = owner.querySelector('iframe.sop-frame');
				const doc = el?.contentDocument;
				if (!doc || owner.defaultView.innerWidth !== el.contentWindow.innerWidth) return;
				if (mobile !== owner.defaultView.innerWidth <= 780) return;
				const main = doc.querySelector('main[data-so-preview]');
				if (doc.querySelectorAll('.panel-grid-cell').length !== 2) return;
				const [first, second] = [...doc.querySelectorAll('.panel-grid-cell')].map((e) =>
					e.getBoundingClientRect(),
				);
				const clip = el.parentElement.getBoundingClientRect();
				if (Math.abs(main.clientWidth - clip.width) >= 1) return;
				const origin = el.getBoundingClientRect().left + main.getBoundingClientRect().left;
				return {
					host: el.ownerDocument.defaultView.innerWidth,
					viewport: el.contentWindow.innerWidth,
					content: main.clientWidth,
					clip: clip.width,
					offset: origin - clip.left,
					gutter: Math.abs(second.left - first.left) - first.width,
					row: first.top === second.top,
					column: first.width,
				};
			}, mobile);
			const bounds = await snapshot.jsonValue();
			await snapshot.dispose();
			assert.equal(bounds.viewport, bounds.host);
			assert.ok(bounds.clip > 250 && bounds.clip <= 548);
			assert.ok(Math.abs(bounds.content - bounds.clip) < 1);
			assert.ok(Math.abs(bounds.offset) < 1);
			assert.equal(bounds.row, !mobile);
			if (mobile) assert.ok(Math.abs(bounds.column - bounds.content) < 1);
			else {
				assert.ok(Math.abs(bounds.gutter - 24) < 1);
				assert.ok(Math.abs(bounds.column * 2 + 24 - bounds.content) < 1);
			}
		}
		await measure(false);
		await page.setViewportSize({ width: 570, height: 850 });
		await measure(true);
		await page.setViewportSize({ width: 1440, height: 990 });
		await measure(false);
		await preview.locator('[data-so-edit="1"]').click();
		assert.equal(await textbox(page, 'Title').inputValue(), 'Lagoon');
		await textbox(page, 'Title').fill('After the tide');
		await apply(page);
		await page.keyboard.press(process.platform === 'darwin' ? 'Meta+s' : 'Control+s');
		await page.waitForFunction(() => {
			const editor = wp.data.select('core/editor');
			return (
				!editor.isSavingPost() &&
				editor.getCurrentPost()?.content?.includes('After the tide')
			);
		});
		assert.equal(
			await page.evaluate(() => wp.data.select('core/editor').getCurrentPost().status),
			'draft',
		);
	},
);

test(
	'Viewport-height widgets follow the canvas without growing their own Gutenberg preview',
	{ skip, timeout: 65000 },
	async (t) => {
		const page = await session(t, { viewport: { width: 1440, height: 990 } });
		const board = await gutenberg(page);
		await page.evaluate(() => {
			window.SiteOriginPanelsConfig.settings['layout-block-default-mode'] = 'preview';
		});
		const content = (height) =>
			'<div style="height:' +
			height +
			'" id="viewpoint">Viewpoint</div><p>After ' +
			height +
			'</p>';
		await insert(page, {
			panelsData: {
				grids: [{ cells: 1 }],
				grid_cells: [{ grid: 0, weight: 1 }],
				widgets: [
					{
						content: content('100vh'),
						panels_info: { class: 'WP_Widget_Custom_HTML', grid: 0, cell: 0, id: 0 },
					},
				],
			},
		});
		const el = board.locator('iframe.sop-frame');
		const preview = board.frameLocator('iframe.sop-frame');
		async function measure(height) {
			await preview.getByText('After ' + height, { exact: true }).waitFor();
			const result = await el.evaluate(async (el) => {
				const doc = el.contentDocument;
				const main = doc.querySelector('main[data-so-preview]');
				const heights = [];
				for (let i = 0; i < 14; i++) {
					await new Promise((resolve) => requestAnimationFrame(resolve));
					heights.push(el.contentWindow.innerHeight);
				}
				return {
					owner: el.ownerDocument.defaultView.innerHeight,
					heights: heights.slice(-6),
					body: doc.querySelector('#viewpoint').getBoundingClientRect().height,
					visible: el.parentElement.clientHeight,
					natural: main.getBoundingClientRect().height,
				};
			});
			assert.equal(new Set(result.heights).size, 1, 'Fitting the preview must settle');
			const fixed = height.endsWith('px');
			const desired = fixed
				? parseInt(height, 10)
				: (parseInt(height, 10) * result.owner) / 100;
			assert.ok(Math.abs(result.body - desired) < 1);
			if (fixed) {
				assert.ok(result.visible >= desired);
				assert.equal(result.heights[0], result.visible);
			} else assert.equal(result.heights[0], result.owner);
			assert.equal(
				result.visible,
				Math.min(result.heights[0], Math.ceil(result.natural) + 4),
			);
		}
		async function edit(before, after) {
			// This paragraph follows the full-height panel and may require
			// scrolling inside the preview. It must remain a usable edit target.
			await preview.getByText('After ' + before, { exact: true }).click();
			await textbox(page, 'Content').fill(content(after));
			await apply(page);
		}
		await measure('100vh');
		await page.setViewportSize({ width: 1440, height: 740 });
		await measure('100vh');
		await edit('100vh', '50vh');
		await measure('50vh');
		await edit('50vh', '1820px');
		await measure('1820px');
	},
);

for (const mode of ['Classic', 'Gutenberg']) {
	test(
		mode +
			' returns keyboard focus to the edited widget after Live Editor refreshes the preview',
		{ skip, timeout: 65000 },
		async (t) => {
			const page = await session(t, {
				viewport: { width: 1370, height: 874 },
				reducedMotion: 'reduce',
			});
			const board = mode === 'Classic' ? await draft(page) : await gutenberg(page);
			if (mode === 'Gutenberg') await insert(page);
			await control(board, 'Two columns').click();
			await addText(page, board, 'Hill', 'At dawn.', 0);
			await addText(page, board, 'Bay', 'At sunset.', 1);
			await control(board, 'Live editor').press('Enter');
			const host = page.locator('.sop-modal--fullscreen');
			const frame = host.frameLocator('iframe.sop-frame');
			const target = frame.locator('[data-so-edit="1"]');
			const focus = (index = '1') =>
				page.waitForFunction(
					(index) => {
						const element = document.querySelector(
							'.sop-modal--fullscreen iframe.sop-frame',
						);
						return (
							element?.getAttribute('aria-busy') === 'false' &&
							document.activeElement === element &&
							element.contentDocument.activeElement?.getAttribute('data-so-edit') ===
								index
						);
					},
					index,
					{ timeout: 6500 },
				);

			await previewCommands(target, host.locator('iframe.sop-frame'));
			await target.press('Enter');
			assert.equal(await textbox(page, 'Title').inputValue(), 'Bay');
			await page.keyboard.press('Escape');
			await textbox(page, 'Title').waitFor({ state: 'hidden' });
			await focus();

			// Reuse an existing document, then force a new sandbox and confirm
			// that the next key is delivered to the same widget in either case.
			for (const [title, reuse] of [
				['Sheltered bay', true],
				['Upper bay', false],
			]) {
				const current = host.locator('iframe.sop-frame');
				await current.evaluate((iframe, reuse) => {
					window.previousLiveDocument = iframe.contentDocument;
					window.panelsOptions.live_editor_swap_widgets = reuse ? ['WP_Widget_Text'] : [];
				}, reuse);
				await page.keyboard.press('Space');
				await textbox(page, 'Title').fill(title);
				await pendingKeys(current);
				assert.equal(await host.count(), 1);
				assert.equal(await textbox(page, 'Title').inputValue(), title);
				await focused(textbox(page, 'Title'));
				await page.keyboard.press('Control+Enter');
				await target.getByText(title, { exact: true }).waitFor();
				await focus();
				assert.equal(
					await current.evaluate(
						(el) => el.contentDocument === window.previousLiveDocument,
					),
					reuse,
				);
			}

			// Keep a newer selection, both inside the frame and in the
			// adjacent toolbar, even while a response is pending.
			async function delayed(title, next) {
				await target.press('Enter');
				await textbox(page, 'Title').fill(title);
				let release;
				const wait = new Promise((resolve) => (release = resolve));
				await page.route(
					previewRequest,
					async (route) => {
						await wait;
						await route.continue();
					},
					{ times: 1 },
				);
				try {
					await Promise.all([
						page.waitForRequest(previewRequest),
						page.keyboard.press('Control+Enter'),
					]);
					await next.focus();
				} finally {
					release();
				}
				await target.getByText(title, { exact: true }).waitFor();
			}
			await delayed('Inner bay', frame.locator('[data-so-edit="0"]'));
			await focus('0');
			const next = control(host, 'Undo');
			await delayed('Lower bay', next);
			await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(resolve)));
			assert.ok(await next.evaluate((button) => button === document.activeElement));
			await page.keyboard.press('Escape');
			await board.waitFor();
		},
	);
}
