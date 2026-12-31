import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip, url } from './session.mjs';
import {
	apply,
	blockName,
	control,
	dialog,
	draft,
	getBlocks,
	gutenberg,
	insert,
	menu,
	post,
	saveBlock,
	saveConversion,
} from './editor-page.mjs';

const text = 'WP_Widget_Text';
const image = 'WP_Widget_Media_Image';
const info = (name, id, style = {}) => ({ class: name, id, cell: 0, grid: 0, style });
const layout = (widgets) => ({
	grids: [{ cells: 1 }],
	grid_cells: [{ grid: 0, weight: 1 }],
	widgets,
});
async function review(board) {
	await board.waitFor();
	const edit = board.locator('.sop-preview-edit');
	if (await edit.count()) await edit.click();
	await menu(board, 'More layout actions', 'Convert to WordPress blocks');
}
const flatten = (blocks) => blocks.flatMap((b) => [b, ...flatten(b.innerBlocks)]);

test(
	'Converting Text widgets preserves manual lines, filtered paragraphs and literal comparisons',
	{ skip, timeout: 75000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		const source = [
			{ text: 'Cliff\nHill\n\nRiver', visual: true, filter: false },
			{ text: 'Tide\nTable' },
			{ text: 'Start <em>here</em>\nWalk north\n\nTurn left', filter: true },
			{ text: 'Check 4 < 5 > 3', filter: true },
			{ text: '<p>Keep this paragraph.</p>', visual: true, filter: false },
			{ text: 'Keep <em class="place">these</em>\nlines', filter: true },
			{ text: '<p>One</p><p></p><p>Two</p>' },
		];
		await insert(page, {
			panelsData: layout(
				source.map((item, id) => ({ ...item, panels_info: info(text, id) })),
			),
		});
		await review(board);
		await apply(page);
		const id = await saveBlock(page);
		await gutenberg(page, id);
		await page.waitForFunction(() =>
			wp.data
				.select('core/block-editor')
				.getBlocks()
				.some((block) => block.name === 'core/group'),
		);
		const blocks = flatten(await getBlocks(page));
		assert.ok(
			blocks.every((block) => block.isValid),
			'Reopening left an invalid block',
		);
		const leaf = blocks.filter((block) => !block.innerBlocks.length);
		assert.deepEqual(
			leaf.slice(0, 7).map((block) => block.name),
			[
				'core/html',
				'core/html',
				'core/paragraph',
				'core/paragraph',
				'core/paragraph',
				'core/paragraph',
				blockName,
			],
		);
		const kept = leaf[6].attributes.panelsData.widgets[0];
		assert.equal(kept.text, source[5].text);
		assert.equal(kept.filter, true);
		const saved = (await post(page, id)).content.raw;
		assert.ok(saved.includes(source[0].text));
		assert.ok(saved.includes(source[1].text));
		assert.match(saved, /<p>Start <em>here<\/em><br\s*\/?>\s*Walk north<\/p>/);
		assert.match(saved, /<p>Turn left<\/p>/);
		assert.match(saved, /<p>Check 4 &lt; 5 (?:&gt;|>) 3<\/p>/);
		assert.match(saved, /<p>Keep this paragraph\.<\/p>/);
		// Different versions can represent this as HTML or three paragraphs.
		assert.match(saved, /<p>One<\/p>(?:\s|<!--.*?-->)*<p><\/p>(?:\s|<!--.*?-->)*<p>Two<\/p>/);
	},
);

