import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readFile } from 'node:fs/promises';
import { session, skip, url } from './session.mjs';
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
	classicEditorReady,
	open,
	draft,
	saveClassic,
	saveConversion,
	addText,
	menu,
	gutenberg,
	getBlocks,
	post,
	insert,
	saveBlock,
} from './editor-page.mjs';

test(
	'A Group without a layout keeps its audience rules around an ordinary Layout block',
	{ skip, timeout: 65000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		const rules = { disable_logged_out: true, disable_mobile: true, animation_hide: false };
		const marker = 'Private coastal notes';
		const raw = await page.evaluate(
			({ rules, marker, name, title }) => {
				const { createBlock, serialize } = wp.blocks;
				const panelsData = {
					grids: [{ cells: 1 }],
					grid_cells: [{ grid: 0, weight: 1 }],
					widgets: [
						{
							title: 'For members',
							text: marker,
							panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0, id: 0 },
						},
					],
				};
				// Some releases migrate Groups without a layout through their
				// deprecated schema even when the stored markup is valid.
				const group = createBlock('core/group', { siteoriginPremium: rules }, [
					createBlock(name, { panelsData }),
				]);
				delete group.attributes.layout;
				wp.data.dispatch('core/editor').editPost({ title });
				wp.data.dispatch('core/block-editor').resetBlocks([group]);
				return serialize([group]);
			},
			{ rules, marker, name: blockName, title },
		);
		assert.match(raw, /"siteoriginPremium"/);
		assert.doesNotMatch(raw.split('-->')[0], /"layout"/);
		await board.waitFor();
		const id = await saveBlock(page);
		async function reopen(heading) {
			const current = await gutenberg(page, id);
			await current.waitFor();
			const [group] = await getBlocks(page);
			const [layout] = group.innerBlocks;
			assert.ok(group.isValid && layout.isValid);
			assert.deepEqual(group.attributes.siteoriginPremium, rules);
			assert.equal(layout.name, blockName);
			assert.ok(!layout.attributes.siteoriginPremium?.disable_logged_out);
			assert.equal(layout.attributes.panelsData.widgets[0].text, marker);
			assert.equal(layout.attributes.panelsData.widgets[0].title, heading);
			assert.ok(!layout.attributes.soFallback?.includes(marker));
			assert.ok(!layout.attributes.contentPreview?.includes(marker));
			return current;
		}
		const current = await reopen('For members');
		if (await current.locator('.sop-preview-edit').count())
			await current.locator('.sop-preview-edit').click();
		await current.locator('.sop-card-main').click();
		await textbox(page, 'Title').fill('Revised notes');
		await apply(page);
		assert.equal(await saveBlock(page), id);
		await reopen('Revised notes');
	},
);

test(
	'Core Hide clears both saved Layout previews until each block or Group is shown again',
	{ skip, timeout: 75000 },
	async (t) => {
		const page = await session(t);
		await gutenberg(page);
		const metadata = await page.evaluate(
			(name) =>
				[name, 'core/group'].every(
					(type) => wp.blocks.getBlockType(type)?.attributes?.metadata,
				),
			blockName,
		);
		assert.ok(metadata, 'The editor can preserve Hide on imported blocks');
		const direct = 'At the harbour';
		const nested = 'On the hill';
		const viewport = { viewport: { mobile: false } };
		await page.evaluate(
			({ direct, nested, title, name }) => {
				const create = wp.blocks.createBlock;
				const item = (text) =>
					create(name, {
						panelsData: {
							grids: [{ cells: 1 }],
							grid_cells: [{ grid: 0, weight: 1 }],
							widgets: [
								{
									text,
									panels_info: {
										class: 'WP_Widget_Text',
										grid: 0,
										cell: 0,
										id: 0,
									},
								},
							],
						},
					});
				wp.data.dispatch('core/editor').editPost({ title });
				const parent = create('core/group', {}, [item(nested)]);
				delete parent.attributes.layout;
				wp.data.dispatch('core/block-editor').resetBlocks([item(direct), parent]);
			},
			{ direct, nested, title, name: blockName },
		);
		const id = await saveBlock(page);
		async function read() {
			await gutenberg(page, id);
			const [first, group] = await getBlocks(page);
			const [child] = group.innerBlocks;
			assert.ok(first.isValid && group.isValid && child.isValid);
			assert.equal(first.name, blockName);
			assert.equal(child.name, blockName);
			assert.equal(
				await page.evaluate(() => wp.data.select('core/editor').isEditedPostDirty()),
				false,
			);
			return [first.attributes, child.attributes];
		}
		const original = await read();
		function check(attrs, states) {
			for (const [index, marker] of [direct, nested].entries()) {
				const item = attrs[index];
				assert.deepEqual(item.panelsData, original[index].panelsData);
				assert.equal(item.panelsData.widgets[0].text, marker);
				for (const field of ['soFallback', 'contentPreview'])
					assert.equal(
						!!item[field]?.includes(marker),
						states[index],
						field + ' for ' + marker,
					);
			}
		}
		async function change(states) {
			await page.evaluate((states) => {
				const data = wp.data.select('core/block-editor');
				const editor = wp.data.dispatch('core/block-editor');
				data.getBlocks().forEach((block, index) => {
					const metadata = {
						...block.attributes.metadata,
						blockVisibility: states[index],
					};
					editor.updateBlockAttributes(block.clientId, { metadata });
				});
			}, states);
			assert.equal(await saveBlock(page), id);
			const loaded = await read();
			const saved = (await getBlocks(page)).map(
				(item) => item.attributes.metadata?.blockVisibility,
			);
			assert.deepEqual(saved, states);
			check(
				loaded,
				states.map((setting) => setting !== false),
			);
		}
		check(original, [true, true]);
		await change([false, false]);
		await change([viewport, false]);
		await change([viewport, viewport]);
	},
);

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
		const block = await saveConversion(page, postId);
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
	'Gutenberg can reopen a custom HTML widget with optional list and table tags',
	{ skip, timeout: 65000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		const original =
			'<ul><li>Morning<li>Afternoon</ul><table><tr><td>Lunch</td><td>Noon</td></tr></table>';
		await page.evaluate(
			({ name, title, content }) => {
				const panelsData = {
					grids: [{ cells: 1 }],
					grid_cells: [{ grid: 0, weight: 1 }],
					widgets: [
						{
							title: 'Tide chart',
							content,
							panels_info: { class: 'WP_Widget_Custom_HTML', grid: 0, cell: 0 },
						},
					],
				};
				wp.data.dispatch('core/editor').editPost({ title });
				wp.data
					.dispatch('core/block-editor')
					.insertBlocks([wp.blocks.createBlock(name, { panelsData })]);
			},
			{ name: blockName, title, content: original },
		);
		await board.waitFor();
		const id = await saveBlock(page);
		await gutenberg(page, id);
		const [saved] = await getBlocks(page);
		assert.equal(saved.name, blockName);
		assert.equal(saved.isValid, true);
		assert.equal(saved.attributes.panelsData.widgets[0].content, original);
		assert.match(saved.attributes.soFallback, /<li>Morning<\/li><li>Afternoon<\/li>/);
		assert.match(
			saved.attributes.soFallback,
			/<tbody><tr><td>Lunch<\/td><td>Noon<\/td><\/tr><\/tbody>/,
		);
		await board.waitFor();
	},
);

