import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';
import { engine } from './browser/engine.mjs';
import { PNG } from 'pngjs';

const { WP_CLI_PATH, WP_ROOT, WP_USER } = process.env;
const skip =
	WP_CLI_PATH && WP_ROOT && WP_USER
		? false
		: 'Requires the path to a local WordPress test site and WP-CLI.';
const relative = (name) => fileURLToPath(new URL(name, import.meta.url));

test(
	'Theme and measured containers preserve column edges across writing directions and breakpoints',
	{ skip, timeout: 75000 },
	async (t) => {
		const fixture = JSON.parse(
			execFileSync(
				'php',
				[
					'-d',
					'memory_limit=512M',
					WP_CLI_PATH,
					'--path=' + WP_ROOT,
					'--user=' + WP_USER,
					'eval-file',
					relative('containers.php'),
				],
				{ encoding: 'utf8', env: { ...process.env, SO_TEST_WIDTH: 'browser' } },
			),
		);
		const browser = await engine.launch();
		t.after(() => browser.close());
		await t.test(
			'Full rows keep the theme’s vertical padding until the author sets it',
			async () => {
				for (const enabled of [false, true]) {
					const page = await browser.newPage({ javaScriptEnabled: enabled });
					await page.route('**/*', (route) => route.abort());
					await page.setContent(
						'<!doctype html><style>body{margin:0 42px}.coast .panel-row-style.siteorigin-panels-stretch{margin-inline:-640px;padding:33px 640px 17px}' +
							readFileSync(relative('../assets/front.css'), 'utf8') +
							fixture.rules +
							'</style><body class="coast"><main>' +
							fixture.spacing +
							'</main></body>',
					);
					if (enabled) await page.addScriptTag({ path: relative('../assets/front.js') });
					for (const width of [1280, 390]) {
						await page.setViewportSize({ width, height: 950 });
						if (enabled)
							await page.waitForFunction(() =>
								document.querySelector('[data-so-measured]'),
							);
						const info = await page.evaluate(() => ({
							overflow: document.documentElement.scrollWidth - innerWidth,
							spaces: Array.from(
								document.querySelectorAll('.siteorigin-panels-stretch'),
								(row) => {
									const style = getComputedStyle(row);
									return [style.paddingTop, style.paddingBottom];
								},
							),
						}));
						assert.deepEqual(
							info,
							{
								overflow: 0,
								spaces: [
									['33px', '17px'],
									['18px', '0px'],
									width === 1280 ? ['9px', '15px'] : ['3px', '5px'],
								],
							},
							'width ' + width + ' scripting ' + enabled,
						);
					}
					await page.close();
				}
			},
		);
		await t.test(
			'Classic fills reach both edges with scripting off and no horizontal scroll',
			async () => {
				const page = await browser.newPage({ javaScriptEnabled: false });
				const tile = new PNG({ width: 7, height: 1 });
				for (let x = 0; x < tile.width; x++) tile.data.set([x * 30, 88, 67, 255], 4 * x);
				await page.route('**/*', (route) =>
					route.request().url().endsWith('/testing/coast.png')
						? route.fulfill({ contentType: 'image/png', body: PNG.sync.write(tile) })
						: route.abort(),
				);
				await page.setContent(
					'<!doctype html><style>body{margin:0;background:white;padding:14px 20% 0 32px}p{margin:0}' +
						readFileSync(relative('../assets/front.css'), 'utf8') +
						fixture.fills +
						'</style>' +
						fixture.painted +
						'<aside>' +
						fixture.widget +
						'</aside>',
				);
				assert.equal(
					await page.locator('body > .panel-layout .so-stretch-color').count(),
					2,
				);
				assert.equal(
					await page.locator('body > .panel-layout .so-stretch-image').count(),
					1,
				);
				for (const width of [1240, 780, 390, 320]) {
					await page.setViewportSize({ width, height: 800 });
					const state = await page.evaluate(() => ({
						scroll: document.documentElement.scrollWidth,
						crop: document.querySelector('.so-stretch-image').getBoundingClientRect()
							.left,
						photo: document.querySelector('.so-stretch-image').getBoundingClientRect()
							.top,
						column: document
							.querySelector('.so-stretch-image .panel-grid-cell')
							.getBoundingClientRect().left,
						sidebar: [
							...document.querySelectorAll(
								'aside .so-stretch-color, aside .so-stretch-image',
							),
						].map((row) => ({
							y: Math.round(row.getBoundingClientRect().top) + 2,
							left: row.getBoundingClientRect().left,
							right: row.getBoundingClientRect().right,
						})),
						rows: [
							...document.querySelectorAll('body > .panel-layout .so-stretch-color'),
						].map((row) => ({
							y: Math.round(row.getBoundingClientRect().top) + 2,
							left: row.querySelector('.panel-grid-cell').getBoundingClientRect()
								.left,
							right: row.getBoundingClientRect().right,
						})),
					}));
					assert.equal(state.scroll, width);
					assert.equal(state.crop, 32 - 1000);
					assert.equal(state.column, 32);
					const { data } = PNG.sync.read(await page.screenshot({ fullPage: true }));
					assert.equal(state.sidebar.length, 3);
					for (const row of state.sidebar) {
						assert.equal(row.left, 32);
						assert.equal(row.right, width * 0.8);
						for (const x of [2, width - 3]) {
							const pos = (row.y * width + x) * 4;
							assert.deepEqual([...data.subarray(pos, pos + 3)], [255, 255, 255]);
						}
					}
					// The tile phase must agree at both edges and near the text.
					for (const x of [1, 37, width - 3]) {
						const pos = ((Math.round(state.photo) + 2) * width + x) * 4;
						assert.deepEqual(
							[...data.subarray(pos, pos + 3)],
							[((x - state.crop) % 7) * 30, 88, 67],
						);
					}
					for (const [index, row] of state.rows.entries()) {
						assert.equal(row.left, 32);
						assert.equal(row.right, width * 0.8);
						const expected = index ? [228, 128, 102] : [223, 248, 250];
						// Side strips and the translucent center must be painted exactly once.
						for (const x of [2, 37, width - 3]) {
							const pos = (row.y * width + x) * 4;
							for (const [channel, value] of expected.entries())
								assert.ok(
									Math.abs(data[pos + channel] - value) <= 1,
									'Unexpected fill at ' + [width, index, x, channel],
								);
						}
					}
				}
				await page.close();
			},
		);
		for (const [name, rules] of [
			['theme', 'css'],
			['standard', 'sheet'],
		]) {
			const page = await browser.newPage();
			const errors = [];
			page.on('pageerror', (error) => errors.push(error.message));
			await page.route('**/*', (route) => route.abort());
			await page.setContent(
				'<!doctype html><style>body{margin:0}.site>.container{box-sizing:border-box;width:min(100%,960px);margin:0 auto;padding-inline:20px}</style><div class="site"><div class="container">' +
					fixture[name] +
					'</div></div>',
			);
			await page.addStyleTag({ path: relative('../assets/front.css') });
			await page.addStyleTag({ content: fixture[rules] });
			await page.addScriptTag({ path: relative('../assets/front.js') });
			for (const direction of ['ltr', 'rtl']) {
				await page.evaluate((dir) => {
					document.documentElement.dir = dir;
				}, direction);
				for (const width of [1440, 781, 780, 390, 320]) {
					await page.setViewportSize({ width, height: 950 });
					const info = await page.evaluate(async () => {
						await new Promise((resolve) =>
							requestAnimationFrame(() =>
								requestAnimationFrame(() => requestAnimationFrame(resolve)),
							),
						);
						const rect = (el) => {
							const { x, y, width } = el.getBoundingClientRect();
							return [x, y, width];
						};
						const rows = Array.from(document.querySelectorAll('.panel-grid'));
						return {
							cells: rows.map((row) =>
								Array.from(row.querySelectorAll('.panel-grid-cell'), rect),
							),
							bg: rect(
								document.querySelector('.panel-row-style[data-stretch-type=full]'),
							),
							scroll: document.documentElement.scrollWidth,
							measured: document.querySelectorAll('[data-so-measured]').length,
						};
					});
					const trace = [name, direction, width, JSON.stringify(info)].join(' ');
					const inset =
						(width - Math.min(width, 960)) / 2 + (name === 'standard' ? 20 : 0);
					const inner = width - 2 * inset;
					assert.equal(info.scroll, width, trace);
					assert.equal(info.measured, name === 'theme' ? 0 : 2, trace);
					const [[a, b], [full], [normal], [padded]] = info.cells;
					assert.equal(info.bg[0], 0, trace);
					assert.equal(info.bg[2], width, trace);
					assert.equal(full[0], 0, trace);
					assert.equal(full[2], width, trace);
					assert.equal(normal[0], inset, trace);
					assert.equal(normal[2], inner, trace);
					assert.equal(padded[2], inner - 24, trace);
					assert.equal(Math.min(a[0], b[0]), inset, trace);
					assert.equal(a[2], width <= 780 ? inner : (inner - 30) / 2, trace);
					assert.equal(b[2], a[2], trace);
					assert.equal(a[1] === b[1], width > 780, trace);
					if (width > 780) assert.equal(a[0] < b[0], direction === 'ltr', trace);
				}
			}
			assert.deepEqual(errors, []);
			await page.close();
		}
	},
);
