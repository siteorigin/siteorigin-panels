import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip } from './session.mjs';
import { seedGuide, walkingGuide } from './editor-pace.mjs';
import {
	apply,
	blockName,
	clipboardEvent,
	control,
	dialog,
	focused,
	getBlocks,
	gutenberg,
	saveBlock,
	textbox,
	title,
} from './editor-page.mjs';

test(
	'Gutenberg opens an unselected Layout and its widget on the first mobile press',
	{ skip, timeout: 75000 },
	async (t) => {
		const page = await session(t, {
			viewport: { width: 390, height: 820 },
			hasTouch: true,
			reducedMotion: 'reduce',
		});
		const id = await seedGuide(page, true, walkingGuide(2));
		const board = await gutenberg(page, id);
		await board.waitFor();
		const edit = board.locator('.sop-preview-edit');
		const card = board.locator('.sop-card-main').first();
		const original = await getBlocks(page);
		const deselect = async () => {
			await board.evaluate((node) => {
				node.ownerDocument.activeElement?.blur();
				window.top.wp.data.dispatch('core/block-editor').clearSelectedBlock();
			});
			await page.waitForFunction(
				() => !wp.data.select('core/block-editor').getBlockSelectionStart(),
			);
		};
		if (await edit.count()) {
			await board.frameLocator('iframe.sop-frame').getByText('Walk 8').first().waitFor();
			await deselect();
			await edit.tap();
			await card.waitFor();
		}
		await page.setViewportSize({ width: 680, height: 820 });
		await deselect();
		// Hold the mouse down long enough for core's phone toolbar to
		// mount before release if focus moves into the canvas too early.
		await card.click({ delay: 100 });
		assert.equal(await textbox(page, 'Title').inputValue(), 'Walk 1');
		await control(dialog(page), 'Cancel').click();
		await focused(card);
		assert.deepEqual(await getBlocks(page), original);
		assert.equal(
			await page.evaluate(() => wp.data.select('core/editor').isEditedPostDirty()),
			false,
		);
	},
);

async function start(t) {
	const page = await session(t, { reducedMotion: 'reduce' });
	const board = await gutenberg(page);
	// Older editors can open the pattern chooser after the canvas is ready.
	await page.addLocatorHandler(
		page
			.locator(
				'.components-modal__screen-overlay:has(.block-editor-block-preview__container)',
			)
			.first(),
		() => page.keyboard.press('Escape'),
	);
	const frame = page.locator('iframe[name="editor-canvas"]').first();
	const canvas = (await frame.count()) ? frame.contentFrame() : page;
	const prompt = canvas
		.locator('.siteorigin-panels-add-layout-block')
		.getByRole('button', { name: 'Add SiteOrigin Layout' });
	const action = (name) => control(page, name).first().click();
	return { page, board, canvas, prompt, action };
}

async function shortcut(page) {
	await control(page, 'Options').first().click();
	await page.getByRole('menu').filter({ hasText: 'Keyboard shortcuts' }).first().waitFor();
	// WordPress 7.2 moved PluginMoreMenuItem entries under Panels.
	const panels = page.getByRole('menuitem', { name: 'Panels', exact: true });
	if (await panels.count()) await panels.press('ArrowRight');
	return page
		.locator('[role="menu"]:visible :is(button, [role="menuitem"], [role="menuitemcheckbox"])')
		.filter({ hasText: 'Add SiteOrigin Layout' });
}

test(
	'Quick add is available on a blank post, follows core Undo and never replaces a named paragraph',
	{ skip, timeout: 56000 },
	async (t) => {
		const { page, board, canvas, prompt, action } = await start(t);
		await prompt.waitFor();
		assert.equal(await prompt.count(), 1);
		assert.deepEqual(await getBlocks(page), []);
		assert.equal(
			await page.evaluate(() => wp.data.select('core/editor').isEditedPostDirty()),
			false,
		);
		await prompt.press('Enter');
		await board.waitFor();
		assert.deepEqual(
			(await getBlocks(page)).map((b) => b.name),
			[blockName],
		);
		assert.equal(await prompt.count(), 0);
		await action('Undo');
		await prompt.waitFor();
		assert.deepEqual(await getBlocks(page), []);
		await action('Redo');
		await board.waitFor();
		assert.deepEqual(
			(await getBlocks(page)).map((b) => b.name),
			[blockName],
		);
		await action('Undo');
		await prompt.waitFor();
		const paragraph = canvas
			.locator('[data-type="core/paragraph"],.block-editor-default-block-appender__content')
			.first();
		await paragraph.click();
		await page.waitForFunction(() => wp.data.select('core/block-editor').getBlockCount() === 1);
		const empty = await getBlocks(page);
		await page.keyboard.press('Tab');
		await prompt.and(canvas.locator(':focus')).waitFor();
		await page.keyboard.press('Shift+Tab');
		await paragraph.and(canvas.locator(':focus')).waitFor();
		assert.deepEqual(await getBlocks(page), empty);
		await page.keyboard.press('Tab');
		await prompt.and(canvas.locator(':focus')).waitFor();
		// Tab must still leave the writing canvas past this one control.
		await page.keyboard.press('Tab');
		assert.equal(await prompt.and(canvas.locator(':focus')).count(), 0);
		assert.equal(await paragraph.and(canvas.locator(':focus')).count(), 0);
		await prompt.click();
		await board.waitFor();
		assert.deepEqual(
			(await getBlocks(page)).map((b) => b.name),
			[blockName],
		);
		await action('Undo');
		await prompt.waitFor();
		await page.evaluate(() => {
			const [block] = wp.data.select('core/block-editor').getBlocks();
			wp.data
				.dispatch('core/block-editor')
				.updateBlockAttributes(block.clientId, { anchor: 'moorings' });
		});
		await prompt.waitFor({ state: 'hidden' });
		const add = await shortcut(page);
		await add.press('Enter');
		await board.waitFor();
		const blocks = await getBlocks(page);
		assert.deepEqual(
			blocks.map((b) => b.name),
			['core/paragraph', blockName],
		);
		assert.equal(blocks[0].attributes.anchor, 'moorings');
	},
);

