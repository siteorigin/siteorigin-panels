import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip } from './session.mjs';
import { blockName, control, draft, addText, gutenberg } from './editor-page.mjs';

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