test(
	'Gutenberg reopens a saved Hero button paragraph alongside a valid copy and a self-closing Layout',
	{ skip, timeout: 65000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		const result = await page.evaluate(
			({ name, title }) => {
				const { createBlock, parse, serialize } = wp.blocks;
				const panelsData = {
					grids: [{ cells: 1 }],
					grid_cells: [{ grid: 0, weight: 1 }],
					widgets: [
						{
							title: 'Walks',
							text: 'The beach at low tide.',
							panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0 },
						},
					],
				};
				const buttons =
					'<div class="sow-hero-buttons"><div class="ow-button-base"><a href="/quay/">Cove &amp; Quay</a></div></div>';
				const authored = '<p style="text-align: center">' + buttons + '</p>';
				// Both fragments look identical after the browser closes an invalid
				// paragraph. The explicitly saved empty paragraphs must stay outside.
				const sibling = '<p style="text-align: center"></p>' + buttons + '<p></p>';
				const raw = '<div class="so-content">' + authored + sibling + authored + '</div>';
				const preview = '<p>Earlier preview</p>';
				const source = serialize([
					createBlock(name, { panelsData, soFallback: raw }),
					createBlock(name, { panelsData, contentPreview: preview }),
				]);
				const blocks = parse(source);
				const reopened = parse(serialize(blocks));
				wp.data.dispatch('core/editor').editPost({ title });
				wp.data.dispatch('core/block-editor').insertBlocks(blocks);
				return {
					valid: [...blocks, ...reopened].map((entry) => entry.isValid),
					consistent: reopened[0].attributes.soFallback === raw,
					selfClosing:
						source.endsWith('/-->') &&
						!reopened[1].attributes.soFallback &&
						reopened[1].attributes.contentPreview === preview,
				};
			},
			{ name: blockName, title },
		);
		assert.deepEqual(result.valid, [true, true, true, true]);
		assert.ok(result.consistent && result.selfClosing);
		await board.waitFor();
		if (await board.locator('.sop-preview-edit').count())
			await board.locator('.sop-preview-edit').click();
		await board.locator('.sop-card-main').first().click();
		await textbox(page, 'Title').fill('Summer walks');
		await apply(page);
		const id = await saveBlock(page);
		await gutenberg(page, id);
		await board.waitFor();
		const saved = await getBlocks(page);
		assert.deepEqual(
			saved.map((entry) => entry.isValid),
			[true, true],
		);
		assert.deepEqual(
			saved.map((entry) => entry.attributes.panelsData.widgets[0].title),
			['Summer walks', 'Walks'],
		);
		const raw = (await post(page, id)).content.raw;
		assert.match(raw, /The beach at low tide/);
		assert.doesNotMatch(raw, /sow-hero-buttons|Earlier preview/);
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
	'New Classic pages follow the automatic loading preference unless the template requires the builder',
	{ skip, timeout: 45000 },
	async (t) => {
		const page = await session(t);
		await open(page, 'post-new.php?post_type=page&siteorigin_panels=1');
		const board = classic(page);
		const editor = page.locator('#postdivrich');
		await board.waitFor();
		// Keep the WordPress settings on this site untouched. Remount the
		// same blank post with the ordinary Add New URL and each preference.
		const mount = (automatic, allowReturn) =>
			page.evaluate(
				({ automatic, allowReturn }) => {
					const container = document.querySelector('[data-so-post]');
					window.SiteOriginPanels.get(container).remove();
					const url = new URL(location.href);
					url.searchParams.delete('siteorigin_panels');
					history.replaceState(history.state, '', url);
					window.SiteOriginPanelsConfig.settings['load-on-attach'] = automatic;
					window.SiteOriginPanelsConfig.builderSupports = { revertToEditor: allowReturn };
					window.SiteOriginPanels.mount(container);
				},
				{ automatic, allowReturn },
			);
		await mount(false, true);
		await control(page, 'Open Page Builder').waitFor();
		assert.ok(await editor.isVisible());
		assert.ok(await form(page).isDisabled());
		await mount(true, true);
		await control(board, 'Return to classic editor').waitFor();
		assert.ok(!(await editor.isVisible()));
		await mount(false, false);
		await board.waitFor();
		assert.ok(!(await editor.isVisible()));
		assert.equal(await control(board, 'Return to classic editor').count(), 0);
		assert.ok(await form(page).isDisabled());
	},
);

