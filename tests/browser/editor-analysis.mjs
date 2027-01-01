import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip } from './session.mjs';
import { blockName, control, draft, addText, gutenberg } from './editor-page.mjs';

test(
	'Reading old and current Layout previews for SEO preserves image metadata without fetching images',
	{ skip, timeout: 45000 },
	async (t) => {
		const page = await session(t);
		await gutenberg(page);
		const requests = [];
		await page.route('**/*so-analysis-photo*', (route) => {
			requests.push(route.request().url());
			return route.fulfill({ status: 204 });
		});
		const projections = await page.evaluate((name) => {
			const html =
				'<div class="panel-layout"><section><a href="/trail/">View the path</a>' +
				'<img src="/so-analysis-photo.png" alt="Path to the cove"></section></div>';
			const preview = JSON.stringify(html).replaceAll('/', '\\/');
			return [html, preview].map((contentPreview) => {
				const header = JSON.stringify({ contentPreview });
				return window.SiteOriginPanels.analysis('<!-- wp:' + name + ' ' + header + ' /-->');
			});
		}, blockName);
		// Let the browser dispatch any requests caused by moving the image
		// through the main document while unwrapping the two containers.
		await page.evaluate(
			() =>
				new Promise((resolve) =>
					requestAnimationFrame(() => requestAnimationFrame(() => resolve())),
				),
		);
		assert.deepEqual(requests, []);
		for (const html of projections) {
			assert.match(html, /<a href="\/trail\/">View the path<\/a>/);
			assert.match(html, /<img src="\/so-analysis-photo\.png" alt="Path to the cove">/);
			assert.doesNotMatch(html, /panel-layout|section|\\/);
		}
		assert.equal(projections[0], projections[1]);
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
	'Gutenberg keeps audience rules on dynamic layouts and excludes hidden blocks from SEO requests',
	{ skip, timeout: 90000 },
	async (t) => {
		const page = await session(t);
		await page.route(
			'https://cdn.jsdelivr.net/npm/@emoji-mart/data@latest/sets/15/native.json',
			(route) =>
				route.fulfill({
					json: { categories: [], emojis: {}, aliases: {}, sheet: { cols: 0, rows: 0 } },
				}),
		);
		const board = await gutenberg(page);
		const batches = [];
		page.on('request', (request) => {
			if (
				/siteorigin-panels(?:%2f|\/)v3(?:%2f|\/)analysis\b/i.test(request.url()) &&
				request.method() === 'POST'
			)
				batches.push(request.postDataJSON().layouts.map((item) => item.widgets[0].text));
		});
		const direct = 'Members-only news';
		const child = 'Members-only notices';
		const ordinary = 'Unrestricted stories';
		const records = await page.evaluate(
			({ name, direct, child, ordinary }) => {
				const { createBlock: c, getBlockType } = wp.blocks;
				const conditional = { disable_logged_out: true };
				const active = Object.values(window.SiteOriginPanelsConfig.seo || {}).some(Boolean);
				function data(text) {
					return {
						grids: [{ cells: 1 }],
						grid_cells: [{ grid: 0, weight: 1 }],
						widgets: [
							{ text, panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0 } },
						],
					};
				}
				const item = (text, settings) =>
					c(name, {
						panelsData: data(text),
						siteoriginPremium: settings,
						soFallback: active ? undefined : '<p>' + text + '</p>',
					});
				const first = item(direct, conditional);
				const second = item(child);
				const hasGroup = !!getBlockType('core/group')?.attributes?.siteoriginPremium;
				const parent = hasGroup
					? c('core/group', { siteoriginPremium: conditional }, [second])
					: item(child, conditional);
				const third = item(ordinary, { animation_type: 'pulse', disable_mobile: true });
				const api = window.SiteOriginPanels;
				const transform = getBlockType(name).transforms.to.find((t) =>
					t.blocks.includes('core/group'),
				);
				function check(panelsData, siteoriginPremium) {
					const attrs = { panelsData, siteoriginPremium };
					const created = api.asGroup(api.read(panelsData), attrs);
					return [transform.isMatch(attrs), created.name];
				}
				const row = data('Row');
				row.grids[0].style = conditional;
				const column = data('Column');
				column.grid_cells[0].style = {
					toggle_scheduling: { toggle_date_from: '2027-01-02' },
				};
				const widget = data('Event');
				widget.widgets[0].panels_info.style = { toggle_user_role: { roles: ['editor'] } };
				const pane = data('Nested');
				pane.widgets[0].panels_data = JSON.stringify(widget);
				const wrapped = data('');
				wrapped.widgets[0] = {
					content:
						'<!-- wp:paragraph {"metadata":{"blockVisibility":false}} --><p>Hidden</p><!-- /wp:paragraph -->',
					panels_info: { class: 'WP_Widget_Block', grid: 0, cell: 0 },
				};
				const checks = [
					check(data('Text'), conditional),
					check(row),
					check(column),
					check(widget),
					check(pane),
					check(wrapped),
					check(data('[toggle_visibility]Members[/toggle_visibility]')),
				];
				const ordinaryResult = check(data('Plain'), third.attributes.siteoriginPremium);
				wp.data.dispatch('core/block-editor').resetBlocks([first, parent, third]);
				// Core can still offer its generic Wrap in Group action. It
				// must leave each restricted child as a dynamic Layout block.
				const childType = (block) => {
					const group = wp.blocks.switchToBlockType([block], 'core/group')?.[0];
					return group?.innerBlocks[0]?.name ?? block.name;
				};
				return {
					checks,
					ordinaryResult,
					converted: [
						childType(first),
						childType(hasGroup ? second : parent),
						childType(third),
					],
					first: first.clientId,
					parent: parent.clientId,
					active,
				};
			},
			{ name: blockName, direct, child, ordinary },
		);
		assert.deepEqual(records.checks, Array(7).fill([false, blockName]));
		assert.deepEqual(records.ordinaryResult, [true, 'core/group']);
		assert.deepEqual(records.converted, [blockName, blockName, 'core/columns']);
		const projected = () =>
			page.evaluate(() =>
				SiteOriginPanels.analysis(wp.data.select('core/editor').getEditedPostContent()),
			);
		const checkText = async (expected, forbidden) => {
			await page.waitForFunction(
				({ expected, forbidden }) => {
					const html = SiteOriginPanels.analysis(
						wp.data.select('core/editor').getEditedPostContent(),
					);
					// Serialized content is available before React has mounted
					// the three views and published their independent previews.
					const views = window.soPanelsBuilderView?.map?.((view) => view.layoutPreview);
					if (views?.length !== 3) return false;
					const combined = views.join('');
					return (
						expected.every((text) => html.includes(text) && combined.includes(text)) &&
						forbidden.every((text) => !html.includes(text) && !combined.includes(text))
					);
				},
				{ expected, forbidden },
			);
			assert.doesNotMatch(await projected(), /panelsData|siteorigin-panels\/layout-block/);
			const views = await page.evaluate(() =>
				window.soPanelsBuilderView?.map?.((view) => view.layoutPreview),
			);
			assert.equal(views.length, 3);
			for (const text of forbidden) assert.ok(!views.join('').includes(text));
		};
		await checkText([ordinary], [direct, child]);
		if (records.active) assert.deepEqual(batches.flat(), [ordinary]);
		const live = page.locator('.sop-live-editor');
		async function editFirst() {
			await page.evaluate(
				(id) => wp.data.dispatch('core/block-editor').selectBlock(id),
				records.first,
			);
			await board
				.locator('xpath=ancestor::*[@data-so-layout-owner="' + records.first + '"]')
				.waitFor();
			if (await board.locator('.sop-preview-edit').count())
				await board.locator('.sop-preview-edit').click();
		}
		async function canConvert(expected, open = false, panel = board) {
			if (panel === board) await editFirst();
			await control(panel, 'More layout actions').click();
			await page.locator('.sop-menu-host [role=menu]').waitFor();
			const convert = page.getByRole('menuitem', {
				name: 'Convert to WordPress blocks',
				exact: true,
			});
			assert.equal(await convert.count(), Number(expected));
			if (open) await convert.click();
			else await page.keyboard.press('Escape');
		}
		await canConvert(false);
		async function hide(ids, hidden) {
			await page.evaluate(
				({ ids, hidden }) => {
					const editor = wp.data.dispatch('core/block-editor');
					for (const id of ids)
						editor.updateBlockAttributes(id, {
							siteoriginPremium: hidden ? { disable_logged_in: true } : {},
						});
				},
				{ ids, hidden },
			);
		}
		await hide([records.first, records.parent], false);
		await checkText([ordinary, direct, child], []);
		await canConvert(true);
		await hide([records.first, records.parent], true);
		await checkText([ordinary], [direct, child]);
		await canConvert(false);
		if (records.active) assert.deepEqual(batches.flat(), [ordinary, direct, child]);

		// Keep the exact same Layout instances, fallback markup and cached
		// SEO results. Only core metadata changes between these states.
		const native = await page.evaluate((name) => {
			const { getBlockType, createBlock } = wp.blocks;
			if (
				![name, 'core/group', 'core/paragraph'].every(
					(type) => getBlockType(type)?.attributes?.metadata,
				)
			)
				return;
			const editor = wp.data.dispatch('core/block-editor');
			const [first, parent, plain] = wp.data.select('core/block-editor').getBlocks();
			if (parent.name !== 'core/group') return;
			const text = (content, hidden = false) =>
				createBlock('core/paragraph', {
					content,
					metadata: hidden ? { blockVisibility: false } : {},
				});
			const direct = {
				...first,
				attributes: {
					...first.attributes,
					siteoriginPremium: {},
					metadata: { blockVisibility: false },
				},
			};
			const group = {
				...parent,
				attributes: {
					...parent.attributes,
					siteoriginPremium: {},
					metadata: { blockVisibility: false },
				},
				innerBlocks: [...parent.innerBlocks, text('Group notice')],
			};
			const outside = text('Public notice');
			const inside = text('Hidden notice', true);
			const viewport = { blockVisibility: { viewport: { mobile: false } } };
			const visible = { ...plain, attributes: { ...plain.attributes, metadata: viewport } };
			editor.resetBlocks([direct, group, outside, inside, visible]);
			const convert = (block) =>
				wp.blocks.switchToBlockType([block], 'core/group')?.[0]?.innerBlocks[0]?.name ??
				block.name;
			const transform = getBlockType(name).transforms.to.find((t) =>
				t.blocks.includes('core/group'),
			);
			const asGroup = (attrs) =>
				SiteOriginPanels.asGroup(SiteOriginPanels.read(attrs.panelsData), attrs);
			return {
				id: visible.clientId,
				hidden: [direct, group.innerBlocks[0]].map((block) => [
					transform.isMatch(block.attributes, block),
					convert(block),
					asGroup(block.attributes).name,
				]),
				visible: [convert(visible), asGroup(visible.attributes).attributes.metadata],
			};
		}, blockName);
		if (!native) return;
		assert.deepEqual(native.hidden, Array(2).fill([false, blockName, blockName]));
		assert.deepEqual(native.visible, [
			'core/columns',
			{ blockVisibility: { viewport: { mobile: false } } },
		]);
		await checkText([ordinary], [direct, child]);
		assert.match(await projected(), /Public notice/);
		assert.doesNotMatch(await projected(), /Group notice|Hidden notice/);
		if (records.active) assert.deepEqual(batches.flat(), [ordinary, direct, child]);
		const display = (id, value) =>
			page.evaluate(
				({ id, value }) => {
					wp.data.dispatch('core/block-editor').updateBlockAttributes(id, {
						metadata: { blockVisibility: value },
					});
				},
				{ id, value },
			);
		// WordPress 7.2 unmounts the entire canvas for each unselected
		// hidden block. No stale view or gap may reach AIOSEO in that state.
		await page.evaluate(() => wp.data.dispatch('core/block-editor').clearSelectedBlock());
		await display(native.id, false);
		await checkText([], [direct, child, ordinary]);
		const text = await page.evaluate(() => ({
			aioseo: !!window.SiteOriginPanelsConfig.seo?.aioseo,
			content: window.soPanelsBuilderView.map((view) => view.contentPreview).join(''),
		}));
		if (text.aioseo) assert.equal(text.content.split('Public notice').length, 2);
		for (const hidden of [direct, child, ordinary, 'Group notice', 'Hidden notice'])
			assert.ok(!text.content.includes(hidden));
		await display(native.id, { viewport: { mobile: false } });
		await display(records.parent, { viewport: { mobile: false } });
		await checkText([ordinary, child], [direct]);
		assert.match(await projected(), /Group notice/);
		assert.doesNotMatch(await projected(), /Hidden notice/);
		await display(records.first, true);
		await checkText([ordinary, direct, child], []);
		// Core collapses the inline controls of a hidden block. A live
		// workspace opened just before Hide can still own a pending command.
		await editFirst();
		await control(board, 'Live editor').click();
		await canConvert(true, true, live);
		const review = page.getByRole('dialog', { name: 'Convert to WordPress blocks?' });
		await review.waitFor();
		await display(records.first, false);
		await review.waitFor({ state: 'hidden' });
		await checkText([ordinary, child], [direct]);
		assert.equal(
			await page.evaluate(
				(id) => wp.data.select('core/block-editor').getBlockName(id),
				records.first,
			),
			blockName,
		);
		await canConvert(false, false, live);
		await page.keyboard.press('Escape');
		await live.waitFor({ state: 'hidden' });
	},
);