const route = {
	grids: [{ cells: 1, label: 'Cliffs' }],
	grid_cells: [{ grid: 0, weight: 1 }],
	widgets: [
		{
			title: 'Crossing',
			text: 'Dawn ferry',
			panels_info: { class: 'WP_Widget_Text', id: 0, grid: 0, cell: 0 },
		},
		{
			title: 'Tide table',
			text: 'High water',
			panels_info: { class: 'WP_Widget_Text', read_only: true, id: 1, grid: 0, cell: 0 },
		},
		{
			region: { fr: {}, en: { 0: 'Harbour' }, ar: [] },
			panels_info: { class: 'SiteOrigin_Test_Offline_Forecast', id: 2, grid: 0, cell: 0 },
		},
	],
};

async function collection(page, canvas) {
	const ids = await page.evaluate(
		({ blockName, route }) => {
			const make = wp.blocks.createBlock;
			const layout = (name, attributes = {}) =>
				make(blockName, {
					panelsData: { ...route, grids: [{ cells: 1, label: name }] },
					...attributes,
				});
			const first = layout('Cliffs');
			const middle = layout('Flood walls', { lock: { move: true, remove: true } });
			const locked = layout('Breakwater', { lock: { edit: true } });
			const group = make('core/group', {}, [middle]);
			const p = (content) => make('core/paragraph', { content });
			const d = wp.data.dispatch('core/block-editor');
			d.insertBlocks([first, p('Low water'), group, locked, p('Dusk')]);
			d.selectBlock(first.clientId);
			return {
				first: first.clientId,
				middle: middle.clientId,
				locked: locked.clientId,
				group: group.clientId,
			};
		},
		{ blockName, route },
	);
	const by = (key) => canvas.locator(`[data-so-layout-owner="${ids[key]}"]`);
	await by('first').waitFor();
	const select = async (key) => {
		await page.evaluate(
			(id) => wp.data.dispatch('core/block-editor').selectBlock(id),
			ids[key],
		);
		await by(key).focus();
	};
	return { ids, by, select };
}

// Core briefly reports a pointer between two blocks in preference to the
// current keyboard selection. Reproduce it without a timing-dependent hover.
async function pointerBetweenOuterBlocks(page) {
	await page.evaluate(() => {
		wp.data
			.dispatch('core/block-editor')
			.showInsertionPoint(undefined, 1, { __unstableWithInserter: true });
	});
}

async function palette(page, label, beforeRun) {
	await page.keyboard.press('ControlOrMeta+k');
	// A command can replace the palette with another dialog containing
	// its own combobox (for example, the row's column count).
	const popup = page.locator('.commands-command-menu:visible');
	const search = popup.getByRole('combobox');
	await search.fill(label);
	await popup
		.locator('[role="option"][aria-selected="true"]')
		.filter({ hasText: label })
		.waitFor();
	if (beforeRun) await beforeRun(page);
	await search.press('Enter');
	await search.waitFor({ state: 'hidden' });
}

test(
	'Gutenberg command palette follows selection, edit locks and the current layout mode',
	{ skip, timeout: 65000 },
	async (t) => {
		const { page, canvas, prompt, action } = await start(t);
		await prompt.waitFor();
		if (!(await page.evaluate(() => !!wp.commands?.useCommand))) {
			assert.equal(await page.locator('#wp-commands-js').count(), 0);
			assert.equal(await prompt.count(), 1);
			return;
		}
		const { by, select, ids } = await collection(page, canvas);
		const before = await getBlocks(page);
		const available = async (name, enabled = true) => {
			await page.waitForFunction(
				({ name, enabled }) =>
					wp.data
						.select('core/commands')
						.getCommands()
						.filter((e) => e.name === 'siteorigin-panels/' + name).length ===
					Number(enabled),
				{ name, enabled },
			);
		};
		const escape = async () => {
			await page.keyboard.press('Escape');
			await dialog(page).waitFor({ state: 'hidden' });
		};
		const first = by('first');
		if (await first.locator('.sop-preview-edit').count())
			await first.locator('.sop-preview-edit').click();
		await control(first, 'Add widget').first().focus();
		await available('preview');
		await palette(page, 'Preview SiteOrigin Layout');
		await first.locator('.sop-preview-edit:focus').waitFor();
		await available('edit');
		await palette(page, 'Edit SiteOrigin Layout');
		await first.locator('.sop-toolbar').waitFor();
		await palette(page, 'Add widget to SiteOrigin Layout');
		await dialog(page)
			.getByRole('searchbox', { name: 'Search widgets' })
			.and(page.locator(':focus'))
			.waitFor();
		await escape();
		await available('live-editor');
		await palette(page, 'Open SiteOrigin Live Editor');
		await dialog(page).locator('.sop-live-editor').waitFor();
		await escape();
		// Opening an unrelated modal here would dismiss the unfinished
		// widget and put the palette behind a Discard changes prompt.
		await first.locator('.sop-card-main').first().press('Enter');
		const input = textbox(page, 'Title');
		await input.fill('Last crossing');
		for (const target of [
			input,
			dialog(page).locator('.components-modal__header button').first(),
		]) {
			await target.press('ControlOrMeta+k');
			assert.equal(
				await page.evaluate(() => wp.data.select('core/commands').isOpen()),
				false,
			);
			assert.equal(await page.locator('.sop-modal:visible').count(), 1);
			assert.equal(await input.inputValue(), 'Last crossing');
		}
		await apply(page);
		await dialog(page).waitFor({ state: 'hidden' });
		assert.equal(
			(await getBlocks(page))[0].attributes.panelsData.widgets[0].title,
			'Last crossing',
		);
		await action('Undo');
		assert.deepEqual(await getBlocks(page), before);
		await select('locked');
		await available('add-row', false);
		await available('add-widget', false);
		await available('live-editor', false);
		await select('middle');
		await available('add-row');
		await palette(page, 'Add row to SiteOrigin Layout');
		await dialog(page)
			.getByRole('combobox', { name: 'Number of columns' })
			.and(page.locator(':focus'))
			.waitFor();
		await escape();
		assert.deepEqual(await getBlocks(page), before);
		await available('insert-layout');
		await palette(page, 'Add SiteOrigin Layout', pointerBetweenOuterBlocks);
		await page.waitForFunction(
			({ group, count }) => {
				const blocks = wp.data.select('core/block-editor');
				return blocks.getBlockCount(group) > 1 || blocks.getBlockCount() > count;
			},
			{ group: ids.group, count: before.length },
		);
		const after = await getBlocks(page);
		assert.equal(after.length, before.length);
		assert.equal(after[2].innerBlocks.length, 2);
		assert.equal(after[2].innerBlocks[0].clientId, ids.middle);
		assert.equal(after[2].innerBlocks[1].name, blockName);
		assert.equal(
			await page.evaluate(() =>
				wp.data.select('core/block-editor').getSelectedBlockClientId(),
			),
			after[2].innerBlocks[1].clientId,
		);
		await action('Undo');
		assert.deepEqual(await getBlocks(page), before);
	},
);

