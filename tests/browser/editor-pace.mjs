import assert from 'node:assert/strict';
import { isDeepStrictEqual } from 'node:util';
import {
	classic,
	control,
	dialog,
	draft,
	getBlocks,
	gutenberg,
	layout,
	open,
	saveBlock,
	saveClassic,
	textbox,
} from './editor-page.mjs';

export function walkingGuide(rows = 48) {
	const grids = [];
	const grid_cells = [];
	const widgets = [];
	for (let grid = 0; grid < rows; grid++) {
		grids.push({ cells: 2, label: 'Section ' + (grid + 1), style: { padding: '8px 14px' } });
		for (let cell = 0; cell < 2; cell++) {
			grid_cells.push({ grid, index: cell, weight: cell ? 0.6 : 0.4 });
			for (let i = 0; i < 2; i++) {
				const id = widgets.length + 1;
				widgets.push({
					title: 'Walk ' + id,
					text:
						'<p>Continue past the harbour. Turn towards the dunes and follow the signs for trail ' +
						id +
						'.</p>',
					languages: { fr: {}, en: { 0: 'Trail ' + id }, ar: [] },
					panels_info: {
						class: 'WP_Widget_Text',
						id: id - 1,
						widget_id: 'coast-' + id,
						grid,
						cell,
						style: { padding: '4px' },
					},
				});
			}
		}
	}
	return { grids, grid_cells, widgets };
}

export async function seedGuide(page, block, source) {
	if (!block) {
		await draft(page);
		await page.waitForLoadState('load');
		await page.evaluate((source) => window.soPanelsBuilderView.setData(source), source);
		return saveClassic(page);
	}
	await gutenberg(page);
	await page.evaluate(
		([doc, small]) => {
			const create = wp.blocks.createBlock;
			wp.data.dispatch('core/editor').editPost({ title: 'Coastal guide' });
			const blocks = [
				create('core/paragraph', { content: 'An introduction.' }),
				create('siteorigin-panels/layout-block', {
					panelsData: doc,
					builder_id: 'guide',
				}),
				create('core/heading', { content: 'Also nearby' }),
				create('siteorigin-panels/layout-block', {
					panelsData: small,
					builder_id: 'nearby',
				}),
			];
			const widgetClass = 'SiteOrigin_Widget_Button_Widget';
			const name = window.SiteOriginWidgets?.widgets?.[widgetClass]?.blockName;
			if (name && wp.blocks.getBlockType(name)?.attributes?.sowVersion)
				blocks.push(
					create(name, {
						widgetClass,
						widgetData: {
							text: 'Ferry timetable',
							url: '/ferry/',
							attributes: { title: 'Departures from the harbour' },
						},
						sowVersion: 2,
					}),
				);
			wp.data.dispatch('core/block-editor').resetBlocks(blocks);
		},
		[source, walkingGuide(2)],
	);
	await page.waitForFunction(() => wp.data.select('core/block-editor').getBlocks().length >= 4);
	return saveBlock(page);
}

// Measure from the browser event to the frame after the expected control or
// content is present. The event and the board can belong to different frames.
async function timeAction(page, source, action, title, position, run) {
	await source.evaluate(
		(element, { action, title, position }) => {
			const host = element.ownerDocument.defaultView.top;
			host.__guideTime = null;
			const type = ['move', 'typing'].includes(action) ? 'keydown' : 'pointerdown';
			element.ownerDocument.defaultView.addEventListener(
				type,
				() => {
					const start = host.performance.now();
					const doc = host.document;
					const board = host.__guideBoard;
					const form = () =>
						doc.querySelector('.sop-widget-form .sop-field input[type="text"]');
					const card = () => board.querySelectorAll('.sop-card-main small')[position];
					function frame() {
						if (host.performance.now() - start > 6000) {
							host.__guideTime = {
								error: [action, title, form()?.value, card()?.textContent],
							};
							return;
						}
						const ready =
							position === null
								? form()?.value === title
								: !doc.querySelector('.sop-modal') && card()?.textContent === title;
						if (!ready) return host.requestAnimationFrame(frame);
						const readyMs = host.performance.now() - start;
						host.requestAnimationFrame(() => {
							host.__guideTime = {
								ms: Math.round(host.performance.now() - start),
								ready: Math.round(readyMs),
								input: doc.activeElement === form(),
								focus: board.ownerDocument.activeElement?.className,
							};
						});
					}
					host.requestAnimationFrame(frame);
				},
				{ once: true, capture: true },
			);
		},
		{ action, title, position },
	);
	await run();
	await page.waitForFunction(() => !!window.__guideTime);
	const result = await page.evaluate(() => window.__guideTime);
	assert.ok(!result.error, JSON.stringify(result.error));
	return result;
}

