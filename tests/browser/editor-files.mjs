import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readFile } from 'node:fs/promises';
import { session, skip } from './session.mjs';
import {
	apply,
	classic,
	control,
	dialog,
	draft,
	focused,
	form,
	getBlocks,
	gutenberg,
	insert,
	layout,
	menu,
	open,
	saveBlock,
	saveClassic,
} from './editor-page.mjs';

const route = /siteorigin-panels(?:%2f|\/)v3(?:%2f|\/)library(?:%2f|\/)import\b/i;
const maps = { fr: {}, en: { 0: 'Coast' }, ar: [] };

// PHP retained the insertion order in these numbered maps. JSON.parse
// moves index 0 ahead of index 1 regardless of its position in the file.
function earlierFile() {
	const first = {
		title: 'Phare',
		text: 'The way to the lighthouse',
		languages: maps,
		panels_info: { grid: 0, cell: 0, class: 'WP_Widget_Text' },
	};
	const second = {
		title: 'Harbour',
		settings: {
			_sow_form_id: 'other-site',
			_sow_form_timestamp: 55,
			so_field_container_state: 'open',
			value: 'Route\\North',
			code: '007',
		},
		info: { grid: 0, cell: 1, class: 'Missing_Chart' },
	};
	const entries = (a, b) => '{"1":' + JSON.stringify(a) + ',"0":' + JSON.stringify(b) + '}';
	const value =
		'{"grids":[{"cells":2,"label":"Sentier","style":"river"}],' +
		'"grid_cells":' +
		entries({ grid: 0, weight: 0.7 }, { grid: 0, weight: 0.3 }) +
		',' +
		'"widgets":' +
		entries(first, second) +
		',' +
		'"name":"Côte","extension":' +
		JSON.stringify({ blank: false, map: maps }) +
		'}';
	return JSON.stringify(value);
}

const payload = (source) => ({
	name: 'route.json',
	mimeType: 'application/json',
	buffer: Buffer.from(source),
});
const selectFile = (modal, source) =>
	modal.locator('input[type=file]').setInputFiles(payload(source));

async function chooseFile(page, modal, source) {
	const [picker] = await Promise.all([
		page.waitForEvent('filechooser'),
		control(modal, 'Choose file').press('Enter'),
	]);
	await picker.setFiles(payload(source));
}

test(
	'An oversized export keeps the entire layout and explains the import limit',
	{ skip, timeout: 50000 },
	async (t) => {
		const page = await session(t);
		await draft(page);
		const limit = 16 * 1024 * 1024;
		// A standalone field keeps the large payload out of post autosaves
		// and the network. Only the download gets the full layout.
		await page.evaluate((limit) => {
			const root = document.createElement('div');
			root.id = 'export-sample';
			document.getElementById('wpbody-content').append(root);
			window.SiteOriginPanels.mount(root, {
				value: {
					grids: [{ cells: 1 }],
					grid_cells: [{ grid: 0, weight: 1 }],
					widgets: [],
					notes: 'x'.repeat(limit) + 'End',
				},
			});
		}, limit);
		const board = page.locator('#export-sample');
		const [download] = await Promise.all([
			page.waitForEvent('download'),
			menu(board, 'More layout actions', 'Export layout'),
		]);
		const warning = board.getByText(/file exceeds the 16 MiB import limit/);
		await warning.waitFor();
		const data = JSON.parse(await readFile(await download.path(), 'utf8'));
		assert.equal(data.notes.length, limit + 3);
		assert.ok(data.notes.endsWith('End'));
		await control(board, 'Dismiss').click();
		await warning.waitFor({ state: 'hidden' });
		assert.ok(await control(board, 'Undo').isDisabled());
	},
);