test(
	'Quick add inserts at the selected Layout in a Group and respects a change to the Group lock',
	{ skip, timeout: 56000 },
	async (t) => {
		const { page, canvas, action, prompt } = await start(t);
		await prompt.waitFor();
		const { group, layout } = await page.evaluate(
			({ blockName, route }) => {
				const make = wp.blocks.createBlock;
				const p = (content) => make('core/paragraph', { content });
				const block = make(blockName, { panelsData: route });
				// Use core's default layout. The explicit "constrained" type
				// did not exist in WordPress 5.9.
				const group = make('core/group', {}, [p('Inside'), block, p('End')]);
				const dispatch = wp.data.dispatch('core/block-editor');
				dispatch.insertBlocks([p('Outer'), group, p('Below')]);
				dispatch.selectBlock(block.clientId);
				return { group: group.clientId, layout: block.clientId };
			},
			{ blockName, route },
		);
		await canvas.locator(`[data-block="${layout}"]`).waitFor();
		await prompt.waitFor({ state: 'hidden' });
		const [, before] = await getBlocks(page);
		const add = await shortcut(page);
		await pointerBetweenOuterBlocks(page);
		await add.click();
		const blocks = await getBlocks(page);
		assert.equal(blocks.length, 3);
		assert.deepEqual(
			blocks[1].innerBlocks.map((b) => b.name),
			['core/paragraph', blockName, blockName, 'core/paragraph'],
		);
		assert.equal(
			await page.evaluate(() =>
				wp.data.select('core/block-editor').getSelectedBlockClientId(),
			),
			blocks[1].innerBlocks[2].clientId,
		);
		assert.deepEqual(blocks[1].innerBlocks[1].attributes.panelsData, route);
		await action('Undo');
		assert.deepEqual((await getBlocks(page))[1].innerBlocks, before.innerBlocks);
		await action('Redo');
		assert.deepEqual((await getBlocks(page))[1].innerBlocks, blocks[1].innerBlocks);
		await action('Undo');
		await page.evaluate(
			({ group, layout }) => {
				const dispatch = wp.data.dispatch('core/block-editor');
				dispatch.updateBlockAttributes(group, { templateLock: 'all' });
				dispatch.selectBlock(layout);
			},
			{ group, layout },
		);
		await page.waitForFunction(
			({ group, blockName }) =>
				!wp.data.select('core/block-editor').canInsertBlockType(blockName, group),
			{ group, blockName },
		);
		await pointerBetweenOuterBlocks(page);
		const locked = await shortcut(page);
		assert.equal(await locked.count(), 0);
		assert.deepEqual((await getBlocks(page))[1].innerBlocks, before.innerBlocks);
	},
);