test(
	'An empty Classic builder returns to Visual or Text without replacing the WordPress draft',
	{ skip, timeout: 65000 },
	async (t) => {
		const page = await session(t);
		const board = classic(page);
		const editor = page.locator('#postdivrich');
		const back = control(board, 'Return to classic editor');
		const start = control(page, 'Open Page Builder');
		const add = control(page, 'Use existing content');
		// Both the current action and the older post-list action explicitly
		// request a blank layout, regardless of the normal startup preference.
		for (const query of ['siteorigin-page-builder', 'siteorigin_panels']) {
			await open(page, 'post-new.php?post_type=page&' + query + '=1');
			await back.waitFor();
			assert.ok(!(await editor.isVisible()));
			await back.click();
			await start.waitFor();
			await classicEditorReady(page);
			assert.ok(await editor.isVisible());
			assert.ok(await form(page).isDisabled());
		}
		await start.click();
		await control(board, 'Two columns').click();
		assert.equal(await back.count(), 0);
		assert.ok(!(await form(page).isDisabled()));
		await menu(board, 'More layout actions', 'Convert to Layout block');
		await control(dialog(page), 'Prepare conversion').click();
		await control(board, 'Undo').click();
		assert.equal(await back.count(), 0);
		await control(board, 'Cancel conversion').click();
		await back.click();
		assert.ok(await form(page).isDisabled());
		const visual = await page.locator('#wp-content-wrap.tmce-active').isVisible();
		if (visual) await page.locator('#content-html').click();
		const text = page.locator('#content');
		const draft = 'The morning tide &amp; the evening wind.';
		await text.fill(draft);
		await start.click();
		await control(page, 'Start with an empty layout').click();
		await back.click();
		assert.ok(await text.evaluate((node) => node === document.activeElement));
		assert.equal(await text.inputValue(), draft);
		await add.click();
		await board.locator('.sop-card-main').waitFor();
		assert.equal((await layout(page)).widgets[0].text, draft);
		await control(board, 'Undo').click();
		assert.ok(
			await form(page).isDisabled(),
			'The empty layout cannot overwrite the post content',
		);
		assert.equal(await page.locator('#so-panels-panels.attached-to-editor').count(), 0);
		assert.equal(await page.evaluate(() => window.soPanelsBuilderView.contentPreview), '');
		await back.click();
		assert.equal(await text.inputValue(), draft);
		const final = 'Revised in the WordPress text editor.';
		await text.fill(final);
		if (visual) {
			await page.locator('#content-tmce').click();
			await classicEditorReady(page);
		}
		await page.locator('#title').fill('Changing editors');
		assert.equal(
			await page.locator('#post').evaluate((node) => new FormData(node).has('panels_data')),
			false,
		);
		const id = await saveClassic(page);
		assert.equal((await post(page, id)).content.raw, final);
	},
);

async function openClassicBlocks(page, content) {
	const id = await page.evaluate(
		async (content) =>
			(
				await wp.apiFetch({
					path: '/wp/v2/pages',
					method: 'POST',
					data: { title: 'Classic block import', content, status: 'draft' },
				})
			).id,
		content,
	);
	await open(page, 'post.php?post=' + id + '&action=edit&siteorigin_panels=1');
	await control(page, 'Use existing content').waitFor();
	await classicEditorReady(page);
	return id;
}

test(
	'Classic import preserves dynamic Gutenberg blocks and their original markup',
	{ skip, timeout: 90000 },
	async (t) => {
		const page = await session(t);
		await draft(page);
		const content =
			'<!-- wp:paragraph {"align":"center"} -->\n<p class="has-text-align-center">The island path</p>\n<!-- /wp:paragraph -->\n\n' +
			'<!-- wp:site-title {"level":3,"className":"so-island-title"} /-->\n\n' +
			'<!-- wp:latest-posts {"postsToShow":2,"className":"so-island-posts"} /-->';
		const id = await openClassicBlocks(page, content);
		const board = classic(page);
		await page.getByText(/Keep the Block widget/).waitFor();
		const before = await post(page, id);
		assert.match(before.content.rendered, /so-island-title/);
		await page.evaluate(() => {
			wp.hooks.addFilter(
				'siteorigin.panels.widgetVisible',
				'test/without-block',
				(show, id) => show && id !== 'WP_Widget_Block',
			);
		});
		await control(page, 'Use existing content').click();
		await dialog(page)
			.getByText(/WordPress Block widget is unavailable/)
			.waitFor();
		assert.ok(await form(page).isDisabled());
		await page.keyboard.press('Escape');
		await dialog(page).waitFor({ state: 'hidden' });
		await page.evaluate(() =>
			wp.hooks.removeFilter('siteorigin.panels.widgetVisible', 'test/without-block'),
		);
		await control(page, 'Use existing content').click();
		const card = board.locator('.sop-card-main');
		await card.waitFor();
		const widget = (await layout(page)).widgets[0];
		assert.equal(widget.panels_info.class, 'WP_Widget_Block');
		assert.equal(widget.content, content);
		await control(board, 'Undo').click();
		await control(board, 'Use existing content').click();
		await dialog(page)
			.getByText(/Keep the Block widget/)
			.waitFor();
		await control(dialog(page), 'Import content').click();
		await card.waitFor();
		assert.equal((await layout(page)).widgets[0].content, content);
		await card.click();
		assert.equal(await textbox(page, 'Block markup').inputValue(), content);
		await apply(page);
		await dialog(page).waitFor({ state: 'hidden' });
		assert.equal((await post(page, id)).content.raw, before.content.raw);
		assert.equal(await saveClassic(page), id);
		await card.waitFor();
		assert.equal((await layout(page)).widgets[0].content, content);
		const preview = await page.context().newPage();
		try {
			await preview.goto(url('?page_id=' + id + '&preview=true'), {
				waitUntil: 'domcontentloaded',
			});
			await preview
				.getByText('The island path', { exact: true })
				.first()
				.waitFor({ state: 'attached' });
			assert.equal(await preview.locator('.so-island-title').count(), 1);
			if (before.content.rendered.includes('so-island-posts'))
				assert.equal(await preview.locator('.so-island-posts').count(), 1);
		} finally {
			await preview.close();
		}
	},
);

test(
	'Classic import directs existing Layout blocks and mixed pages to their conversion options',
	{ skip, timeout: 90000 },
	async (t) => {
		const page = await session(t);
		await draft(page);
		const panelsData = {
			grids: [{ cells: 1 }],
			grid_cells: [{ grid: 0, weight: 1 }],
			widgets: [
				{
					title: 'The Lighthouse',
					text: 'Map',
					panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0 },
				},
			],
		};
		const original =
			'<!-- wp:' +
			blockName +
			' ' +
			JSON.stringify({ panelsData, anchor: 'old-path' }) +
			' /-->';
		const intro = '<!-- wp:paragraph --><p>Before the layout</p><!-- /wp:paragraph -->';
		for (const body of [
			original,
			intro +
				'\n\n<!-- wp:group --><div class="wp-block-group">' +
				original +
				'</div><!-- /wp:group -->',
		]) {
			const id = await openClassicBlocks(page, body);
			assert.equal(await page.getByText(/Keep the Block widget/).count(), 0);
			const before = (await post(page, id)).content.raw;
			const untouched = await form(page).inputValue();
			for (const second of [false, true]) {
				if (second) await control(page, 'Start with an empty layout').click();
				await control(page, 'Use existing content').click();
				const modal = dialog(page);
				await modal.getByText(/already includes a SiteOrigin Layout block/).waitFor();
				const target = new URL(
					await modal
						.getByRole('link', { name: 'Review conversion options' })
						.getAttribute('href'),
				);
				assert.equal(target.origin, new URL(page.url()).origin);
				assert.equal(target.searchParams.get('post'), String(id));
				assert.equal(await control(modal, 'Import content').count(), 0);
				await page.keyboard.press('Escape');
				await modal.waitFor({ state: 'hidden' });
				assert.equal(await form(page).inputValue(), untouched);
				assert.ok(await form(page).isDisabled());
			}
			assert.equal((await post(page, id)).content.raw, before);
		}
	},
);

