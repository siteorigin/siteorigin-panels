import assert from 'node:assert/strict';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { cli } from './browser/editor-cli.mjs';
import { engine } from './browser/engine.mjs';

const { WP_CLI_PATH, WP_ROOT, WP_USER } = process.env;
const skip =
	WP_CLI_PATH && WP_ROOT && WP_USER ? false : 'Provide a local WP-CLI site and administrator.';

async function check(page, label) {
	const state = await page.evaluate(async () => {
		// A tab can reveal a previously hidden row by changing only its
		// parent's display. Give the ResizeObserver and the next paint a turn.
		for (let i = 0; i < 4; i++) await new Promise(requestAnimationFrame);
		const viewport = document.documentElement.clientWidth;
		const samples = Array.from(document.querySelectorAll('article:not([hidden])'), (sample) => {
			const container = sample.closest('#local-width, .stories > .story');
			const target = container?.getBoundingClientRect() || { left: 0, right: viewport };
			const rows = Array.from(sample.querySelectorAll('[data-stretch-type]'), (row) => {
				const source = row.parentElement.getBoundingClientRect();
				const bounds = row.getBoundingClientRect();
				const cell = row.querySelector('.panel-grid-cell').getBoundingClientRect();
				const inner = row.dataset.stretchType === 'full' ? source : target;
				return {
					measured: row.dataset.soMeasured,
					edges: [bounds.left - target.left, bounds.right - target.right],
					content: [cell.left - inner.left, cell.right - inner.right],
				};
			});
			return {
				id: sample.id,
				rows,
				body: sample.textContent.trim(),
				classic: sample.querySelectorAll('.panel-layout[data-so-layout]').length,
				floats: sample.querySelectorAll('.panel-legacy-grid').length,
			};
		});
		return { viewport, scroll: document.documentElement.scrollWidth, samples };
	});
	for (const { id, rows, body, classic, floats } of state.samples) {
		const trace = label + ' ' + id + ' ' + JSON.stringify(rows);
		assert.equal(classic, id.startsWith('classic') ? 3 : 0, trace);
		assert.equal(floats, id.includes('float') ? 3 : 0, trace);
		assert.equal(body, 'Inlet', trace);
		assert.equal(rows.length, id.endsWith('-plain') ? 2 : 3, trace);
		for (const row of rows) {
			assert.equal(row.measured, 'true', trace);
			for (const delta of [...row.edges, ...row.content])
				assert.ok(Math.abs(delta) < 1, trace);
		}
	}
	assert.equal(state.scroll, state.viewport, label);
	return state.samples.length;
}

test(
	'Nested stretched rows fit their container in Classic and Layout block output, including hidden tabs',
	{ skip, timeout: 60000 },
	async (t) => {
		const file = fileURLToPath(new URL('./browser/editor-stretch.php', import.meta.url));
		const { html, css, script } = JSON.parse(cli('eval-file', file));
		const browser = await engine.launch();
		t.after(() => browser.close());
		const page = await browser.newPage({ viewport: { width: 1280, height: 820 } });
		const errors = [];
		page.on('pageerror', (e) => errors.push(e.message));
		await page.route('**/*', (route) => route.abort());
		await page.setContent(
			'<!doctype html><style>body{margin:0}article{width:72%;margin:auto}' +
				'#local-width{margin:0 7% 0 11%}.panel-layout .panel-layout{width:calc(100% - 48px);margin-inline:auto}' +
				css +
				'</style><body class="siteorigin-panels-before-js">' +
				html +
				'<script>' +
				script +
				'</script>' +
				`<script>
				function sample() {
					return [
						document.body.classList.contains('siteorigin-panels-before-js'),
						document.querySelectorAll('article:not([hidden]) [data-so-measured]').length,
						document.documentElement.scrollWidth - document.documentElement.clientWidth,
						typeof window.panelsStyles,
					];
				}
				window.early = [document.readyState, ...sample()];
				document.addEventListener('DOMContentLoaded', () => {
					window.beforeFrame = sample();
					requestAnimationFrame(() => { window.firstFrame = sample(); });
				});
				</script>`,
		);
		const pending = [true, 0, 0, 'undefined'];
		assert.deepEqual(await page.evaluate(() => window.early), ['loading', ...pending]);
		assert.deepEqual(await page.evaluate(() => window.beforeFrame), pending);
		assert.equal(await check(page, 'initial'), 12);
		assert.deepEqual(await page.evaluate(() => window.firstFrame), [false, 32, 0, 'undefined']);
		await page.evaluate(() => {
			// Simulate a caching plugin releasing inline settings after DOM ready.
			window.panelsStyles = { fullContainer: 'body', stretchRows: true };
			document.querySelectorAll('article[hidden]').forEach((el) => (el.hidden = false));
		});
		assert.equal(await check(page, 'revealed'), 16);
		for (const dir of ['ltr', 'rtl']) {
			await page.evaluate((value) => (document.documentElement.dir = value), dir);
			for (const width of [390, 1280]) {
				await page.setViewportSize({ width, height: 820 });
				assert.equal(await check(page, dir + ' ' + width), 16);
			}
		}
		// A theme can repeat its width selector once per post in an archive.
		// Each post owns its own rows, including rows in a nested Layout Builder.
		await page.evaluate(() => {
			const stories = document.createElement('main');
			stories.className = 'stories';
			stories.style.cssText = 'display:grid;grid-template-columns:42% 53%;gap:5%;margin:0 4%';
			document.body.append(stories);
			for (const sample of document.querySelectorAll('body > article')) {
				const holder = document.createElement('section');
				holder.className = 'story';
				holder.style.minWidth = '0';
				stories.append(holder);
				holder.append(sample);
				for (const row of sample.querySelectorAll('[data-stretch-type]'))
					row.dataset.soContainer = '.stories > .story, .story > article';
			}
			document.dispatchEvent(new Event('siteorigin-panels-reflow'));
		});
		for (const dir of ['ltr', 'rtl']) {
			await page.evaluate((value) => (document.documentElement.dir = value), dir);
			for (const width of [780, 1280]) {
				await page.setViewportSize({ width, height: 820 });
				assert.equal(await check(page, 'repeated ' + dir + ' ' + width), 16);
			}
		}
		await page.evaluate(() => {
			// An infinite scroll or filter can replace the theme wrappers. Do not
			// reuse a detached match. Invalid and missing selectors use the body.
			let i = 0;
			for (const sample of document.querySelectorAll('.stories article')) {
				document.body.append(sample);
				const selector = ['.stories > .story', '.missing', 'section['][i++ % 3];
				for (const row of sample.querySelectorAll('[data-stretch-type]'))
					row.dataset.soContainer = selector;
			}
			document.dispatchEvent(new Event('sowb:refresh'));
		});
		assert.equal(await check(page, 'detached'), 16);
		assert.deepEqual(errors, []);
	},
);
