import assert from 'node:assert/strict';
import { session } from './session.mjs';
import { blockName, gutenberg, post, saveBlock } from './editor-page.mjs';
import { editorRecords } from './editor-site.mjs';

const type = 'SiteOrigin_Widget_Button_Widget';
const paragraph = (content) => ['core/paragraph', { content }];
const reference = (ref) => ['core/block', { ref }];
const button = (name, text) => [
	name,
	{ widgetClass: type, widgetData: { text, url: '/coast/' }, sowVersion: 2 },
];
function layout(title) {
	return [
		blockName,
		{
			panelsData: {
				grids: [{ cells: 1 }],
				grid_cells: [{ grid: 0, weight: 1 }],
				widgets: [
					{
						title,
						text: 'Boundary notes.',
						filter: true,
						panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0 },
					},
				],
			},
		},
	];
}

async function observe(page) {
	const services = await page.evaluate(() => SiteOriginPanelsConfig.seo || {});
	assert.ok(Object.values(services).some(Boolean), 'Install one of the supported SEO providers');
	if (services.yoast) {
		await page.waitForFunction(() => !!window.YoastSEO?.app?.registerModification);
		await page.evaluate(() => {
			const app = window.YoastSEO.app;
			app.registerPlugin('SiteOriginPatternCheck', { status: 'ready' });
			app.registerModification(
				'content',
				(html) => {
					window.patternSample = html;
					return html;
				},
				'SiteOriginPatternCheck',
				99,
			);
			app.refresh();
		});
	}
	await page.evaluate(() => {
		window.readPatternAnalysis = () => {
			const editor = wp.data.select('core/editor');
			const raw = editor.getEditedPostContent();
			const provider = wp.hooks.applyFilters('rank_math_content', raw);
			const text = (markup = '') => {
				const node = document.createElement('template');
				node.innerHTML = markup;
				return (
					(node.content.textContent || '').match(
						/(?:Opening page|Shared lead|Shared override|Shared light|Shared button|Shared end|Page light|Updated page|Page middle|Page button|Closing layout|Closing page|Members only|Hidden paragraph|Hidden action)/g,
					) || []
				);
			};
			const views = Array.isArray(window.soPanelsBuilderView)
				? window.soPanelsBuilderView
				: [];
			return {
				provider: text(provider),
				yoast: text(window.patternSample),
				views: views.flatMap((view) => text(view.layoutPreview)),
				combined: text(views.map((view) => view.contentPreview).join('')),
			};
		};
	});
	return async (updated, removed) => {
		const shared = ['Shared lead', 'Shared light', 'Shared button', 'Shared end'];
		const direct = updated ? 'Updated page' : 'Page light';
		const expected = [
			'Opening page',
			...shared,
			direct,
			'Page middle',
			...(removed ? [] : ['Shared override', ...shared.slice(1)]),
			'Page button',
			'Closing layout',
			'Closing page',
		];
		const layouts = [
			'Shared light',
			direct,
			...(removed ? [] : ['Shared light']),
			'Closing layout',
		];
		await page.waitForFunction(
			({ expected, layouts, services }) => {
				const item = window.readPatternAnalysis();
				const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
				return (
					same(item.provider, expected) &&
					same(item.views, layouts) &&
					(!services.yoast || same(item.yoast, expected)) &&
					(!services.aioseo || same(item.combined, expected))
				);
			},
			{ expected, layouts, services },
		);
		const actual = await page.evaluate(() => window.readPatternAnalysis());
		assert.deepEqual(actual.provider, expected);
		assert.deepEqual(actual.views, layouts);
		if (services.yoast) assert.deepEqual(actual.yoast, expected);
		if (services.aioseo) assert.deepEqual(actual.combined, expected);
	};
}