export async function checkPace(page, block, id, source, ready, enter) {
	if (!block) await open(page, 'post.php?post=' + id + '&action=edit&siteorigin_panels=1');
	const board = block ? await gutenberg(page, id) : classic(page);
	const cards = board.locator('.sop-card-main');
	await board.waitFor();
	if (await board.locator('.sop-preview-edit').count()) {
		if (enter) await enter(board, source);
		else await board.locator('.sop-preview-edit').click();
	}
	await cards.nth(source.widgets.length - 1).waitFor({ state: 'attached' });
	await page.waitForLoadState('load');
	await page.evaluate(() => document.fonts.ready);
	const initial = block ? await getBlocks(page) : await layout(page);
	const original = block ? initial[1].attributes.panelsData : initial;
	assert.equal(original.widgets.length, source.widgets.length);
	assert.deepEqual(original.widgets.at(-1).languages, source.widgets.at(-1).languages);
	if (block)
		assert.equal(
			await page.evaluate(() => wp.data.select('core/editor').isEditedPostDirty()),
			false,
		);
	await board.evaluate((node) => {
		node.ownerDocument.defaultView.top.__guideBoard = node;
	});
	if (ready) await ready(board, initial);
	const modal = dialog(page);
	const field = textbox(page, 'Title');
	const times = [];
	async function measure(source, action, title, position, run = () => source.click()) {
		const result = await timeAction(page, source, action, title, position, run);
		times.push({ action, ...result });
	}
	async function edit(i) {
		await measure(cards.nth(i), 'open', 'Walk ' + (i + 1), null);
		await field.press('End');
		await measure(field, 'typing', 'Walk ' + (i + 1) + ' revised', null, () =>
			field.pressSequentially(' revised'),
		);
	}
	const state = async () =>
		block ? (await getBlocks(page))[1].attributes.panelsData : layout(page);
	await edit(2);
	await control(modal, 'Cancel').click();
	await measure(control(modal, 'Discard changes'), 'discard', 'Walk 3', 2);
	assert.deepEqual(await state(), original);
	if (block)
		assert.equal(
			await page.evaluate(() => wp.data.select('core/editor').isEditedPostDirty()),
			false,
		);
	assert.ok(await board.locator('[data-so-history="undo"]').isDisabled());
	await edit(0);
	await measure(control(modal, 'Next widget'), 'next', 'Walk 2', null);
	await field.press('End');
	await measure(field, 'typing', 'Walk 2 revised', null, () =>
		field.pressSequentially(' revised'),
	);
	await measure(control(modal, 'Apply changes'), 'apply', 'Walk 2 revised', 1);
	const handle = board.locator('.so-row-move').first();
	await handle.focus();
	await measure(handle, 'move', 'Walk 5', 0, () => handle.press('ArrowDown'));
	const undo = board.locator('[data-so-history="undo"]');
	const redo = board.locator('[data-so-history="redo"]');
	await measure(undo, 'undo', 'Walk 1 revised', 0);
	await measure(undo, 'undo', 'Walk 2', 1);
	assert.equal((await state()).widgets[0].title, 'Walk 1 revised');
	await measure(redo, 'redo', 'Walk 2 revised', 1);
	await measure(redo, 'redo', 'Walk 5', 0);
	const changed = await state();
	assert.equal(changed.grids[1].label, original.grids[0].label);
	assert.equal(changed.widgets[4].title, 'Walk 1 revised');
	assert.deepEqual(changed.widgets[4].languages, original.widgets[0].languages);
	assert.equal(changed.widgets[5].title, 'Walk 2 revised');
	assert.equal(changed.widgets[6].title, 'Walk 3');
	assert.deepEqual(changed.widgets.slice(8), original.widgets.slice(8));
	if (block) {
		assert.equal(
			await page.evaluate(() => wp.data.select('core/editor').isEditedPostDirty()),
			true,
		);
		const updated = await getBlocks(page);
		assert.deepEqual(siblings(updated), siblings(initial));
	}
	return times;
}

const siblings = (blocks) => blocks.filter((_, i) => i !== 1);

