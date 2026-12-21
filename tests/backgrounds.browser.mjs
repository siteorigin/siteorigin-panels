import { test } from 'node:test';
import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

const { WP_ROOT, WP_CLI_PATH, WP_USER, WP_ALLOW_WRITES, WP_BASE_URL, WP_TEST_LAZY_LOAD } =
	process.env;
const skip =
	WP_TEST_LAZY_LOAD === '1' &&
	WP_ALLOW_WRITES === '1' &&
	WP_ROOT &&
	WP_CLI_PATH &&
	WP_USER &&
	WP_BASE_URL
		? false
		: 'Enable the local Lazy Load fixture with WP_TEST_LAZY_LOAD=1.';
const cli = (...args) =>
	execFileSync(
		'php',
		['-d', 'memory_limit=512M', WP_CLI_PATH, '--path=' + WP_ROOT, '--user=' + WP_USER, ...args],
		{ encoding: 'utf8' },
	).trim();

test(
	'Lazy backgrounds appear with and without scripting and only once with overlays',
	{ skip, timeout: 60000 },
	async (t) => {
		const base = new URL(WP_BASE_URL);
		assert.ok(['127.0.0.1', '[::1]', 'localhost'].includes(base.hostname));
		assert.equal(cli('eval', 'echo site_url();'), base.origin);
		const fixture = JSON.parse(
			cli(
				'eval-file',
				fileURLToPath(new URL('./browser/backgrounds.php', import.meta.url)),
				randomUUID(),
			),
		);
		assert.ok(Number.isInteger(fixture.id) && fixture.id > 0);
		t.after(() => {
			cli('post', 'delete', String(fixture.id), '--force');
		});
		const browser = await chromium.launch();
		t.after(() => browser.close());
		for (const javaScriptEnabled of [true, false]) {
			const page = await browser.newPage({ javaScriptEnabled });
			const errors = [];
			page.on('pageerror', (error) => errors.push(error.message));
			await page.route('**/*', (route) =>
				new URL(route.request().url()).origin === base.origin
					? route.continue()
					: route.abort(),
			);
			const response = await page.goto(fixture.page, { waitUntil: 'load' });
			assert.equal(response.status(), 200);
			const rows = page.locator('#pl-' + fixture.id + ' .panel-row-style');
			assert.equal(await rows.count(), 3);
			const first = rows.nth(0);
			assert.equal(await first.getAttribute('data-bg'), fixture.image);
			await first.scrollIntoViewIfNeeded();
			await page.waitForFunction(
				(url) =>
					getComputedStyle(
						document.querySelector('.panel-row-style.rocket-lazyload'),
					).backgroundImage.includes(url),
				fixture.image,
				{ timeout: 10000 },
			);
			if (javaScriptEnabled)
				assert.ok((await first.getAttribute('style'))?.includes(fixture.image));
			const second = rows.nth(1);
			assert.equal(await second.getAttribute('data-bg'), null);
			assert.deepEqual(
				await second.evaluate((el) => [
					getComputedStyle(el).backgroundImage,
					getComputedStyle(el, '::before').opacity,
					getComputedStyle(el, '::before').backgroundImage,
				]),
				['none', '0.45', 'url("' + fixture.image + '")'],
			);
			assert.equal(await rows.nth(2).getAttribute('data-bg'), null);
			assert.ok(
				await rows
					.nth(2)
					.evaluate(
						(el, url) => getComputedStyle(el).backgroundImage.includes(url),
						fixture.image,
					),
			);
			assert.deepEqual(errors, []);
			await page.close();
		}
	},
);