test(
	'Classic import keeps untouched source markup and respects edits made in TinyMCE',
	{ skip, timeout: 90000 },
	async (t) => {
		const page = await session(t);
		await open(page, 'post-new.php?post_type=page&siteorigin_panels=1');
		const board = classic(page);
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
			await classicEditorReady(page);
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
		// WordPress can turn decimal entities back into live shortcode delimiters.
		assert.match(
			saved,
			/&#x5B;trail_note place="pass"&#x5D;/,
			'Both shortcode brackets stay inert in portable output',
		);
		assert.doesNotMatch(saved, /\[trail_note\b/);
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
		// On a block-first site, WordPress can now load the block editor.
		// Let its theme data resolve before opening a different post. In
		// WordPress 5.9 Firefox otherwise tears down the store mid-request.
		if (await page.locator('body.block-editor-page').count())
			await page.evaluate(() => wp.data.resolveSelect?.('core')?.getThemeSupports?.());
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
		await saveClassic(page);
		const third = await create();
		const edited = '<div class="custom"><p>New line.</p><p>Second line.</p></div>';
		await page.waitForFunction(() => window.tinymce?.get('content')?.initialized);
		await page.locator('#content-html').click();
		await page.locator('#content').fill(edited);
		await page.locator('#content-tmce').click();
		await page.waitForFunction(() => {
			const editor = window.tinymce?.get('content');
			return (
				editor?.initialized &&
				!editor.isHidden() &&
				editor.getContent().includes('New line.')
			);
		});
		await page.evaluate(() => window.tinymce.get('content').save());
		await importSource();
		assert.equal((await layout(page)).widgets[0].text, edited);
		assert.equal((await post(page, third)).content.raw, content);

		// Exercise the interval where the editor exists and has not loaded
		// its content yet, without depending on a particular network speed.
		await create();
		await control(page, 'Use existing content').evaluate((button) => {
			const get = window.tinymce.get;
			window.tinymce.get = (id) =>
				id === 'content'
					? {
							initialized: false,
							isHidden: () => false,
							isDirty: () => true,
							getContent: () => '',
						}
					: get.call(window.tinymce, id);
			try {
				button.click();
			} finally {
				window.tinymce.get = get;
			}
		});
		await board.locator('.sop-card-main').waitFor();
		assert.equal((await layout(page)).widgets[0].text, content);
	},
);

test(
	'Classic HTML recovery shows a row outline and waits for consent before changing the builder',
	{ skip, timeout: 68000 },
	async (t) => {
		const page = await session(t);
		await open(page, 'post-new.php?post_type=page&siteorigin_panels=1');
		const board = classic(page);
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
		await classicEditorReady(page);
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
		// A WordPress autosave flushes a clean visual editor to the hidden
		// textarea. It must not change the raw import after Undo.
		await page.waitForFunction(() => window.tinymce?.get('content')?.initialized);
		assert.equal(
			await page.evaluate(() => {
				const editor = window.tinymce.get('content');
				editor.save();
				const source = document.querySelector('#content');
				return source.defaultValue !== source.value;
			}),
			true,
		);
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
			'<div class="so-content"><div class="so-content-row"><div class="so-content-column" style="flex:1 1 0%"><div class="so-content-item"><p>Archive view</p></div></div></div>' +
			'<div class="so-content-row"><div class="so-content-column" data-weight="0.72" style="flex:72 1 15rem"><div class="so-content-item"><p>Details</p></div></div>' +
			'<div class="so-content-column" data-weight="0.28" style="flex:28 1 15rem"><div class="so-content-item"><p>Map</p></div></div></div></div>';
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
		assert.deepEqual(
			(await layout(page)).grid_cells.map((cell) => cell.weight),
			[1, 0.72, 0.28],
			'The saved weights take precedence over the display-only flex factors',
		);
	},
);

test(
	'Native conversion keeps link behavior, hidden titles, structured widget data and extension settings',
	{ skip, timeout: 75000 },
	async (t) => {
		const page = await session(t);
		await gutenberg(page);
		const logo = '/wp-includes/images/w-logo-blue.png';
		const button = 'SiteOrigin_Widget_Button_Widget';
		const headline = 'SiteOrigin_Widget_Headline_Widget';
		const image = 'SiteOrigin_Widget_Image_Widget';
		const plain = 'WP_Widget_Text';
		const otherButton = {
			text: 'Map',
			url: '/nearby',
			button_icon: { icon_selected: 'fontawesome-map' },
			attributes: { title: 'Map title' },
		};
		const destinations = [
			{ text: 'Trail', url: '[plugin_destination place="Harbour"]' },
			{ text: 'Directory', url: '/go/[plugin_destination]' },
			{ text: 'Event', url: 'https://example.test/[soirée date="demain" /]' },
		];
		const search = { text: 'Trail map', url: '/search?filters[route]=harbour' };
		const linkedTitle = {
			headline: {
				tag: 'h2',
				text: 'Trail guide',
				destination_url: '/coastal-path/',
				new_window: true,
			},
		};
		const linkedImage = {
			image: 789641,
			image_fallback: logo,
			title: 'Attachment with an alternate image',
			title_position: 'hidden',
			alt: 'The original image',
		};
		const widgets = [
			[plain, { title: 'A &amp; B', text: 'Wind &amp; water' }],
			[plain, { text: '<a href="/walk" aria-label="Read the map" rel="nofollow">See</a>' }],
			[
				button,
				{
					text: 'Ticket',
					url: '/story',
					new_window: true,
					attributes: { title: 'Ticket title', rel: 'sponsored nofollow' },
				},
			],
			[button, otherButton],
			...destinations.map((value) => [button, value]),
			[button, search],
			[headline, linkedTitle],
			[
				image,
				{
					image_fallback: logo,
					title: 'Private tooltip',
					title_position: 'hidden',
					url: '/learn',
					new_window: true,
					rel: 'sponsored',
					alt: 'Blue emblem',
				},
			],
			['SiteOrigin_Widget_Editor_Widget', { text: 'Bare<br>text', autop: false }],
			[
				'WP_Widget_Media_Image',
				{
					url: logo,
					size: 'full',
					link_type: 'custom',
					link_url: '/gallery/',
					link_rel: 'nofollow',
					link_target_blank: true,
					image_title: 'Photo title',
					caption: 'Photo caption',
					alt: 'Photo alternative',
				},
			],
			[plain, { text: 'Place A' }, { extension: { key: 'page-only' } }],
			[plain, { text: 'Place B', languages: { fr: 'Lieu B' } }],
			[plain, { text: 'Place C' }, { style: { audience: 0 } }],
			[plain, { text: '', title: '' }],
			[image, linkedImage],
		].map(([widgetClass, values, info], id) => ({
			...values,
			panels_info: { class: widgetClass, id, grid: 0, cell: 0, ...info },
		}));
		const data = { grids: [{ cells: 1 }], grid_cells: [{ grid: 0, weight: 1 }], widgets };
		const available = await page.evaluate((data) => {
			const api = window.SiteOriginPanels;
			const source = api.read(data);
			wp.hooks.addFilter(
				'siteorigin.panels.convertWidget',
				'test/conversion',
				(result, name, values, info) => {
					values.local = 'test';
					info.local = 'test';
					return result;
				},
			);
			const group = api.asGroup(source, { anchor: 'trails' });
			wp.hooks.removeFilter('siteorigin.panels.convertWidget', 'test/conversion');
			wp.data.dispatch('core/editor').editPost({ title: 'Native map conversion' });
			wp.data.dispatch('core/block-editor').resetBlocks([group]);
			return {
				source: api.write(source),
				names: wp.blocks.getBlockTypes().map((block) => block.name),
			};
		}, data);
		assert.deepEqual(available.source, data);
		const id = await saveBlock(page);
		const saved = await post(page, id);
		assert.match(saved.content.raw, /aria-label="Read the map"/);
		assert.match(saved.content.raw, /Bare<br\/?>text/);
		assert.doesNotMatch(saved.content.raw, /&amp;amp;/);
		await gutenberg(page, id);
		const blocks = await getBlocks(page);
		const flatten = (items) => items.flatMap((item) => [item, ...flatten(item.innerBlocks)]);
		const items = flatten(blocks);
		assert.ok(items.every((block) => block.isValid));
		const attrs = (name) =>
			items.filter((block) => block.name === name).map((block) => block.attributes);
		assert.equal(attrs('core/group')[0].anchor, 'trails');
		assert.equal(
			attrs('core/heading').length,
			1,
			'A hidden image title must not become a heading',
		);
		assert.equal(attrs('core/heading')[0].content, 'A &amp; B');
		assert.equal(attrs('core/paragraph')[0].content, 'Wind &amp; water');
		const nativeButtons = attrs('core/button');
		assert.deepEqual(
			nativeButtons.map(({ text }) => text),
			['Ticket', search.text],
		);
		const [ticket, query] = nativeButtons;
		assert.equal(query.url, search.url);
		assert.equal(ticket.rel, 'sponsored nofollow noopener');
		assert.equal(ticket.linkTarget, '_blank');
		assert.equal(ticket.title, 'Ticket title');
		assert.equal(attrs('core/image').length, 2);
		const [emblem, photo] = attrs('core/image');
		assert.equal(emblem.href, '/learn');
		assert.equal(emblem.title, 'Private tooltip');
		assert.equal(emblem.alt, 'Blue emblem');
		assert.equal(emblem.linkTarget, '_blank');
		assert.equal(emblem.rel, 'sponsored noopener');
		assert.equal(photo.href, '/gallery/');
		assert.equal(photo.rel, 'nofollow noopener');
		assert.equal(photo.title, 'Photo title');
		const retained = attrs(blockName).map((entry) => entry.panelsData.widgets[0]);
		const destinationValues = [
			...retained.filter((item) => item.panels_info.class === button),
			...items
				.filter((item) => item.attributes.widgetClass === button)
				.map((item) => item.attributes.widgetData),
		];
		for (const { text, url } of destinations)
			assert.equal(destinationValues.find((item) => item.text === text)?.url, url);
		assert.deepEqual(retained.find((item) => item.text === 'Place A').panels_info.extension, {
			key: 'page-only',
		});
		assert.deepEqual(retained.find((item) => item.text === 'Place B').languages, {
			fr: 'Lieu B',
		});
		assert.equal(
			retained.find((item) => item.text === 'Place C').panels_info.style.audience,
			0,
		);
		assert.ok(retained.some((item) => item.text === '' && item.panels_info.class === plain));
		for (const [name, expected] of [
			[button, otherButton],
			[headline, linkedTitle],
			[image, linkedImage],
		]) {
			const type = 'sowb/' + name.toLowerCase().replaceAll('_', '-');
			if (available.names.includes(type)) {
				assert.deepEqual(attrs(type)[0].widgetData, expected);
				const restored = await page.evaluate((type) => {
					const blocks = wp.data.select('core/block-editor').getBlocks();
					const flatten = (items) =>
						items.flatMap((item) => [item, ...flatten(item.innerBlocks)]);
					const widget = flatten(blocks).find((item) => item.name === type);
					return window.SiteOriginPanels.fromBlocks([widget]).attributes.panelsData
						.widgets[0];
				}, type);
				assert.equal(restored.panels_info.class, name);
			} else {
				const instance = retained.find((item) => item.panels_info.class === name);
				for (const [key, value] of Object.entries(expected))
					assert.deepEqual(instance[key], value);
			}
		}
	},
);

test(
	'REST edits preserve empty translation objects, keyed numeric entries and empty lists inside a Layout block',
	{ skip, timeout: 90000 },
	async (t) => {
		const page = await session(t);
		const block = await gutenberg(page);
		const languages = { fr: {}, en: { 0: 'English' }, ar: [], de: [{}, [], { 0: 'Deutsch' }] };
		const panelsData = {
			grids: [{ cells: 1 }],
			grid_cells: [{ grid: 0, weight: 1 }],
			widgets: [
				{
					title: 'Coast',
					text: 'A guide to the coastline.',
					languages,
					panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0, id: 0 },
				},
				{
					title: 'Inland',
					content: '<p>The other route.</p>',
					languages,
					panels_info: { class: 'WP_Widget_Custom_HTML', grid: 0, cell: 0, id: 1 },
				},
			],
		};
		await insert(page, { panelsData });
		await block.waitFor();
		const id = await saveBlock(page);
		const check = async (expected) => {
			const saved = await post(page, id);
			assert.equal(saved.status, 'draft');
			const fromRest = await page.evaluate(
				(raw) => wp.blocks.parse(raw)[0].attributes.panelsData,
				saved.content.raw,
			);
			assert.deepEqual(
				fromRest.widgets.map((item) => item.languages),
				[languages, languages],
			);
			assert.deepEqual(
				fromRest.widgets.map((item) => item.title),
				expected,
			);
			await gutenberg(page, id);
			await block.waitFor();
			const [reloaded] = await getBlocks(page);
			assert.equal(reloaded.isValid, true);
			assert.deepEqual(
				reloaded.attributes.panelsData.widgets.map((item) => item.languages),
				[languages, languages],
			);
			if (await block.locator('.sop-preview-edit').count())
				await block.locator('.sop-preview-edit').click();
			await block.locator('.sop-card-main').nth(1).waitFor();
		};
		const titles = ['Coast', 'Inland'];
		for (const [index, title] of ['Côte', 'الطريق الداخلي'].entries()) {
			await check(titles);
			await block.locator('.sop-card-main').nth(index).click();
			await textbox(page, 'Title').fill(title);
			await apply(page);
			await dialog(page).waitFor({ state: 'hidden' });
			assert.equal(await saveBlock(page), id);
			titles[index] = title;
		}
		await check(titles);
	},
);