async function checkNativeHistory(page, board, initial) {
	const edited = await getBlocks(page);
	const original = ['Walk 1', 'Walk 2'];
	const first = ['Walk 1 revised', 'Walk 2'];
	const pair = ['Walk 1 revised', 'Walk 2 revised'];
	const moved = ['Walk 5', 'Walk 6'];
	// Next, Apply, Move, two local Undo operations and two local Redos.
	// Revisit the same data at distinct points in the native history.
	const states = [original, first, pair, moved, pair, first, pair, moved];
	const others = siblings(initial);
	const cards = board.locator('.sop-card-main small');
	for (const action of ['undo', 'redo']) {
		const expected = action === 'undo' ? states.slice(0, -1).reverse() : states.slice(1);
		for (const titles of expected) {
			await page.evaluate((action) => wp.data.dispatch('core/editor')[action](), action);
			await page.waitForFunction(
				(titles) => {
					const doc =
						document.querySelector('iframe[name="editor-canvas"]')?.contentDocument ||
						document;
					const board = doc.querySelector('[data-so-editor="block"]');
					if (!board) return false;
					const labels = board.querySelectorAll('.sop-card-main small');
					return titles.every((text, index) => labels[index]?.textContent === text);
				},
				titles,
				{ timeout: 5000 },
			);
			const blocks = await getBlocks(page);
			const layout = blocks[1].attributes.panelsData;
			assert.deepEqual(
				layout.widgets.slice(0, 2).map((item) => item.title),
				titles,
			);
			assert.equal(layout.widgets.length, 192);
			assert.equal(await cards.last().textContent(), 'Walk 192');
			assert.deepEqual(siblings(blocks), others);
		}
		const current = await getBlocks(page);
		assert.ok(
			isDeepStrictEqual(current[1], (action === 'undo' ? initial : edited)[1]),
			'WordPress ' + action + ' did not restore the complete Layout block',
		);
		assert.equal(
			await page.evaluate(() => wp.data.select('core/editor').isEditedPostDirty()),
			action !== 'undo',
		);
	}
}

async function verifyGeometry(board) {
	const result = await board.evaluate(async (element) => {
		const doc = element.ownerDocument;
		const host = doc.defaultView;
		const rows = [...element.querySelectorAll('[data-so-row-index]')];
		const settle = () =>
			new Promise((resolve) =>
				host.requestAnimationFrame(() => host.requestAnimationFrame(resolve)),
			);
		const grid = element.querySelector('.sop-grid');
		const heights = () => [grid, ...rows].map((node) => node.getBoundingClientRect().height);
		await settle();
		const supported =
			host.CSS?.supports('content-visibility', 'auto') &&
			host.CSS.supports('contain-intrinsic-block-size', 'auto 1px');
		const active = rows.some(
			(node) => host.getComputedStyle(node).contentVisibility === 'auto',
		);
		const deferred = heights();
		const fallback = doc.createElement('style');
		fallback.textContent = '.sop .sop-row{content-visibility:visible!important}';
		doc.head.append(fallback);
		await settle();
		const visible = heights();
		fallback.remove();
		await settle();
		const distance = (test) =>
			Math.max(...visible.map((value, index) => Math.abs(value - test[index])));
		const after = distance(heights());
		// Another Layout's drag can mark this row without setting this grid's
		// drag state. Paint containment would clip the insertion line.
		const target = rows.at(-1);
		target.setAttribute('data-so-insert', 'after');
		const marker = host.getComputedStyle(target).contentVisibility;
		target.removeAttribute('data-so-insert');
		return { height: visible[0], before: distance(deferred), after, marker, supported, active };
	});
	assert.ok(result.height > 1000);
	if (result.supported) assert.ok(result.active, 'No measured rows deferred offscreen work');
	assert.ok(result.before <= 1 && result.after <= 1, JSON.stringify(result));
	assert.notEqual(result.marker, 'auto');
	return result.height;
}