test(
	'Gutenberg List View distinguishes an inner Layout and preserves an author’s block name',
	{ skip, timeout: 57000 },
	async (t) => {
		const { page, canvas, prompt, action } = await start(t);
		await prompt.waitFor();
		const { ids, by, select } = await collection(page, canvas);
		await select('middle');
		const before = await getBlocks(page);
		const overview = page
			.getByRole('button', { name: /^(Document Overview|Open List View|List View)$/ })
			.first();
		if ((await overview.getAttribute('aria-pressed')) !== 'true') await overview.click();
		const tree = page.getByRole('treegrid').first();
		const row = (name) => tree.getByRole('row').filter({ hasText: name }).first();
		const first = 'SiteOrigin Layout · Cliffs';
		const middle = 'SiteOrigin Layout · Flood walls';
		await row(middle).waitFor();
		assert.match(await by('middle').getAttribute('aria-label'), /Flood walls/);
		// WordPress 5.9 uses a button where recent versions use a link.
		await row(first)
			.getByRole('link', { name: first })
			.or(row(first).getByRole('button', { name: first }))
			.first()
			.press('Enter');
		await page.waitForFunction(
			(id) => wp.data.select('core/block-editor').getSelectedBlockClientId() === id,
			ids.first,
		);
		assert.match(await by('first').getAttribute('aria-label'), /Cliffs/);
		assert.deepEqual(await getBlocks(page), before);
		// Older editors preserve imported metadata but have no Rename command.
		if (!(await row(first).getByRole('link', { name: first }).count())) return;
		await row(first).getByRole('button', { name: 'Options' }).first().click();
		await page
			.getByRole('menuitem', { name: /^Rename/ })
			.first()
			.click();
		const field = page.getByRole('dialog', { name: 'Rename' }).getByRole('textbox');
		await field.fill('Eastbound ferries');
		await field.press('Enter');
		const named = row('Eastbound ferries');
		await named.waitFor();
		assert.match(await by('first').getAttribute('aria-label'), /Eastbound ferries/);
		const changed = await getBlocks(page);
		assert.equal(changed[0].attributes.metadata.name, 'Eastbound ferries');
		assert.deepEqual(changed[0].attributes.panelsData, before[0].attributes.panelsData);
		assert.deepEqual(changed.slice(1), before.slice(1));
		await action('Undo');
		await row(first).waitFor();
		assert.deepEqual(await getBlocks(page), before);
		await action('Redo');
		await named.waitFor();
		assert.deepEqual(await getBlocks(page), changed);
	},
);

test(
	'Keyboard undo and redo return a saved Layout with locked and unavailable widgets to the exact post history',
	{ skip, timeout: 76000 },
	async (t) => {
		const { page, board: draft } = await start(t);
		const metadata = {
			layout: { name: 'Ferries', route: { open: false, stops: ['Cliffs'] } },
			group: { name: 'Timetable' },
			paragraph: { route: { priority: 0 } },
		};
		await page.evaluate(
			({ route, blockName, title, metadata }) => {
				const make = wp.blocks.createBlock;
				const item = make(blockName, { panelsData: route, metadata: metadata.layout });
				const group = make('core/group', { metadata: metadata.group }, [
					item,
					make('core/paragraph', { content: 'Open water', metadata: metadata.paragraph }),
				]);
				// Exercise the older Group schema as well as the current one.
				delete group.attributes.layout;
				wp.data.dispatch('core/editor').editPost({ title });
				wp.data
					.dispatch('core/block-editor')
					.insertBlocks([make('core/paragraph', { content: 'Evening ferry' }), group]);
			},
			{ route, blockName, title, metadata },
		);
		await draft.waitFor();
		const id = await saveBlock(page);
		const board = await gutenberg(page, id);
		const cards = board.locator('.sop-card-main');
		async function show() {
			await board.waitFor();
			if (await board.locator('.sop-preview-edit').count())
				await board.locator('.sop-preview-edit').click();
			await cards.first().waitFor();
		}
		const snapshot = () =>
			page.evaluate(() => {
				const [before, group] = wp.data.select('core/block-editor').getBlocks();
				const [block, after] = group.innerBlocks;
				return {
					post: wp.blocks.serialize([before, group]),
					before: wp.blocks.serialize(before),
					after: wp.blocks.serialize(after),
					layout: wp.blocks.serialize(block),
					metadata: {
						layout: block.attributes.metadata,
						group: group.attributes.metadata,
						paragraph: after.attributes.metadata,
					},
					widgets: block.attributes.panelsData.widgets,
					dirty: wp.data.select('core/editor').isEditedPostDirty(),
				};
			});
		await show();
		const saved = await snapshot();
		assert.deepEqual(saved.metadata, metadata);
		assert.equal(saved.dirty, false);
		assert.equal(saved.widgets[1].panels_info.read_only, true);
		assert.deepEqual(saved.widgets[2].region, route.widgets[2].region);
		assert.ok(await cards.nth(1).isDisabled());
		const missing = board.locator('.sop-card--unavailable .sop-card-main');
		await missing.press('Enter');
		await dialog(page)
			.getByText(/Its saved settings have been kept/)
			.waitFor();
		await page.keyboard.press('Escape');
		await dialog(page).waitFor({ state: 'hidden' });
		assert.deepEqual(await snapshot(), saved);
		const paragraph = (content) =>
			page.evaluate((content) => {
				const blocks = wp.data.select('core/block-editor');
				const edit = wp.data.dispatch('core/block-editor');
				edit.__unstableMarkLastChangeAsPersistent?.();
				edit.updateBlockAttributes(blocks.getBlocks()[1].innerBlocks[1].clientId, {
					content,
				});
			}, content);
		// WordPress 5.9 can keep content in getPostEdits() even when Undo
		// restores identical markup. Measure core's own Paragraph behavior
		// on this editor and require the Layout to return to that same state.
		await paragraph('Ferry times');
		await page.waitForFunction(() => wp.data.select('core/editor').hasEditorUndo());
		assert.match((await snapshot()).after, /Ferry times/);
		await page.evaluate(() => wp.data.dispatch('core/editor').undo());
		await page.waitForFunction(() => !wp.data.select('core/editor').hasEditorUndo());
		const nativeUndo = await snapshot();
		assert.deepEqual(nativeUndo, { ...saved, dirty: nativeUndo.dirty });
		// WordPress 6.6 can remount the Group in its saved preview mode.
		await show();
		await cards.first().press('Enter');
		await textbox(page, 'Title').fill('Last ferry');
		await apply(page);
		await dialog(page).waitFor({ state: 'hidden' });
		await page.waitForFunction(() => wp.data.select('core/editor').isEditedPostDirty());
		const first = await snapshot();
		assert.equal(first.widgets[0].title, 'Last ferry');
		assert.equal(first.dirty, true);
		assert.deepEqual(first.widgets.slice(1), saved.widgets.slice(1));
		assert.equal(first.before, saved.before);
		assert.equal(first.after, saved.after);
		await paragraph('High water');
		const second = await snapshot();
		assert.match(second.after, /High water/);
		assert.equal(second.layout, first.layout);
		for (const [key, expected] of [
			['z', first],
			['z', nativeUndo],
			['Shift+z', first],
			['Shift+z', second],
		]) {
			await show();
			await missing.press('ControlOrMeta+' + key);
			await page.waitForFunction(
				({ post, dirty }) => {
					return (
						wp.blocks.serialize(wp.data.select('core/block-editor').getBlocks()) ===
							post && wp.data.select('core/editor').isEditedPostDirty() === dirty
					);
				},
				{ post: expected.post, dirty: expected.dirty },
			);
			assert.deepEqual(await snapshot(), expected);
			assert.equal(
				await page.evaluate(() => wp.data.select('core/editor').hasEditorUndo()),
				expected !== nativeUndo,
			);
		}
		await saveBlock(page);
		await gutenberg(page, id);
		await show();
		const restored = await snapshot();
		assert.deepEqual(restored.metadata, metadata);
		assert.equal(restored.widgets[0].title, 'Last ferry');
		assert.deepEqual(restored.widgets.slice(1), saved.widgets.slice(1));
		assert.equal(restored.before, saved.before);
		assert.equal(restored.after, second.after);
		assert.equal(restored.dirty, false);
	},
);