test(
	'Nested rows that need Page Builder keep their parent widget settings during native conversion',
	{ skip, timeout: 65000 },
	async (t) => {
		const page = await session(t);
		await gutenberg(page);
		const hasNames = await page.evaluate(
			({ name, title }) => {
				const { createBlock, getBlockType, serialize } = wp.blocks;
				const api = window.SiteOriginPanels;
				const inner = {
					grids: [{ cells: 1, style: { mobile_padding: '15px' } }],
					grid_cells: [{ grid: 0, weight: 1 }],
					widgets: [
						{
							text: 'A sheltered path',
							panels_info: { grid: 0, cell: 0, class: 'WP_Widget_Text' },
						},
					],
				};
				const info = (widget, id) => ({
					grid: 0,
					cell: 0,
					class: widget,
					label: 'Wrapper ' + id,
					style: { id, padding: '8px' },
				});
				const input = {
					grids: [{ cells: 1 }],
					grid_cells: [{ grid: 0, weight: 1 }],
					widgets: [
						{
							panels_data: inner,
							builder_id: 'coastline',
							panels_info: info('SiteOrigin_Panels_Widgets_Layout', 'pane'),
						},
						{
							content: serialize([createBlock(name, { panelsData: inner })]),
							panels_info: info('WP_Widget_Block', 'block'),
						},
					],
				};
				wp.data.dispatch('core/editor').editPost({ title });
				wp.data.dispatch('core/block-editor').resetBlocks([api.asGroup(api.read(input))]);
				return !!getBlockType('core/group').attributes.metadata;
			},
			{ name: blockName, title },
		);
		const id = await saveBlock(page);
		await gutenberg(page, id);
		const [outer] = await getBlocks(page);
		assert.equal(outer.name, 'core/group');
		const [pane, block] = outer.innerBlocks[0].innerBlocks[0].innerBlocks;
		assert.ok(pane.isValid && block.isValid);
		assert.equal(pane.name, blockName);
		const widget = pane.attributes.panelsData.widgets[0];
		assert.equal(widget.builder_id, 'coastline');
		assert.equal(widget.panels_info.label, 'Wrapper pane');
		assert.equal(widget.panels_info.style.id, 'pane');
		assert.equal(widget.panels_info.style.padding, '8px');
		assert.equal(widget.panels_data.grids[0].style.mobile_padding, '15px');
		assert.equal(widget.panels_data.widgets[0].text, 'A sheltered path');
		if (hasNames) {
			assert.equal(block.name, 'core/group');
			assert.equal(block.attributes.anchor, 'block');
			assert.equal(block.attributes.metadata.name, 'Wrapper block');
			assert.equal(block.attributes.style.spacing.padding.top, '8px');
			assert.equal(block.innerBlocks[0].name, blockName);
			assert.equal(
				block.innerBlocks[0].attributes.panelsData.grids[0].style.mobile_padding,
				'15px',
			);
		} else {
			assert.equal(block.name, blockName);
			const kept = block.attributes.panelsData.widgets[0];
			assert.equal(kept.panels_info.label, 'Wrapper block');
			assert.equal(kept.panels_info.style.id, 'block');
			assert.match(kept.content, /A sheltered path/);
		}
	},
);