// Count actual calls through the WordPress translation API instead of
// asserting a wall-clock budget on a busy test host.
async function enterWideBoard(board, source) {
	const page = board.page();
	const edit = board.locator('.sop-preview-edit');
	await edit.waitFor();
	const before = await getBlocks(page);
	await page.evaluate(() => {
		const calls = (window.__entryLabels = { rows: 0, widgets: 0, closed: 0 });
		wp.hooks.addFilter(
			'i18n.gettext',
			'siteorigin-tests/entry',
			(translation, text, domain) => {
				if (domain === 'siteorigin-panels') {
					if (text === 'Duplicate row') calls.rows++;
					if (text === 'Duplicate widget') calls.widgets++;
					if (text === 'Delete widget') calls.closed++;
				}
				return translation;
			},
		);
	});
	let labels;
	try {
		// WebKit gives pointer focus to the Gutenberg block itself. With
		// keyboard activation, focus should always move into the board.
		await edit.press('Enter');
		await board
			.locator('.sop-card-main')
			.nth(source.widgets.length - 1)
			.waitFor({ state: 'attached' });
		await page.waitForFunction(() => {
			const doc =
				document.querySelector('[name="editor-canvas"]')?.contentDocument || document;
			return !!doc.activeElement?.closest('.sop-board .sop-toolbar');
		});
		await board.evaluate(async (node) => {
			const host = node.ownerDocument.defaultView;
			await new Promise((done) =>
				host.requestAnimationFrame(() => host.requestAnimationFrame(done)),
			);
		});
		labels = await page.evaluate(() => window.__entryLabels);
	} finally {
		await page.evaluate(() => {
			wp.hooks.removeFilter('i18n.gettext', 'siteorigin-tests/entry');
			delete window.__entryLabels;
		});
	}
	assert.deepEqual(labels, {
		rows: source.grids.length,
		widgets: source.widgets.length,
		closed: 0,
	});
	assert.equal(await board.locator('.sop-columns--wrapped').count(), 0);
	assert.deepEqual(await getBlocks(page), before);
	assert.equal(
		await page.evaluate(() => wp.data.select('core/block-editor').getSelectedBlockClientId()),
		before[1].clientId,
	);
}

export async function checkScale(t, page, block) {
	const source = walkingGuide();
	const id = await seedGuide(page, block, source);
	let board, original;
	const times = await checkPace(
		page,
		block,
		id,
		source,
		async (current, initial) => {
			board = current;
			original = initial;
			await verifyGeometry(board);
			await page.evaluate(() => {
				const counts = (window.__guideEvents = { rows: 0, widgets: 0, moves: 0 });
				const events = window.SiteOriginPanels.events;
				events.on('row_added', () => counts.rows++);
				events.on('widget_added', () => counts.widgets++);
				events.on('widget_sortable_move', () => counts.moves++);
			});
		},
		block ? enterWideBoard : undefined,
	);
	for (const sample of times) {
		if (['open', 'typing', 'next'].includes(sample.action))
			assert.ok(sample.input, sample.action);
		if (sample.action === 'move') assert.match(sample.focus, /so-row-move/);
	}
	t.diagnostic(
		'Event to next frame in ms ' + times.map(({ action, ms }) => action + ' ' + ms).join(', '),
	);
	if (block) await checkNativeHistory(page, board, original);
	const counts = () => page.evaluate(() => window.__guideEvents);
	assert.deepEqual(await counts(), { rows: 0, widgets: 0, moves: 0 });
	const rows = board.locator('.sop-row');
	const last = rows.last();
	const far = last.locator('.sop-card-main').last();
	await far.focus();
	await page.keyboard.press('Enter');
	assert.equal(await textbox(page, 'Title').inputValue(), 'Walk 192');
	await control(dialog(page), 'Cancel').click();
	await dialog(page).waitFor({ state: 'hidden' });
	const natural = await verifyGeometry(board);
	assert.ok(await far.evaluate((button) => button === button.ownerDocument.activeElement));
	await last.scrollIntoViewIfNeeded();
	await last
		.locator('.sop-card .sop-handle')
		.first()
		.dragTo(last.locator('.sop-add-widget').last());
	await far.getByText('Walk 189', { exact: true }).waitFor();
	assert.ok(
		(await verifyGeometry(board)) > natural,
		'The edited row needs space for its third card',
	);
	await board.locator('[data-so-history="undo"]').click();
	// Undo can scroll back to the toolbar. An offscreen row need only be
	// attached until we ask to see it again.
	const restored = far.getByText('Walk 192', { exact: true });
	await restored.waitFor({ state: 'attached' });
	assert.deepEqual(await counts(), { rows: 0, widgets: 0, moves: 2 });
	assert.ok(Math.abs((await verifyGeometry(board)) - natural) <= 1);
	await last.scrollIntoViewIfNeeded();
	await restored.waitFor();
	await page.setViewportSize({ width: 390, height: 844 });
	await rows.first().locator('.sop-columns--wrapped').waitFor({ state: 'attached' });
	assert.ok(
		(await verifyGeometry(board)) > natural,
		'Narrow rows must use the new column heights',
	);
	await page.setViewportSize({ width: 1440, height: 960 });
	await rows.first().locator('.sop-columns--wrapped').waitFor({ state: 'detached' });
	await verifyGeometry(board);
}