async function listTransfer(page, ids, before) {
	// Older List Views predate both block names and the clipboard actions.
	const named = await page.evaluate(() => !!wp.commands?.useCommand);
	if (!named) return;
	const overview = page
		.getByRole('button', { name: /^(Document Overview|Open List View|List View)$/ })
		.first();
	if ((await overview.getAttribute('aria-pressed')) !== 'true') await overview.click();
	const list = page.getByRole('treegrid').first();
	const link = (name) => list.getByRole('link', { name }).first();
	const first = link(/Cliffs/);
	await first.click();
	await first.press('Shift+ArrowDown');
	await page.waitForFunction(
		() => wp.data.select('core/block-editor').getSelectedBlockClientIds().length === 2,
	);
	assert.deepEqual(
		await page.evaluate(() => wp.data.select('core/block-editor').getSelectedBlockClientIds()),
		[ids.first, before[1].clientId],
	);
	const copied = await clipboardEvent(list.locator(':focus').first(), 'copy');
	assert.ok(copied.prevented);
	assert.match(copied.html, /SiteOrigin_Test_Offline_Forecast/);
	assert.match(copied.html, /Low water/);
	const group = link(/^Group/);
	await group.click();
	await group.focus();
	const pasted = await clipboardEvent(group, 'paste', {
		'text/html': copied.html,
		'text/plain': copied.plain,
	});
	assert.ok(pasted.prevented);
	await page.waitForFunction(
		(id) => wp.data.select('core/block-editor').getBlockCount(id) === 3,
		ids.group,
	);
	const result = await getBlocks(page);
	assert.equal(result.length, before.length);
	const [kept, layout, para] = result[2].innerBlocks;
	assert.deepEqual(kept, before[2].innerBlocks[0]);
	assert.notEqual(layout.clientId, ids.first);
	assert.deepEqual(layout.attributes.panelsData, before[0].attributes.panelsData);
	assert.equal(para.name, 'core/paragraph');
	assert.deepEqual(para.attributes.content, before[1].attributes.content);
	assert.deepEqual(result.slice(0, 2), before.slice(0, 2));
	assert.deepEqual(result.slice(3), before.slice(3));
	for (const [command, expected] of [
		['z', before],
		['Shift+z', result],
	]) {
		await group.press('ControlOrMeta+' + command);
		await page.waitForFunction(
			({ id, count }) => wp.data.select('core/block-editor').getBlockCount(id) === count,
			{ id: ids.group, count: expected[2].innerBlocks.length },
		);
		assert.deepEqual(await getBlocks(page), expected);
	}
}

test(
	'Clipboard shortcuts on Layout controls do not copy, remove or replace the whole block',
	{ skip, timeout: 54000 },
	async (t) => {
		const { page, canvas, prompt, action } = await start(t);
		await prompt.waitFor();
		const { ids, by, select } = await collection(page, canvas);
		await select('first');
		const root = by('first');
		const previous = { 'text/plain': 'Earlier notes', 'text/html': '<p>Earlier notes</p>' };
		const before = await getBlocks(page);
		async function shortcuts(button, body = canvas.locator('body')) {
			await button.focus();
			assert.ok(await button.evaluate((node) => node.ownerDocument.activeElement === node));
			for (const target of [button, body]) {
				for (const type of ['copy', 'cut']) {
					const result = await clipboardEvent(target, type, previous);
					assert.equal(result.html, previous['text/html']);
					assert.equal(result.plain, previous['text/plain']);
					assert.deepEqual(await getBlocks(page), before);
				}
				await clipboardEvent(target, 'paste', { 'text/plain': 'Paragraph from clipboard' });
				await clipboardEvent(target, 'paste', {
					'text/html': '<!-- wp:paragraph --><p>New block</p><!-- /wp:paragraph -->',
				});
				assert.deepEqual(await getBlocks(page), before);
				assert.ok(
					await button.evaluate((node) => node === node.ownerDocument.activeElement),
				);
			}
		}
		const edit = root.locator('.sop-preview-edit');
		if (await edit.count()) {
			await shortcuts(edit);
			await edit.click();
		}
		const missing = root.locator('.sop-card--unavailable .sop-card-main');
		await shortcuts(missing);
		await shortcuts(root.locator('.sop-toolbar button').first());
		// WordPress can place its native block toolbar in the outer document.
		// Its controls retain their own keyboard and clipboard handling.
		const native = page
			.locator('.block-editor-block-toolbar [aria-label="Add row"]:visible')
			.first();
		if (await native.isVisible()) await shortcuts(native, page.locator('body'));
		// A real text selection still belongs to the browser. This event must
		// be free to perform its default action.
		await missing.focus();
		const highlight = () =>
			missing.evaluate((node) => {
				// Native buttons can exclude their text from Selection.toString().
				const selection = node.ownerDocument.getSelection();
				return selection.rangeCount ? selection.getRangeAt(0).toString() : '';
			});
		await missing.evaluate((node) =>
			node.ownerDocument.getSelection().selectAllChildren(node.querySelector('strong')),
		);
		const selected = await highlight();
		assert.ok(selected.length > 0);
		assert.equal((await clipboardEvent(missing, 'copy')).prevented, false);
		assert.equal(await highlight(), selected);
		await missing.evaluate((node) => node.ownerDocument.getSelection().removeAllRanges());
		// Explicitly focus the WordPress block to restore native commands.
		await select('first');
		const copied = await clipboardEvent(root, 'copy');
		assert.equal(copied.prevented, true);
		assert.match(copied.html, /SiteOrigin_Test_Offline_Forecast/);
		assert.deepEqual(await getBlocks(page), before);
		const cut = await clipboardEvent(root, 'cut');
		assert.equal(cut.html, copied.html);
		await page.waitForFunction(
			(id) => !wp.data.select('core/block-editor').getBlock(id),
			ids.first,
		);
		assert.deepEqual(await getBlocks(page), before.slice(1));
		await action('Undo');
		assert.deepEqual(await getBlocks(page), before);
		await listTransfer(page, ids, before);
	},
);