for (const block of [false, true])
	test(
		(block ? 'Gutenberg' : 'Classic') +
			' imports a double-encoded earlier layout after WordPress review and preserves source order',
		{ skip, timeout: 68000 },
		async (t) => {
			const page = await session(t);
			const board = block ? await gutenberg(page) : await draft(page);
			if (block) await insert(page);
			const read = async () =>
				block ? (await getBlocks(page))[0].attributes.panelsData : layout(page);
			const currentId = async () =>
				block
					? page.evaluate(() => wp.data.select('core/editor').getCurrentPostId())
					: Number(await page.locator('#post_ID').inputValue());
			const before = await read();
			const id = await currentId();
			const offered = [];
			page.on('request', (req) => {
				if (route.test(req.url())) offered.push(req.postDataJSON());
			});
			const modal = dialog(page);
			await menu(board, 'More layout actions', 'Layouts and import');
			await control(modal, 'Import file').click();
			const source = earlierFile();
			await chooseFile(page, modal, source);
			await modal.getByText('1 row · 2 widgets', { exact: true }).waitFor();
			const back = control(modal, 'Choose another');
			await focused(back);
			assert.equal(
				await back.evaluate(
					(node) =>
						node.ownerDocument.getElementById(node.getAttribute('aria-describedby'))
							?.textContent,
				),
				'1 row · 2 widgets',
			);
			await modal
				.frameLocator('iframe.sop-frame')
				.getByText('Phare', { exact: true })
				.waitFor();
			assert.deepEqual(offered, [{ postId: id, source }]);
			assert.deepEqual(await read(), before, 'A preview must not edit the page');
			if (!block) assert.equal(await form(page).isDisabled(), true);
			await apply(page);
			await board.locator('.sop-card-main').first().waitFor();
			const check = (doc) => {
				assert.equal(doc.name, 'Côte');
				assert.equal(doc.extension.blank, false);
				assert.equal(doc.grids[0].label, 'Sentier');
				assert.deepEqual(
					doc.grid_cells.map((c) => c.weight),
					[0.7, 0.3],
				);
				assert.deepEqual(
					doc.widgets.map((w) => w.title),
					['Phare', 'Harbour'],
				);
				assert.deepEqual(doc.widgets[1].settings, {
					so_field_container_state: 'closed',
					value: 'Route\\North',
					code: '007',
				});
				assert.equal(doc.widgets[1].panels_info.class, 'Missing_Chart');
			};
			const received = await read();
			check(received);
			assert.deepEqual(received.extension.map, maps);
			assert.deepEqual(received.widgets[0].languages, maps);
			assert.deepEqual(received.grids[0].style, ['river']);
			await control(board, 'Undo').click();
			await control(board, 'One column').waitFor();
			await control(board, 'Redo').click();
			assert.deepEqual(await read(), received);
			if (block) {
				assert.equal(await saveBlock(page), id);
				await (await gutenberg(page, id)).waitFor();
			} else {
				assert.equal(await saveClassic(page), id);
				await open(page, 'post.php?post=' + id + '&action=edit&siteorigin_panels=1');
				await classic(page).waitFor();
			}
			const saved = await read();
			check(saved);
			assert.deepEqual(saved.extension.map, maps);
			assert.deepEqual(saved.widgets[0].languages, maps);
		},
	);

test(
	'Refused and superseded file reviews leave the current layout and library intact',
	{ skip, timeout: 55000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await control(board, 'One column').click();
		const original = await layout(page);
		const modal = dialog(page);
		await control(board, 'Layouts').click();
		await control(modal, 'Import file').click();
		await page.evaluate(() => {
			window.reviewCalls = [];
			wp.apiFetch.use((options, next) => {
				if (!options.path?.endsWith('/library/import')) return next(options);
				window.reviewCalls.push('start');
				if (window.reviewCalls.length === 1)
					return Promise.reject({ message: 'Imports declined.', data: { status: 403 } });
				return new Promise((resolve) => {
					window.completeReview = resolve;
					options.signal.addEventListener('abort', () =>
						window.reviewCalls.push('cancel'),
					);
				});
			});
		});
		await selectFile(
			modal,
			JSON.stringify({
				grids: [{ cells: 1 }],
				grid_cells: [{ grid: 0 }],
				widgets: { 9: {} },
			}),
		);
		await modal
			.getByRole('alert')
			.filter({ hasText: /not a complete Page Builder layout/ })
			.waitFor();
		assert.deepEqual(await page.evaluate(() => window.reviewCalls), []);
		await chooseFile(page, modal, earlierFile());
		await modal.getByText(/403.*Imports declined/).waitFor();
		await focused(control(modal, 'Choose file'));
		assert.equal(await control(modal, 'Insert').count(), 0);
		assert.deepEqual(await layout(page), original);
		await selectFile(modal, earlierFile());
		await page.waitForFunction(() => !!window.completeReview);
		await control(modal, 'Library').click();
		await page.waitForFunction(() => window.reviewCalls.includes('cancel'));
		await page.evaluate((data) => window.completeReview({ panelsData: data }), original);
		await control(modal, 'Import file').click();
		await control(modal, 'Choose file').waitFor();
		assert.equal(await control(modal, 'Replace').count(), 0);
		await control(modal, 'Cancel').click();
		assert.deepEqual(await layout(page), original);
	},
);