test(
	'Native conversion keeps document extensions editable and round-trips anchors, metadata and bindings',
	{ skip, timeout: 100000 },
	async (t) => {
		const page = await session(t);
		await gutenberg(page);
		const result = await page.evaluate((name) => {
			const api = window.SiteOriginPanels;
			const { createBlock, getBlockType, parse, serialize } = wp.blocks;
			const schema = getBlockType(name);
			const groupSchema = getBlockType('core/group');
			const transform = schema.transforms.to.find((entry) =>
				entry.blocks.includes('core/group'),
			);
			const extension = { disabled: false, index: 0, heading: '', preferences: {} };
			const supports = (key) => schema.attributes[key] && groupSchema.attributes[key];
			const wrapper = { anchor: 'harbor-walk', className: 'harbor-map', align: 'wide' };
			if (supports('metadata')) wrapper.metadata = { name: 'Harbor walk' };
			if (supports('lock')) wrapper.lock = { move: true, remove: false };
			const ordinary = {
				grids: [{ cells: 1 }],
				grid_cells: [{ grid: 0, weight: 1 }],
				widgets: [
					{
						text: 'Along the coast',
						panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0 },
					},
				],
			};
			function convert(panelsData, options = {}) {
				return api.asGroup(api.read(panelsData), { ...options, panelsData });
			}
			const protectedFields = Object.entries(extension).map(([key, value]) => {
				const panelsData = { ...ordinary, [key]: value };
				const child = convert(panelsData);
				return [
					transform.isMatch({ panelsData }),
					child.name,
					child.attributes.panelsData?.[key],
				];
			});
			const unsupportedBinding = convert(ordinary, {
				metadata: {
					bindings: { panelsData: { source: 'core/post-meta', args: { key: 'layout' } } },
				},
			});
			const top = convert({ ...ordinary, ...extension }, { anchor: 'extension-map' });
			const inner = convert({
				...ordinary,
				widgets: [
					{
						panels_data: { ...ordinary, ...extension },
						builder_id: 'nested-harbor',
						panels_info: {
							class: 'SiteOrigin_Panels_Widgets_Layout',
							grid: 0,
							cell: 0,
						},
					},
				],
			});
			const signature = convert({ ...ordinary, sanitize_signature: 'expired' });
			const binding = { source: 'core/post-meta', args: { key: 'harbor_note' } };
			const supportsContent = !!getBlockType('core/paragraph').attributes.metadata;
			const paragraph = createBlock('core/paragraph', {
				content: 'Viewpoint',
				anchor: 'harbor-note',
				...(supportsContent
					? { metadata: { name: 'Viewpoint', bindings: { content: binding } } }
					: {}),
			});
			const native = convert(
				{
					...ordinary,
					widgets: [
						{
							content: serialize([paragraph]),
							panels_info: { class: 'WP_Widget_Block', grid: 0, cell: 0 },
						},
					],
				},
				wrapper,
			);
			const inverse = api.fromBlocks(parse(serialize([native])));
			const shared = {};
			for (const key of Object.keys(wrapper)) shared[key] = inverse.attributes[key];
			const serialized = inverse.attributes.panelsData.widgets[0].content;
			const returned = parse(serialized)[0];
			const rebound = convert(inverse.attributes.panelsData, inverse.attributes);
			wp.data.dispatch('core/editor').editPost({ title: 'Converted harbor guide' });
			wp.data.dispatch('core/block-editor').resetBlocks([top, inner, rebound]);
			return {
				protectedFields,
				extension,
				unsupportedBinding: unsupportedBinding.name,
				wrapper,
				shared,
				binding,
				supportsContent,
				returned: returned.attributes,
				signature: signature.name,
				native: native.name,
			};
		}, blockName);
		assert.deepEqual(
			result.protectedFields,
			Object.values(result.extension).map((value) => [false, blockName, value]),
		);
		assert.equal(result.unsupportedBinding, blockName);
		assert.equal(result.signature, 'core/group');
		assert.equal(result.native, 'core/group');
		assert.deepEqual(result.shared, result.wrapper);
		assert.equal(result.returned.anchor, 'harbor-note');
		if (result.supportsContent)
			assert.deepEqual(result.returned.metadata.bindings.content, result.binding);
		const id = await saveBlock(page);
		await gutenberg(page, id);
		const [top, inner, native] = await getBlocks(page);
		assert.equal(top.name, blockName);
		assert.equal(top.attributes.anchor, 'extension-map');
		const firstChild = (group) => group.innerBlocks[0].innerBlocks[0].innerBlocks[0];
		const nested = firstChild(inner);
		assert.equal(nested.name, blockName);
		const pane = nested.attributes.panelsData.widgets[0];
		assert.equal(pane.builder_id, 'nested-harbor');
		for (const [key, expected] of Object.entries(result.extension)) {
			assert.deepEqual(top.attributes.panelsData[key], expected, key);
			assert.deepEqual(pane.panels_data[key], expected, key);
		}
		assert.equal(native.name, 'core/group');
		for (const [key, expected] of Object.entries(result.wrapper))
			assert.deepEqual(native.attributes[key], expected, key);
		const recovered = firstChild(native);
		assert.equal(recovered.name, 'core/paragraph');
		assert.equal(recovered.attributes.anchor, 'harbor-note');
		if (result.supportsContent)
			assert.deepEqual(recovered.attributes.metadata.bindings.content, result.binding);
	},
);