test(
	'Block editing shortcuts leave a focused widget or toolbar and its neighbours intact',
	{ skip, timeout: 55000 },
	async (t) => {
		const { page, canvas, prompt, action } = await start(t);
		await prompt.waitFor();
		const { by, ids, select } = await collection(page, canvas);
		const original = await getBlocks(page);
		const root = by('first');
		await select('first');
		const preview = root.locator('.sop-preview-edit');
		if (await preview.count()) await preview.click();
		const remove = await page.evaluate(() =>
			wp.keycodes.rawShortcut.access('z').startsWith('ctrl')
				? 'Control+Alt+z'
				: 'Shift+Alt+z',
		);
		const card = root.locator('.sop-card-main').first();
		for (const button of [card, root.locator('.sop-toolbar button').first()]) {
			await button.focus();
			for (const key of [remove, 'ControlOrMeta+Shift+d', 'Backspace', 'Delete']) {
				await page.keyboard.press(key);
				assert.deepEqual(await getBlocks(page), original, key);
				assert.ok(
					await button.evaluate((node) => node.ownerDocument.activeElement === node),
				);
			}
			// A multi-selection can briefly retain focus on the original
			// control before the editor moves it to the writing canvas.
			for (const [key, code] of [
				['Enter', 13],
				['Backspace', 8],
				['Delete', 46],
			]) {
				await select('first');
				await button.focus();
				const result = await button.evaluate(
					(node, { id, key, code }) => {
						const { ownerDocument: doc } = node;
						const view = doc.defaultView;
						const data = view.parent.wp.data;
						const store = data.select('core/block-editor');
						const second = store.getBlockOrder()[1];
						data.dispatch('core/block-editor').multiSelect(id, second);
						const active = doc.activeElement === node;
						const several = store.hasMultiSelection();
						if (active && several) {
							const event = new view.KeyboardEvent('keydown', {
								bubbles: true,
								cancelable: true,
								key,
								keyCode: code,
							});
							node.dispatchEvent(event);
							return { active, several, handled: event.defaultPrevented };
						}
						return { active, several };
					},
					{ id: ids.first, key, code },
				);
				assert.equal(result.several, true);
				if (result.active) assert.equal(result.handled, key === 'Backspace', key);
				assert.deepEqual(await getBlocks(page), original, key);
			}
			// Core can return focus to the canvas on the next frame. Focus
			// the button again without changing the selection. WordPress 5.9
			// collapses it to one block, while newer releases keep both.
			await button.evaluate(async (node) => {
				await new Promise((done) =>
					requestAnimationFrame(() => requestAnimationFrame(done)),
				);
				node.focus();
			});
			const state = () =>
				button.evaluate((node) => {
					const doc = node.ownerDocument;
					const store = doc.defaultView.parent.wp.data.select('core/block-editor');
					return {
						active: doc.activeElement === node,
						editable: node.isContentEditable,
						selection: store.getSelectedBlockClientIds(),
					};
				});
			const held = await state();
			assert.equal(held.active, true);
			assert.equal(held.editable, false);
			if (held.selection.length === 1) {
				assert.deepEqual(held.selection, [ids.first]);
				continue;
			}
			assert.deepEqual(held.selection, [ids.first, original[1].clientId]);
			for (const key of ['Backspace', 'Delete', 'q', 'ControlOrMeta+Shift+d', remove]) {
				await page.keyboard.press(key);
				assert.deepEqual(await state(), held, key);
				assert.deepEqual(await getBlocks(page), original, key);
			}
			for (const type of ['copy', 'cut', 'paste']) {
				const item = await clipboardEvent(button, type, { 'text/plain': 'Unchanged' });
				assert.equal(item.plain, 'Unchanged', type);
				assert.deepEqual(await state(), held, type);
				assert.deepEqual(await getBlocks(page), original, type);
			}
			await select('first');
		}
		await select('first');
		await card.press('Enter');
		await dialog(page).waitFor();
		await page.keyboard.press('Escape');
		await dialog(page).waitFor({ state: 'hidden' });
		assert.deepEqual(await getBlocks(page), original);
		// Focus on the outer block deliberately restores native commands.
		await select('first');
		await page.keyboard.press(remove);
		await page.waitForFunction(
			(id) => !wp.data.select('core/block-editor').getBlock(id),
			ids.first,
		);
		assert.deepEqual(await getBlocks(page), original.slice(1));
		await action('Undo');
		assert.deepEqual(await getBlocks(page), original);
	},
);

