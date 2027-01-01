import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip } from './session.mjs';
import { control, dialog, draft, gutenberg, insert, layout } from './editor-page.mjs';

function sample() {
	const rows = [[1], [0.65, 0.35], [1 / 3, 1 / 3, 1 / 3], [1]];
	const cells = rows.flatMap((weights, grid) =>
		weights.map((weight, index) => ({ weight, grid, index })),
	);
	return {
		grids: rows.map((weights, i) => ({
			cells: weights.length,
			label: i === 1 ? 'Walk details' : '',
		})),
		grid_cells: cells,
		widgets: cells.map(({ grid, index }, id) => ({
			title: 'Trail ' + (id + 1),
			text: '<p>Take the coast path.</p>',
			panels_info: { class: 'WP_Widget_Text', grid, cell: index, id },
		})),
	};
}

async function geometry(root) {
	return root.evaluate((board) => {
		const height = (el) => el.getBoundingClientRect().height;
		const columns = [...board.querySelectorAll('.sop-column')];
		const cards = [...board.querySelectorAll('.sop-card')];
		return {
			tools: height(board.querySelector('.sop-toolbar')),
			rows: [...board.querySelectorAll('.sop-row')].map(height),
			lines: new Set(columns.map((el) => el.getBoundingClientRect().top)).size,
			cards: cards.map(height),
			clipped: [board, ...columns, ...cards].some(
				(el) => el.scrollWidth > el.clientWidth + 1,
			),
		};
	});
}

for (const mode of ['Classic', 'Gutenberg']) {
	test(
		mode + ' keeps seven widgets in four compact rows, including in Live Editor',
		{ skip, timeout: 55000 },
		async (t) => {
			const page = await session(t, {
				viewport: { width: 1440, height: 990 },
				reducedMotion: 'reduce',
			});
			const block = mode === 'Gutenberg';
			const board = block ? await gutenberg(page) : await draft(page);
			if (block) {
				await insert(page, { panelsData: sample() });
				await board.waitFor();
				if (await board.locator('.sop-preview-edit').count())
					await board.locator('.sop-preview-edit').click();
			} else {
				await page.evaluate((data) => window.soPanelsBuilderView.setData(data), sample());
			}
			await board.locator('.sop-card').nth(6).waitFor();
			const metrics = await geometry(board);
			assert.equal(metrics.lines, 4);
			assert.equal(metrics.cards.length, 7);
			assert.equal(metrics.clipped, false);
			assert.ok(metrics.tools <= 44 && metrics.rows.every((h) => h <= 114));
			assert.ok(metrics.cards.every((h) => h <= 52));
			const card = board.locator('.sop-card').nth(1);
			await card.locator('.sop-card-main').hover();
			const more = card.locator('.sop-actions-menu');
			assert.equal(await more.evaluate((el) => getComputedStyle(el).opacity), '1');
			await page.mouse.move(3, 72);
			await more.locator('button').focus();
			assert.equal(await more.evaluate((el) => getComputedStyle(el).opacity), '1');
			assert.deepEqual(
				await geometry(board),
				metrics,
				'Revealing the tools must not move the rows',
			);

			await control(board, 'Live editor').click();
			const modal = dialog(page);
			const live = modal.locator('.sop-live-editor');
			await live.locator('.sop-card').nth(6).waitFor();
			assert.equal(
				await page.getByRole('dialog', { name: 'Live editor', exact: true }).count(),
				1,
			);
			await modal.frameLocator('iframe.sop-frame').locator('[data-so-edit="6"]').waitFor();
			const sidebar = await geometry(live);
			assert.equal(sidebar.lines, 4);
			assert.equal(sidebar.clipped, false);
			assert.ok(sidebar.tools <= 44 && sidebar.rows.every((h) => h <= 114));
			const preview = modal.locator('.sop-live-preview');
			const bounds = await preview.boundingBox();
			assert.equal(bounds.y, 0, 'A second WordPress header must not push down the preview');
			assert.ok(bounds.width >= 1079 && bounds.height >= 989, JSON.stringify(bounds));
			await control(modal, 'Toggle editing panel').click();
			await live.waitFor({ state: 'detached' });
			assert.ok((await preview.boundingBox()).width >= 1439);
			await control(modal, 'Close').click();
			await board.locator('.sop-card').nth(6).waitFor();
			assert.deepEqual(await geometry(board), metrics);
		},
	);
}

test(
	'On a touch phone, editing and preview controls remain accessible without hover',
	{ skip, timeout: 45000 },
	async (t) => {
		const page = await session(t, { viewport: { width: 390, height: 844 }, hasTouch: true });
		const board = await draft(page);
		await page.evaluate((data) => window.soPanelsBuilderView.setData(data), sample());
		await board.locator('.sop-card').nth(6).waitFor();
		const before = await layout(page);
		const inline = await geometry(board);
		assert.equal(inline.lines, 4, 'Keep all four rows together at phone width');
		assert.equal(inline.clipped, false);
		await control(board, 'Live editor').tap();
		const modal = dialog(page);
		const pane = modal.locator('.sop-live-editor');
		await modal.frameLocator('iframe.sop-frame').locator('[data-so-edit="6"]').waitFor();
		if (await page.evaluate(() => matchMedia('(pointer: coarse)').matches)) {
			assert.equal(await control(modal, 'Mobile').getAttribute('aria-pressed'), 'true');
			const controls = pane.locator(
				'.sop-card > .sop-handle, .sop-column-head, .sop-add-widget',
			);
			assert.ok(
				await controls.evaluateAll((nodes) =>
					nodes.every((el) => getComputedStyle(el).opacity === '1'),
				),
			);
		}
		await control(modal, 'Desktop').tap();
		await page.setViewportSize({ width: 320, height: 568 });
		await pane.locator('.sop-columns--wrapped').waitFor();
		assert.equal((await geometry(pane)).clipped, false);
		const region = await modal.locator('.sop-live-preview').boundingBox();
		assert.ok(region.height >= 280);
		await control(modal, 'Close').tap();
		await board.locator('.sop-card').nth(6).waitFor();
		await board.locator('.sop-columns--wrapped').first().waitFor();
		const narrow = await geometry(board);
		assert.ok(narrow.lines > inline.lines);
		assert.equal(narrow.clipped, false);
		assert.deepEqual(await layout(page), before);
	},
);