test(
	'One Gutenberg Undo restores a nested Layout after converting Custom HTML and styled rows',
	{ skip, timeout: 55000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		const markup = '<p>Bring a <a href="#chart">tide chart</a>.</p>';
		const panelsData = {
			grids: [{ cells: 2, style: { gutter: '16px', background: '#ddf5fc' } }, { cells: 1 }],
			grid_cells: [
				{ grid: 0, weight: 0.66 },
				{ grid: 0, weight: 0.34 },
				{ grid: 1, weight: 1 },
			],
			widgets: [
				{
					title: 'Before the tide',
					text: 'Visit the pools.',
					panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0, id: 0 },
				},
				{
					content: markup,
					panels_info: { class: 'WP_Widget_Custom_HTML', grid: 0, cell: 1, id: 1 },
				},
				{
					builder_id: 'small-chart',
					panels_data: {
						grids: [{ cells: 1, style: { mobile_padding: '8px' } }],
						grid_cells: [{ grid: 0, weight: 1 }],
						widgets: [
							{
								text: 'Read the chart.',
								panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0, id: 0 },
							},
						],
					},
					panels_info: {
						class: 'SiteOrigin_Panels_Widgets_Layout',
						grid: 1,
						cell: 0,
						id: 2,
					},
				},
			],
		};
		await page.evaluate(
			({ name, panelsData }) => {
				const { createBlock } = wp.blocks;
				const child = createBlock(name, { panelsData });
				const actions = wp.data.dispatch('core/block-editor');
				actions.insertBlocks(
					createBlock('core/group', {}, [
						createBlock('core/paragraph', { content: 'Coast' }),
						child,
					]),
				);
				actions.selectBlock(child.clientId);
			},
			{ name: blockName, panelsData },
		);
		await board.waitFor();
		if (await board.locator('.sop-preview-edit').count())
			await board.locator('.sop-preview-edit').click();
		await board.locator('.sop-card-main').first().click();
		await textbox(page, 'Title').fill('After the tide');
		await apply(page);
		const child = async () => (await getBlocks(page))[0].innerBlocks[1];
		const original = await child();
		assert.equal(original.attributes.panelsData.widgets[0].title, 'After the tide');
		await menu(board, 'More layout actions', 'Convert to WordPress blocks');
		await apply(page);
		const group = await child();
		assert.equal(group.name, 'core/group');
		const html = group.innerBlocks[0].innerBlocks[1].innerBlocks[0];
		assert.equal(html.name, 'core/html');
		assert.equal(html.innerContent?.join('') || html.attributes.content, markup);
		const retained = group.innerBlocks[1].innerBlocks[0].innerBlocks[0];
		assert.equal(retained.name, blockName);
		assert.equal(
			retained.attributes.panelsData.widgets[0].panels_data.grids[0].style.mobile_padding,
			'8px',
		);

		// The modern Custom HTML editor removes a legacy content attribute on
		// mount. Sending both representations would trap Undo in a new edit.
		const history = async (action) => {
			await page.evaluate((action) => wp.data.dispatch('core/editor')[action](), action);
			await page.evaluate(
				() =>
					new Promise((resolve) =>
						requestAnimationFrame(() => requestAnimationFrame(() => resolve())),
					),
			);
		};
		await history('undo');
		assert.deepEqual((await child()).attributes.panelsData, original.attributes.panelsData);
		await history('redo');
		assert.equal((await child()).name, 'core/group');
		assert.match(
			await page.evaluate(() => wp.data.select('core/editor').getEditedPostContent()),
			/tide chart/,
		);
		await history('undo');
		assert.deepEqual((await child()).attributes.panelsData, original.attributes.panelsData);
	},
);