test(
	'Adding a Layout follows both ends of a multi-selection without replacing the selected blocks',
	{ skip, timeout: 61000 },
	async (t) => {
		const { page, canvas, prompt, action } = await start(t);
		await prompt.waitFor();
		const { ids, by } = await collection(page, canvas);
		const more = await page.evaluate(
			({ group, blockName, route }) => {
				const d = wp.data.dispatch('core/block-editor');
				const next = wp.blocks.createBlock(blockName, {
					panelsData: { ...route, grids: [{ label: 'Herons', cells: 1 }] },
				});
				d.insertBlocks(
					[wp.blocks.createBlock('core/paragraph', { content: 'Inside the bay' }), next],
					1,
					group,
				);
				return next.clientId;
			},
			{ group: ids.group, blockName, route },
		);
		const available = await page.evaluate(() => !!wp.commands?.useCommand);
		const all = await getBlocks(page);
		const elements = all[2].innerBlocks;
		assert.equal(elements.length, 3);
		const span = async (reverse) => {
			await by('middle').focus();
			const order = [ids.middle, more];
			if (reverse) order.reverse();
			await page.evaluate(
				([first, last]) => wp.data.dispatch('core/block-editor').multiSelect(first, last),
				order,
			);
			await page.waitForFunction((last) => {
				const blocks = wp.data.select('core/block-editor');
				if (blocks.getBlockSelectionEnd() !== last || blocks.getSelectedBlockClientId())
					return false;
				if (!wp.commands?.useCommand) return true;
				const commands = wp.data
					.select('core/commands')
					.getCommands()
					.map((c) => c.name)
					.filter((key) => key.startsWith('siteorigin-panels/'));
				return commands.length === 1 && commands[0] === 'siteorigin-panels/insert-layout';
			}, order[1]);
		};
		for (const reverse of [false, true]) {
			await span(reverse);
			if (available) await palette(page, 'Add SiteOrigin Layout', pointerBetweenOuterBlocks);
			else {
				const add = await shortcut(page);
				await pointerBetweenOuterBlocks(page);
				await add.click();
			}
			await page.waitForFunction(
				({ group, total }) => {
					const s = wp.data.select('core/block-editor');
					return s.getBlockCount(group) !== 3 || s.getBlockCount() !== total;
				},
				{ group: ids.group, total: all.length },
			);
			const blocks = await getBlocks(page);
			const children = blocks[2].innerBlocks;
			assert.equal(children.length, 4);
			const [added] = children.splice(reverse ? 1 : 3, 1);
			assert.equal(added.name, blockName);
			assert.equal(
				await page.evaluate(() =>
					wp.data.select('core/block-editor').getSelectedBlockClientId(),
				),
				added.clientId,
			);
			assert.deepEqual(blocks, all);
			await action('Undo');
			assert.deepEqual(await getBlocks(page), all);
		}
	},
);