for (const classic of [true, false]) {
	test(
		'Native image conversion preserves the selected size, links and headings from a ' +
			(classic ? 'classic page' : 'Layout block'),
		{ skip, timeout: 70000 },
		async (t) => {
			const page = await session(t);
			let board = classic ? await draft(page) : await gutenberg(page);
			const files = await page.evaluate(() =>
				wp.apiFetch({ path: '/wp/v2/media?media_type=image&per_page=5' }),
			);
			const file = files.find((item) => item.media_details?.sizes?.thumbnail?.source_url);
			// New installations can have an empty library. Exercise a URL image
			// in that case. With an attachment, supply no URL in the widget.
			const size = !file
				? 'full'
				: classic && file.media_details.sizes.large
					? 'large'
					: 'thumbnail';
			const source =
				file?.media_details.sizes[size]?.source_url ||
				url('wp-includes/images/w-logo-blue.png');
			const link = classic ? '/coast/' : file?.source_url || source;
			const panelsData = layout([
				{
					...(file ? { attachment_id: file.id } : { url: source }),
					size,
					alt: 'Looking across the bay',
					image_title: 'Coastal path',
					caption: 'Sand & stones',
					link_type: classic ? 'custom' : 'file',
					link_url: classic ? link : '',
					link_target_blank: true,
					link_rel: 'nofollow',
					link_classes: 'view-photo',
					panels_info: info(image, 0),
				},
				{
					title: 'Explore the dunes',
					text: '<p>Walk towards the sunset.</p>',
					filter: true,
					panels_info: info(text, 1, { heading_color: '#164334' }),
				},
			]);
			if (classic) {
				await page.evaluate((data) => window.soPanelsBuilderView.setData(data), panelsData);
				await menu(board, 'More layout actions', 'Convert to Layout block');
				await apply(page);
				board = await saveConversion(page);
			} else await insert(page, { panelsData });
			await review(board);
			const before = (await getBlocks(page))[0].attributes.panelsData;
			await apply(page);
			const converted = flatten(await getBlocks(page));
			assert.equal(converted.filter((block) => block.name === blockName).length, 0);
			assert.equal(
				converted.find((block) => block.name === 'core/image')?.attributes.url,
				source,
			);
			await page.evaluate(() => wp.data.dispatch('core/editor').undo());
			assert.deepEqual((await getBlocks(page))[0].attributes.panelsData, before);
			await page.evaluate(() => wp.data.dispatch('core/editor').redo());
			const id = await saveBlock(page);
			const saved = await post(page, id);
			assert.match(
				saved.content.raw,
				/<h3[^>]+color:\s*#164334[^>]*>Explore the dunes<\/h3>/,
			);
			assert.match(saved.content.rendered, /Sand (?:&amp;|&#038;) stones/);
			assert.ok(saved.content.rendered.includes(source));
			await gutenberg(page, id);
			const reopened = flatten(await getBlocks(page));
			assert.ok(reopened.every((b) => b.isValid));
			const photo = reopened.find((b) => b.name === 'core/image').attributes;
			if (file) assert.equal(photo.id, file.id);
			assert.equal(photo.url, source);
			assert.equal(photo.sizeSlug, size);
			assert.equal(photo.alt, 'Looking across the bay');
			assert.equal(photo.title, 'Coastal path');
			assert.equal(photo.caption, 'Sand &amp; stones');
			assert.equal(photo.href, link);
			assert.equal(photo.linkDestination, classic ? 'custom' : 'media');
			assert.equal(photo.linkTarget, '_blank');
			assert.equal(photo.linkClass, 'view-photo');
			assert.equal(photo.rel, 'nofollow noopener');
			assert.equal(
				reopened.find((b) => b.name === 'core/heading').attributes.style.color.text,
				'#164334',
			);
		},
	);
}

test(
	'Conversion keeps unavailable media, custom crops and body heading colors in their widgets',
	{ skip, timeout: 45000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		const widgets = [
			{ attachment_id: 98991, size: 'large', panels_info: info(image, 0) },
			{ attachment_id: 98991, size: 'thumbnail', panels_info: info(image, 1) },
			{
				attachment_id: 98992,
				size: 'custom',
				width: 56,
				height: 38,
				panels_info: info(image, 2),
			},
			{
				title: 'More to see',
				text: '<h4>High tide</h4>',
				panels_info: info(text, 3, { heading_color: '#134567' }),
			},
			// Malformed values must neither trigger a lookup of an unrelated
			// attachment nor silently turn into an external-only image.
			...[true, [98993], '98994e0', 'not-an-id'].map((attachment_id, i) => ({
				attachment_id,
				size: 'full',
				url: '/legacy-image.png',
				panels_info: info(image, i + 4),
			})),
		];
		await insert(page, { panelsData: layout(widgets) });
		const requested = [];
		await page.route('**/*', (route) => {
			const request = decodeURIComponent(route.request().url());
			if (!request.includes('/wp/v2/media') || !request.includes('include='))
				return route.fallback();
			requested.push(request.match(/include=([^&]*)/)[1]);
			return route.fulfill({ json: { message: 'Offline' }, status: 503 });
		});
		await review(board);
		await dialog(page)
			.getByText(/Some images could not be found/)
			.waitFor();
		await control(dialog(page), 'Cancel').click();
		assert.deepEqual((await getBlocks(page))[0].attributes.panelsData.widgets, widgets);
		await review(board);
		await apply(page);
		const kept = flatten(await getBlocks(page)).filter((b) => b.name === blockName);
		assert.deepEqual(requested, ['98991', '98991']);
		assert.equal(kept.length, widgets.length);
		for (const [i, block] of kept.entries()) {
			const { panels_info, ...instance } = block.attributes.panelsData.widgets[0];
			const { panels_info: source, ...expected } = widgets[i];
			assert.deepEqual(instance, expected);
			assert.equal(panels_info.class, source.class);
			assert.deepEqual(panels_info.style, source.style);
		}
	},
);

test(
	'Nested image conversion waits for the selected crop and ignores a cancelled media lookup',
	{ skip, timeout: 45000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		const photo = {
			attachment_id: 98994,
			size: 'thumbnail',
			link_type: 'none',
			panels_info: info(image, 0),
		};
		const source = layout([
			{
				panels_data: layout([photo]),
				panels_info: info('SiteOrigin_Panels_Widgets_Layout', 0),
			},
			{ ...photo, size: 'old-theme-crop', panels_info: info(image, 1) },
		]);
		await insert(page, { panelsData: source });
		const thumbnail = url('wp-includes/images/w-logo-blue.png');
		const full = url('wp-includes/images/w-logo-blue-white-bg.png');
		// Model a custom API middleware that ignores cancellation and settles
		// the first request only after the second lookup has finished.
		await page.evaluate(
			({ thumbnail, full }) => {
				const fetch = wp.apiFetch;
				const requests = [];
				wp.apiFetch = (options) => {
					if (
						!options.path?.includes('/wp/v2/media?') ||
						!options.path.includes('include=98994')
					)
						return fetch(options);
					requests.push(options.signal);
					if (requests.length === 1) {
						return new Promise((resolve) => {
							window.releaseFirst = () => {
								const aborted = requests.map((signal) => signal.aborted);
								resolve([]);
								return aborted;
							};
						});
					}
					return Promise.resolve([
						{
							id: 98994,
							alt_text: 'From the library',
							source_url: full,
							media_details: { sizes: { thumbnail: { source_url: thumbnail } } },
						},
					]);
				};
			},
			{ thumbnail, full },
		);
		await review(board);
		await dialog(page)
			.getByText(/Checking image sizes/)
			.waitFor();
		assert.ok(await control(dialog(page), 'Convert to blocks').isDisabled());
		const cancel = control(dialog(page), 'Cancel');
		assert.ok(await cancel.isEnabled());
		await cancel.click();
		await dialog(page).waitFor({ state: 'hidden' });
		await review(board);
		// A review opens before its media request settles. Wait for the
		// second crop before resolving the stale request with no images.
		await dialog(page)
			.getByRole('button', { name: 'Convert to blocks', exact: true, disabled: false })
			.waitFor();
		assert.deepEqual(await page.evaluate(() => window.releaseFirst()), [true, false]);
		await apply(page);
		const blocks = flatten(await getBlocks(page));
		const native = blocks.filter((b) => b.name === 'core/image');
		assert.equal(native.length, 1);
		assert.equal(native[0].attributes.url, thumbnail);
		assert.equal(native[0].attributes.alt, 'From the library');
		assert.equal(native[0].attributes.href, undefined);
		assert.equal(native[0].attributes.linkDestination, 'none');
		const kept = blocks.filter((b) => b.name === blockName);
		assert.equal(kept.length, 1);
		assert.equal(kept[0].attributes.panelsData.widgets[0].size, 'old-theme-crop');
	},
);

test(
	'Native conversion respects block restrictions and preserves widgets when a block type is removed',
	{ skip, timeout: 55000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		const group = await page.evaluate(() => {
			const { createBlock, serialize } = wp.blocks;
			return serialize([
				createBlock('core/group', {}, [
					createBlock('core/heading', { content: 'Inside a Group' }),
				]),
			]);
		});
		const panelsData = layout([
			{ title: 'Keep this title', text: 'Keep this text', panels_info: info(text, 0) },
			{
				content: '<p>Keep <code>this</code> markup.</p>',
				panels_info: info('WP_Widget_Custom_HTML', 1),
			},
			{ content: group, panels_info: info('WP_Widget_Block', 2) },
			{ text: 'This is a plain paragraph.', panels_info: info(text, 3) },
		]);
		await insert(page, { panelsData });
		const allowed = [blockName, 'core/group', 'core/columns', 'core/column', 'core/paragraph'];
		await review(board);
		// Set the restriction and confirm together. The post editor can
		// refresh its child's settings between two browser events.
		await control(dialog(page), 'Convert to blocks').evaluate((button, allowedBlockTypes) => {
			wp.data.dispatch('core/block-editor').updateSettings({ allowedBlockTypes });
			button.click();
		}, allowed);
		await dialog(page).waitFor({ state: 'hidden' });
		const contents = flatten(await getBlocks(page));
		assert.deepEqual(
			contents.map((b) => b.name),
			[
				'core/group',
				'core/columns',
				'core/column',
				blockName,
				blockName,
				blockName,
				'core/paragraph',
			],
		);
		const kept = contents
			.filter((b) => b.name === blockName)
			.map((b) => b.attributes.panelsData.widgets[0]);
		assert.equal(kept[0].title, panelsData.widgets[0].title);
		assert.equal(kept[1].content, panelsData.widgets[1].content);
		assert.equal(kept[2].content, group);
		await page.evaluate(() => wp.data.dispatch('core/editor').undo());
		for (const removed of ['core/column', blockName]) {
			const unchanged = await page.evaluate(
				({ data, allowedBlockTypes }) => {
					wp.data.dispatch('core/block-editor').updateSettings({ allowedBlockTypes });
					return window.SiteOriginPanels.asGroup(window.SiteOriginPanels.read(data));
				},
				{ data: panelsData, allowedBlockTypes: allowed.filter((name) => name !== removed) },
			);
			assert.equal(unchanged.name, blockName);
			assert.deepEqual(unchanged.attributes.panelsData, panelsData);
		}

		// Older versions throw when asked to create an unregistered block.
		// Newer versions can return an empty core/missing placeholder.
		const output = await page.evaluate((data) => {
			wp.data.dispatch('core/block-editor').updateSettings({ allowedBlockTypes: true });
			wp.blocks.unregisterBlockType('core/html');
			const api = window.SiteOriginPanels;
			return api.asGroup(api.read(data));
		}, panelsData);
		const saved = flatten([output]);
		assert.equal(
			saved.some((b) => b.name === 'core/missing'),
			false,
		);
		assert.equal(
			saved.find((b) => b.name === blockName)?.attributes.panelsData.widgets[0].content,
			panelsData.widgets[1].content,
		);
	},
);

test(
	'Native conversion keeps serialized widget forms private and ordinary shortcodes editable',
	{ skip, timeout: 72000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		const settings = '{&quot;spam&quot;:&quot;shore-form-sample&quot;}';
		const bakery = '[siteorigin_widget_vc so_widget_data="' + settings + '" /]';
		const mirror =
			'[siteorigin_widget class="WP_Widget_Text"]<input type="hidden" value="' +
			settings +
			'" />[/siteorigin_widget]';
		const ordinary = '[harbour_note place="dock"]';
		const decimal = bakery
			.replace('[', '&#91;')
			.replace(']', '&#93;')
			.replaceAll('"', '&quot;');
		const hex = mirror
			.replaceAll('[', '&#x5B;')
			.replaceAll(']', '&#x5D;')
			.replaceAll('<', '&lt;')
			.replaceAll('>', '&gt;')
			.replaceAll('"', '&quot;');
		const native = await page.evaluate(
			({ codes, blockName }) =>
				codes.map((text) => {
					const block = wp.blocks.createBlock('core/shortcode', { text });
					const source = wp.blocks.serialize([block]);
					const [layout] = wp.blocks.switchToBlockType([block], blockName);
					const [widget] = layout.attributes.panelsData.widgets;
					const [group] = wp.blocks.switchToBlockType([layout], 'core/group');
					const returned = group.innerBlocks[0].innerBlocks[0].innerBlocks[0].name;
					return { source, widget, returned };
				}),
			{
				codes: [
					bakery,
					mirror,
					decimal,
					hex,
					'[siteorigin_widget_vc title="Harbour" /]',
					ordinary,
				],
				blockName,
			},
		);
		for (const { source, widget } of native) {
			assert.equal(widget.panels_info.class, 'WP_Widget_Block');
			assert.equal(widget.content, source);
		}
		assert.deepEqual(
			native.map((item) => item.returned),
			[blockName, blockName, blockName, blockName, 'core/shortcode', 'core/shortcode'],
		);
		const protectedSources = [
			{ content: native[0].source, panels_info: info('WP_Widget_Block', 0) },
			{ content: native[1].source, panels_info: info('WP_Widget_Block', 1) },
			{
				text: 'Before ' + decimal + ' After',
				panels_info: info(text, 2),
			},
			{
				content: 'Before ' + hex + ' After',
				panels_info: info('WP_Widget_Custom_HTML', 3),
			},
		];
		const panelsData = layout([
			...protectedSources,
			{ content: native.at(-1).source, panels_info: info('WP_Widget_Block', 4) },
			{ text: 'Ordinary tide table', filter: true, panels_info: info(text, 5) },
		]);
		await insert(page, { panelsData });
		await review(board);
		await apply(page);
		const check = async () => {
			const [outer] = await getBlocks(page);
			assert.equal(outer.name, 'core/group');
			assert.ok(flatten([outer]).every((item) => item.isValid !== false));
			const items = outer.innerBlocks[0].innerBlocks[0].innerBlocks;
			assert.deepEqual(
				items.map((item) => item.name),
				[...protectedSources.map(() => blockName), 'core/shortcode', 'core/paragraph'],
			);
			assert.equal(items.at(-2).attributes.text, ordinary);
			const restored = await page.evaluate(
				() =>
					window.SiteOriginPanels.fromBlocks(
						wp.data.select('core/block-editor').getBlocks(),
					).attributes.panelsData.widgets,
			);
			for (const [i, source] of protectedSources.entries()) {
				assert.equal(restored[i].panels_info.class, source.panels_info.class);
				assert.equal(
					restored[i].content ?? restored[i].text,
					source.content ?? source.text,
				);
			}
			assert.equal(restored.at(-2).content, native.at(-1).source);
		};
		await check();
		const id = await saveBlock(page);
		const { content } = await post(page, id);
		for (const html of [content.raw.replace(/<!--[\s\S]*?-->/g, ''), content.rendered]) {
			assert.doesNotMatch(html, /shore-form-sample|so_widget_data/i);
			assert.match(html, /harbour_note/);
			assert.match(html, /Before/);
			assert.match(html, /After/);
		}
		await gutenberg(page, id);
		await board.waitFor();
		await check();
	},
);

test(
	'Native conversion preserves entire Block widgets when Gutenberg would discard settings',
	{ skip, timeout: 72000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		const paragraph = (settings) =>
			'<!-- wp:paragraph ' +
			JSON.stringify(settings) +
			' -->\n<p>Rock pools</p>\n<!-- /wp:paragraph -->';
		const group = await page.evaluate(() => {
			const { createBlock, serialize } = wp.blocks;
			return serialize([
				createBlock('core/group', {}, [
					createBlock('core/paragraph', { content: 'Rock pools' }),
				]),
			]);
		});
		const nested = group.replace(
			'<!-- wp:paragraph -->',
			'<!-- wp:paragraph {"sunsetNotes":{"fr":{},"en":{"0":"Coast"},"ar":[]}} -->',
		);
		assert.notEqual(nested, group);
		const original = [
			nested,
			paragraph({}) + '\n\n' + paragraph({ retiredField: false }),
			paragraph({ dropCap: 'yes' }),
			'<!-- wp:latest-posts {"postsToShow":3,"customLimit":9} /-->',
			'<!-- wp:latest-posts {"postsToShow":3,} /-->',
		];
		if (
			!(await page.evaluate(
				() => !!wp.blocks.getBlockType('core/paragraph').attributes.metadata,
			))
		)
			original.push(
				paragraph({
					metadata: {
						bindings: {
							content: { source: 'core/post-meta', args: { key: 'tide_note' } },
						},
					},
				}),
			);
		const sources = [...original, group, '<!-- wp:latest-posts {"postsToShow":3} /-->'];
		const panelsData = layout(
			sources.map((content, index) => ({
				content,
				panels_info: info('WP_Widget_Block', index),
			})),
		);
		await insert(page, { panelsData });
		await review(board);
		await apply(page);
		const check = async () => {
			const [outer] = await getBlocks(page);
			assert.equal(outer.name, 'core/group');
			assert.ok(flatten([outer]).every((item) => item.isValid !== false));
			const items = outer.innerBlocks[0].innerBlocks[0].innerBlocks;
			assert.deepEqual(
				items.map((item) => item.name),
				[...original.map(() => blockName), 'core/group', 'core/latest-posts'],
			);
			const retained = items.slice(0, original.length).map((item) => {
				const [widget] = item.attributes.panelsData.widgets;
				assert.equal(widget.panels_info.class, 'WP_Widget_Block');
				return widget.content;
			});
			assert.deepEqual(retained, original);
			assert.equal(items.at(-2).innerBlocks[0].name, 'core/paragraph');
			assert.equal(items.at(-1).attributes.postsToShow, 3);
		};
		await check();
		const id = await saveBlock(page);
		await gutenberg(page, id);
		await board.waitFor();
		await check();
	},
);

test(
	'Configured heading markup keeps its level, classes and color or the complete widget',
	{ skip, timeout: 45000 },
	async (t) => {
		const page = await session(t);
		await gutenberg(page);
		const data = layout([
			{
				title: 'High tide',
				text: 'Check the tide table.',
				panels_info: info(text, 0, { heading_color: '#234567' }),
			},
		]);
		const result = await page.evaluate((data) => {
			const api = window.SiteOriginPanels;
			const source = api.read(data);
			const settings = window.SiteOriginPanelsConfig.settings;
			const previous = settings['title-html'];
			try {
				settings['title-html'] = '<h2 class="widget-title tidal-chart">{{title}}</h2>';
				const html = wp.blocks.serialize([api.asGroup(source)]);
				const parsed = wp.blocks.parse(html);
				settings['title-html'] = '<h2><span>{{title}}</span></h2>';
				const preserved = api.asGroup(source);
				return { html, parsed, preserved };
			} finally {
				settings['title-html'] = previous;
			}
		}, data);
		assert.match(result.html, /<h2\b[^>]*>High tide<\/h2>/);
		const heading = flatten(result.parsed).find((b) => b.name === 'core/heading');
		assert.ok(heading.isValid);
		assert.equal(heading.attributes.level, 2);
		assert.equal(heading.attributes.className, 'widget-title tidal-chart');
		assert.equal(heading.attributes.style.color.text, '#234567');
		const retained = flatten([result.preserved]).find((b) => b.name === blockName);
		assert.equal(retained.attributes.panelsData.widgets[0].title, 'High tide');
		assert.equal(
			retained.attributes.panelsData.widgets[0].panels_info.style.heading_color,
			'#234567',
		);
	},
);

test(
	'Row names, color labels and ratio presets survive native conversion, reload and a return to Page Builder',
	{ skip, timeout: 45000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		const options = { color_label: '3', ratio: 1.5, ratio_direction: 'right' };
		const label = 'Trail map';
		const data = {
			grids: [{ cells: 2, label, ...options }],
			grid_cells: [
				{ grid: 0, weight: 0.4 },
				{ grid: 0, weight: 0.6 },
			],
			widgets: [{ text: 'Follow the coast.', panels_info: info(text, 0) }],
		};
		await insert(page, { panelsData: data });
		await review(board);
		await apply(page);
		const id = await saveBlock(page);
		await gutenberg(page, id);
		const { supported, row, restored, unknown } = await page.evaluate(() => {
			const api = window.SiteOriginPanels;
			const blocks = wp.data.select('core/block-editor').getBlocks();
			const row = blocks[0].innerBlocks[0];
			const restored = api.fromBlocks(blocks).attributes.panelsData;
			const supported = !!wp.blocks.getBlockType('core/columns')?.attributes.metadata;
			let unknown;
			if (supported) {
				// Preserve future options inside the original block if this
				// editor cannot represent them in a Page Builder row.
				const copy = wp.blocks.parse(wp.blocks.serialize(blocks));
				const attrs = copy[0].innerBlocks[0].attributes;
				attrs.metadata = {
					...attrs.metadata,
					siteoriginPanelsRow: {
						...attrs.metadata?.siteoriginPanelsRow,
						extension: 'future-field',
					},
				};
				unknown = api.fromBlocks(copy).attributes.panelsData.widgets[0];
			}
			return { supported, row, restored, unknown };
		});
		assert.ok(row.isValid);
		if (supported) {
			assert.equal(row.name, 'core/columns');
			assert.equal(row.attributes.metadata.name, label);
			assert.deepEqual(row.attributes.metadata.siteoriginPanelsRow, options);
			assert.equal(unknown.panels_info.class, 'WP_Widget_Block');
			assert.match(unknown.content, /future-field/);
		} else {
			assert.equal(row.name, blockName);
			assert.equal(row.attributes.panelsData.widgets[0].text, 'Follow the coast.');
		}
		for (const [key, value] of Object.entries(data.grids[0]))
			assert.equal(restored.grids[0][key], value, key);
		assert.deepEqual(
			restored.grid_cells.map((cell) => cell.weight),
			[0.4, 0.6],
		);
	},
);