test(
	'Gutenberg rejects an empty external string and Undo restores the previous Layout',
	{ skip, timeout: 60000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		const original = {
			grids: [{ cells: 1, label: 'North beach' }],
			grid_cells: [{ grid: 0, weight: 1 }],
			widgets: [],
		};
		await insert(page, { panelsData: original });
		await board.waitFor();
		if (await board.locator('.sop-preview-edit').count())
			await board.locator('.sop-preview-edit').click();
		const canvas = (await page.locator('iframe[name="editor-canvas"]').count())
			? page.frameLocator('iframe[name="editor-canvas"]')
			: page;
		await board.locator('.sop-row').waitFor();
		await page.evaluate(() => {
			const [block] = wp.data.select('core/block-editor').getBlocks();
			wp.data
				.dispatch('core/block-editor')
				.updateBlockAttributes(block.clientId, { panelsData: '' });
		});
		await canvas.locator('.so-panels-load-failed-notice').waitFor({ timeout: 5000 });
		assert.equal(await board.count(), 0);
		assert.equal((await getBlocks(page))[0].attributes.panelsData, '');
		await page.evaluate(() => wp.data.dispatch('core/editor').undo());
		await board.getByText('North beach', { exact: true }).first().waitFor();
		assert.deepEqual((await getBlocks(page))[0].attributes.panelsData, original);
	},
);

test(
	'Gutenberg Undo keeps the first row available for Redo on empty and historical Layout blocks',
	{ skip, timeout: 60000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		const encoded = JSON.stringify({ grids: [], grid_cells: [] }, null, 2);
		for (const original of [undefined, encoded]) {
			await insert(page, original === undefined ? {} : { panelsData: original });
			await control(board, 'Two columns').click();
			const first = (await getBlocks(page))[0].attributes.panelsData;
			assert.equal(first.grids[0].cells, 2);
			await page.evaluate(() => wp.data.dispatch('core/editor').undo());
			await control(board, 'One column').waitFor();
			assert.equal((await getBlocks(page))[0].attributes.panelsData, original);
			assert.ok(await control(board, 'Redo').isEnabled());
			await control(board, 'Redo').click();
			assert.deepEqual((await getBlocks(page))[0].attributes.panelsData, first);
			await page.evaluate(() => wp.data.dispatch('core/block-editor').resetBlocks([]));
			await board.waitFor({ state: 'detached' });
		}
	},
);

test(
	'Gutenberg Undo and Redo preserve the right occurrence of repeated widget settings',
	{ skip, timeout: 60000 },
	async (t) => {
		const page = await session(t);
		const board = await gutenberg(page);
		await insert(page, {
			panelsData: {
				grids: [{ cells: 2 }],
				grid_cells: [0, 1].map((index) => ({ grid: 0, index, weight: 0.5 })),
				widgets: [
					{
						title: 'Start',
						text: 'A coastal crossing',
						panels_info: {
							class: 'WP_Widget_Text',
							id: 0,
							grid: 0,
							cell: 0,
							widget_id: 'crossing',
						},
					},
				],
			},
		});
		await board.waitFor();
		if (await board.locator('.sop-preview-edit').count())
			await board.locator('.sop-preview-edit').click();
		const card = board.locator('.sop-card-main');
		const title = () => card.locator('small').textContent();
		const data = async () => (await getBlocks(page))[0].attributes.panelsData;
		const snapshots = [];
		for (const next of ['East pier', 'Harbour', 'East pier', 'Old quay']) {
			await card.click();
			await textbox(page, 'Title').fill(next);
			await apply(page);
			await dialog(page).waitFor({ state: 'hidden' });
			assert.equal(await title(), next);
			snapshots.push(await data());
		}
		assert.deepEqual(snapshots[0], snapshots[2]);
		async function history(action, expected) {
			await page.evaluate((action) => wp.data.dispatch('core/editor')[action](), action);
			await page.evaluate(
				() =>
					new Promise((resolve) =>
						requestAnimationFrame(() => requestAnimationFrame(resolve)),
					),
			);
			assert.deepEqual(await data(), snapshots[expected]);
			assert.equal(await title(), snapshots[expected].widgets[0].title);
		}
		await history('undo', 2);
		await history('undo', 1);
		await history('redo', 2);
		await control(board, 'Undo').click();
		assert.deepEqual(await data(), snapshots[1]);
		await control(board, 'Redo').click();
		await control(board, 'Redo').click();
		assert.deepEqual(await data(), snapshots[3]);
		const divider = board.getByRole('separator');
		await divider.focus();
		for (const width of ['51', '52', '53']) {
			await page.keyboard.press('ArrowRight');
			assert.equal(await divider.getAttribute('aria-valuenow'), width);
		}
		const resized = await data();
		await history('undo', 3);
		assert.equal(await divider.getAttribute('aria-valuenow'), '50');
		await control(board, 'Redo').click();
		assert.deepEqual(await data(), resized);
	},
);