test(
	'Native Gutenberg Copy and Cut preserve the displayed legacy order across editors',
	{ skip, timeout: 67000 },
	async (t) => {
		const { page, canvas, prompt, action } = await start(t);
		await prompt.waitFor();
		const note = String.raw`Ferry "map" and \"path\" \\ files -- <a href="?a=1&b=2">פֶרִי</a> -->`;
		const labels = { coast: 'Cape', 7: 'Ridge', 0: 'Pier' };
		const order = [
			['coast', '7', '0'],
			['7', '0', 'coast'],
		];
		const extension = { note, fr: {}, en: { 0: 'Harbour' }, ar: [] };
		const map = {
			grids: [{ cells: 1 }],
			grid_cells: [{ grid: 0, weight: 1 }],
			widgets: Object.fromEntries(
				Object.entries(labels).map(([key, title]) => [
					key,
					{
						title,
						text: 'Crossing',
						panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0 },
					},
				]),
			),
			extension,
		};
		const ids = await page.evaluate(
			async ({ name, map, order, title }) => {
				const make = wp.blocks.createBlock;
				const first = make(name, { builder_id: 'one', panelsData: map });
				const middle = make('core/paragraph', { content: 'At <em>sea</em> &amp; ashore' });
				const nested = make(name, { builder_id: 'two', panelsData: JSON.stringify(map) });
				const group = make('core/group', {}, [nested]);
				wp.data.dispatch('core/editor').editPost({ title });
				const d = wp.data.dispatch('core/block-editor');
				d.insertBlocks([first, middle, group, make('core/paragraph', { content: 'Kept' })]);
				const e = wp.data.select('core/editor');
				const type = e.getCurrentPostType();
				const post = wp.data
					.select('core')
					.getEntityRecord('postType', type, e.getCurrentPostId());
				const siteoriginLayoutOrders = order.map((widgets, i) => ({
					builderId: i ? 'two' : 'one',
					order: { widgets },
				}));
				await wp.data
					.dispatch('core')
					.receiveEntityRecords('postType', type, [{ ...post, siteoriginLayoutOrders }]);
				return {
					first: first.clientId,
					last: group.clientId,
					child: nested.clientId,
					middle: wp.blocks.serialize(middle),
				};
			},
			{ name: blockName, map, order, title },
		);
		const owner = (id) => canvas.locator('[data-so-layout-owner="' + id + '"]');
		const root = owner(ids.first);
		for (const [i, id] of [ids.first, ids.child].entries()) {
			const layout = owner(id);
			await layout.waitFor();
			const edit = layout.locator('.sop-preview-edit');
			if (await edit.count()) await edit.click();
			await layout
				.locator('.sop-card-main')
				.first()
				.filter({ hasText: labels[order[i][0]] })
				.waitFor();
		}
		const previous = await getBlocks(page);
		const selected = async () => {
			await page.evaluate(
				(id) => wp.data.dispatch('core/block-editor').selectBlock(id),
				ids.first,
			);
			await root.focus();
			await page.evaluate(
				({ first, last }) => wp.data.dispatch('core/block-editor').multiSelect(first, last),
				ids,
			);
			await page.waitForFunction(
				() => wp.data.select('core/block-editor').getSelectedBlockClientIds().length === 3,
			);
		};
		const verify = (block, i) => {
			const attrs = block.attributes;
			const data =
				typeof attrs.panelsData === 'string'
					? JSON.parse(attrs.panelsData)
					: attrs.panelsData;
			assert.equal(block.name, blockName);
			assert.deepEqual(data.extension, extension);
			assert.ok(Array.isArray(data.widgets));
			assert.deepEqual(
				data.widgets.map((w) => w.title),
				order[i].map((key) => labels[key]),
			);
		};
		await selected();
		const copied = await clipboardEvent(root, 'copy');
		assert.ok(copied.prevented);
		assert.ok(copied.html.includes(ids.middle));
		if (copied.plain.startsWith('<!-- wp:')) assert.equal(copied.plain, copied.html);
		const parse = (html) => page.evaluate((value) => wp.blocks.parse(value), html);
		const copiedBlocks = await parse(copied.html);
		assert.equal(copiedBlocks.length, 3);
		verify(copiedBlocks[0], 0);
		verify(copiedBlocks[2].innerBlocks[0], 1);
		assert.deepEqual(await getBlocks(page), previous);
		const cut = await clipboardEvent(root, 'cut');
		assert.equal(cut.html, copied.html);
		await page.waitForFunction(() => wp.data.select('core/block-editor').getBlockCount() === 1);
		assert.deepEqual(await getBlocks(page), previous.slice(3));
		await action('Undo');
		assert.deepEqual(await getBlocks(page), previous);
		if (await page.evaluate(() => !!wp.commands?.useCommand)) {
			const overview = page
				.getByRole('button', { name: /^(Document Overview|Open List View|List View)$/ })
				.first();
			if ((await overview.getAttribute('aria-pressed')) !== 'true') await overview.click();
			const group = page
				.getByRole('treegrid')
				.first()
				.getByRole('link', { name: /^Group/ })
				.first();
			await group.click();
			await group.focus();
			const entry = await clipboardEvent(group, 'copy');
			verify((await parse(entry.html))[0].innerBlocks[0], 1);
			assert.deepEqual(await getBlocks(page), previous);

			const hidesBlocks = await page.evaluate(
				() =>
					wp.data
						.select('core/keyboard-shortcuts')
						?.getAllShortcutKeyCombinations?.(
							'core/block-editor/toggle-block-visibility',
						)?.length,
			);
			if (hidesBlocks) {
				// Keyboard focus in List View can refer to a different row than
				// the one selected. Both hidden editors are unmounted here.
				const kept = previous[3].clientId;
				await page.evaluate(
					({ first, last, kept }) => {
						const edit = wp.data.dispatch('core/block-editor');
						edit.selectBlock(kept);
						edit.updateBlockAttributes([first, last], {
							metadata: { blockVisibility: false },
						});
					},
					{ ...ids, kept },
				);
				await root.waitFor({ state: 'detached' });
				await owner(ids.child).waitFor({ state: 'detached' });
				const hidden = await getBlocks(page);
				const list = page.getByRole('treegrid').first();
				for (const [i, id] of [ids.first, ids.last].entries()) {
					const link = list
						.locator('[role="row"][data-block="' + id + '"]')
						.getByRole('link')
						.first();
					await link.focus();
					const [block] = await parse((await clipboardEvent(link, 'copy')).html);
					assert.equal(block.attributes.metadata.blockVisibility, false);
					verify(i ? block.innerBlocks[0] : block, i);
					assert.equal(
						await page.evaluate(() =>
							wp.data.select('core/block-editor').getSelectedBlockClientId(),
						),
						kept,
					);
				}
				assert.deepEqual(await getBlocks(page), hidden);
			}
		}
		// The destination has no source record or ordering hints of its own.
		const other = await start(t);
		await other.prompt.waitFor();
		const target = await other.page.evaluate((title) => {
			const item = wp.blocks.createBlock('core/paragraph');
			wp.data.dispatch('core/editor').editPost({ title });
			wp.data.dispatch('core/block-editor').insertBlocks([item]);
			return item.clientId;
		}, title + ' pasted');
		const field = other.canvas.locator('[data-block="' + target + '"]');
		await field.focus();
		const pasted = await clipboardEvent(field, 'paste', {
			'text/plain': copied.plain,
			'text/html': copied.html,
		});
		assert.ok(pasted.prevented);
		const check = async () => {
			await other.page.waitForFunction(
				() => wp.data.select('core/block-editor').getBlockCount() === 3,
			);
			const blocks = await getBlocks(other.page);
			verify(blocks[0], 0);
			verify(blocks[2].innerBlocks[0], 1);
			assert.equal(
				await other.page.evaluate(() =>
					wp.blocks.serialize(wp.data.select('core/block-editor').getBlocks()[1]),
				),
				ids.middle,
			);
		};
		await check();
		const id = await saveBlock(other.page);
		await gutenberg(other.page, id);
		await check();
	},
);
