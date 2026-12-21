import assert from 'node:assert/strict';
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
			wp.data.dispatch('core/block-editor').resetBlocks([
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
			]);
		},
		[source, walkingGuide(2)],
	);
	await page.waitForFunction(() => wp.data.select('core/block-editor').getBlocks().length === 4);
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

export async function checkPace(page, block, id, source, ready) {
	if (!block) await open(page, 'post.php?post=' + id + '&action=edit&siteorigin_panels=1');
	const board = block ? await gutenberg(page, id) : classic(page);
	const cards = board.locator('.sop-card-main');
	await board.waitFor();
	if (await board.locator('.sop-preview-edit').count())
		await board.locator('.sop-preview-edit').click();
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
	if (ready) await ready(board);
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
		for (const i of [0, 2, 3]) assert.deepEqual(updated[i], initial[i]);
	}
	return times;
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

export async function checkScale(t, page, block) {
	const source = walkingGuide();
	const id = await seedGuide(page, block, source);
	let board;
	const times = await checkPace(page, block, id, source, async (current) => {
		board = current;
		await verifyGeometry(board);
	});
	for (const sample of times) {
		if (['open', 'typing', 'next'].includes(sample.action))
			assert.ok(sample.input, sample.action);
		if (sample.action === 'move') assert.match(sample.focus, /so-row-move/);
	}
	t.diagnostic(
		'Event to next frame in ms ' + times.map(({ action, ms }) => action + ' ' + ms).join(', '),
	);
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