export async function checkPatternAnalysis(t) {
	assert.ok(
		['127.0.0.1', 'localhost', '[::1]'].includes(new URL(process.env.WP_BASE_URL).hostname),
	);
	const page = await session(t, {
		viewport: { width: 1480, height: 940 },
		reducedMotion: 'reduce',
	});
	await page.route(
		'https://cdn.jsdelivr.net/npm/@emoji-mart/data@latest/sets/15/native.json',
		(route) =>
			route.fulfill({
				json: { categories: [], emojis: {}, aliases: {}, sheet: { cols: 0, rows: 0 } },
			}),
	);
	await gutenberg(page);
	const wb = await page.evaluate(
		(type) => window.SiteOriginWidgets?.widgets?.[type]?.blockName,
		type,
	);
	assert.ok(wb, 'Activate Widgets Bundle and its Button widget');
	const requests = [];
	page.on('request', (request) => {
		if (
			request.method() === 'POST' &&
			/siteorigin-panels(?:%2f|\/)v3(?:%2f|\/)analysis\b/i.test(request.url())
		)
			requests.push(request.postDataJSON());
	});
	const fixture = editorRecords(page);
	try {
		const pattern = await fixture.add('wp_block', 'Shared notes', [
			[
				'core/paragraph',
				{
					content: 'Shared lead',
					metadata: {
						name: 'Intro',
						bindings: { __default: { source: 'core/pattern-overrides' } },
					},
				},
			],
			layout('Shared light'),
			button(wb, 'Shared button'),
			paragraph('Shared end'),
		]);
		const hidden = await fixture.add('wp_block', 'Conditional notes', [layout('Members only')]);
		const hide = { metadata: { blockVisibility: false } };
		const viewport = { metadata: { blockVisibility: { viewport: { mobile: false } } } };
		const record = await fixture.add('page', 'Mixed post', [
			paragraph('Opening page'),
			['core/block', { ref: pattern.id, ...viewport }],
			layout('Page light'),
			paragraph('Page middle'),
			[
				'core/group',
				{
					layout: { type: 'constrained' },
					siteoriginPremium: { disable_logged_out: true },
				},
				[reference(hidden.id)],
			],
			['core/block', { ref: hidden.id, ...hide }],
			[
				'core/group',
				hide,
				[reference(hidden.id), paragraph('Hidden paragraph'), button(wb, 'Hidden action')],
			],
			['core/paragraph', { ...hide, content: 'Hidden paragraph' }],
			[wb, { ...button(wb, 'Hidden action')[1], ...hide }],
			['core/block', { ref: pattern.id, content: { Intro: { content: 'Shared override' } } }],
			button(wb, 'Page button'),
			layout('Closing layout'),
			paragraph('Closing page'),
		]);
		// AIOSEO starts additional CSS imports after the block editor has
		// opened. Leave those requests intact when navigating to the draft.
		if (await page.evaluate(() => !!window.SiteOriginPanelsConfig.seo?.aioseo))
			await page.waitForLoadState('networkidle');
		await gutenberg(page, record.id);
		const snapshot = () =>
			page.evaluate(
				async (path) => (await wp.apiFetch({ path: path + '?context=edit' })).content.raw,
				pattern.path,
			);
		const original = await snapshot();
		const verify = await observe(page);
		await verify(false, false);
		const rendered = (await post(page, record.id)).content.rendered;
		assert.match(rendered, /Shared lead.*Shared override/s);
		const state = await page.evaluate(() => ({
			raw: wp.data.select('core/editor').getEditedPostContent(),
			dirty: wp.data.select('core/editor').isEditedPostDirty(),
		}));
		assert.equal(state.dirty, false);
		assert.equal(state.raw.match(/<!-- wp:block /g)?.length, 5);
		assert.doesNotMatch(state.raw, /Shared light|Members only/);
		assert.match(state.raw, /Hidden paragraph/);
		assert.equal(state.raw.match(/"blockVisibility":false/g)?.length, 4);
		await page.evaluate((name) => {
			const store = wp.data.select('core/block-editor');
			const own = store.getBlocks().find((item) => item.name === name);
			const data = structuredClone(own.attributes.panelsData);
			data.widgets[0].title = 'Updated page';
			wp.data.dispatch('core/block-editor').updateBlockAttributes(own.clientId, {
				panelsData: data,
				contentPreview: undefined,
				soFallback: undefined,
			});
		}, blockName);
		await verify(true, false);
		await page.evaluate(() => {
			const blocks = wp.data.select('core/block-editor').getBlocks();
			const last = blocks.filter((b) => b.name === 'core/block').at(-1);
			wp.data.dispatch('core/block-editor').removeBlocks([last.clientId], false);
		});
		await verify(true, true);
		assert.equal(await saveBlock(page), record.id);
		const current = (await post(page, record.id)).content.raw;
		assert.equal(current.match(/<!-- wp:block /g)?.length, 4);
		assert.match(current, /Updated page/);
		assert.doesNotMatch(current, /Shared light|Members only/);
		assert.match(current, /Hidden paragraph/);
		assert.equal(current.match(/"blockVisibility":false/g)?.length, 4);
		assert.equal(
			await snapshot(),
			original,
			'Reviewing the page must leave the original pattern unchanged',
		);
		assert.ok(requests.some((item) => JSON.stringify(item.layouts).includes('Shared light')));
		assert.ok(
			requests.every(
				(item) =>
					item.postId === record.id &&
					!JSON.stringify(item.layouts).includes('Members only'),
			),
		);
	} finally {
		await fixture.remove();
	}
}
