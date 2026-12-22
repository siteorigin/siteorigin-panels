import assert from 'node:assert/strict';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { cli } from './browser/editor-cli.mjs';
import { engine } from './browser/engine.mjs';

const { WP_CLI_PATH, WP_ROOT, WP_USER } = process.env;
const skip =
	WP_CLI_PATH && WP_ROOT && WP_USER ? false : 'Provide a local WP-CLI site and administrator.';
const marker = 'siteorigin-panels-before-js';

async function checkRows(page, measured) {
	const state = await page.evaluate((token) => {
		const area = document.querySelector('aside').getBoundingClientRect();
		const root = document.documentElement;
		const rows = [
			...document.querySelectorAll('[data-so-widget-area] [data-stretch-type]'),
		].map((row) => {
			const rect = row.getBoundingClientRect();
			const link = row.querySelector('a');
			const text = link.getBoundingClientRect();
			return {
				measured: row.dataset.soMeasured === 'true',
				edges: [rect.left, rect.right],
				usable:
					text.left >= area.left &&
					text.right <= area.right &&
					link.contains(
						document.elementFromPoint(
							text.left + text.width / 2,
							text.top + text.height / 2,
						),
					),
				fill: getComputedStyle(row).borderImageSource,
			};
		});
		return {
			waiting: document.body.classList.contains(token),
			area: [area.left, area.right],
			width: root.clientWidth,
			overflow: root.scrollWidth - root.clientWidth,
			rows,
		};
	}, marker);
	assert.equal(state.waiting, !measured);
	assert.equal(state.overflow, 0);
	assert.equal(state.rows.length, 2);
	const target = measured ? [0, state.width] : state.area;
	for (const row of state.rows) {
		const trace = JSON.stringify(state);
		assert.equal(row.measured, measured, trace);
		assert.ok(row.usable, trace);
		assert.equal(row.fill, 'none', trace);
		assert.ok(
			row.edges.every((edge, index) => Math.abs(edge - target[index]) < 1),
			trace,
		);
	}
}

test(
	'Only active widget layouts receive the pending measurement class and remain readable while scripts wait',
	{ skip, timeout: 60000 },
	async (t) => {
		const fixture = JSON.parse(
			cli('eval-file', fileURLToPath(new URL('./browser/editor-area.php', import.meta.url))),
		);
		// Marker count, page-level class, cleanup priority, block option reads.
		assert.deepEqual(fixture.checks, {
			plain: [0, false, false, 0],
			inactive: [0, false, false, 0],
			orphaned: [0, false, false, 0],
			unrelated: [0, false, false, 1],
			legacyBase: [1, false, 99, 1],
			legacyId: [1, false, 99, 1],
			layoutBlock: [1, false, 99, 1],
			classic: [1, false, 99, 0],
		});
		assert.equal(fixture.active, true);
		assert.match(fixture.unused, /classList\.remove\("siteorigin-panels-before-js"\)/);
		assert.equal(fixture.cleanup, '', 'The footer leaves cleanup to the enqueued script');
		const browser = await engine.launch();
		t.after(() => browser.close());
		const url = 'http://127.0.0.1/widget-area/';
		const source = url + 'front.js';
		const html =
			'<!doctype html><style>body{margin:0;text-align:center}aside{width:68%;margin:auto}' +
			fixture.css +
			'</style>' +
			'<script defer src="' +
			source +
			'"></script><body class="' +
			fixture.classes +
			'"><aside>' +
			fixture.html +
			'</aside></body>';
		for (const enabled of [false, true]) {
			const page = await browser.newPage({ javaScriptEnabled: enabled });
			const errors = [];
			page.on('pageerror', (error) => errors.push(error.message));
			let release;
			const paused = new Promise((resume) => {
				release = resume;
			});
			await page.route('**/*', async (route) => {
				const href = route.request().url();
				if (href === url) return route.fulfill({ contentType: 'text/html', body: html });
				if (href !== source) return route.abort();
				await paused;
				return route.fulfill({
					contentType: 'application/javascript',
					body: fixture.script,
				});
			});
			try {
				const requested = enabled ? page.waitForRequest(source) : null;
				await page.goto(url, { waitUntil: 'commit' });
				await page.locator('aside').waitFor();
				await requested;
				for (const width of [1280, 320]) {
					await page.setViewportSize({ width, height: 810 });
					await checkRows(page, false);
				}
			} finally {
				release();
			}
			await page.waitForLoadState('load');
			if (enabled) {
				await page.waitForFunction(
					() => document.querySelectorAll('[data-so-measured]').length === 2,
				);
				await checkRows(page, true);
			}
			assert.deepEqual(errors, []);
			await page.close();
		}
	},
);
