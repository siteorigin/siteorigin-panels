import assert from 'node:assert/strict';
import { engine } from './engine.mjs';
import { mountFixture } from './editor-cli.mjs';
import { url } from './session.mjs';

async function check(page, location, order, variant) {
	const key = [location, order, variant].join('-');
	await page.setExtraHTTPHeaders({ 'X-So-Footer-Test': key });
	const response = await page.goto(url('?so-footer-check=' + key), { waitUntil: 'load' });
	assert.equal(response.status(), 200, key);
	const repeated = variant === 'same' || variant === 'change';
	const rows = page.locator('#area .siteorigin-panels-stretch');
	assert.equal(await rows.count(), repeated ? 2 : 1, key);
	assert.equal(await page.locator('#siteorigin-panels-front-css').count(), 1, key);
	assert.equal(await page.locator('#siteorigin-panels-front-js').count(), 1, key);
	await page.waitForFunction(
		() => !document.querySelector('#area .siteorigin-panels-stretch:not([data-so-measured])'),
	);
	const result = await page.evaluate(() => {
		const rules = [...document.querySelectorAll('style[id^="siteorigin-panels-layouts-"]')];
		return {
			ids: rules.map((rule) => rule.id),
			head: rules.filter((rule) => document.head.contains(rule)).length,
			css: rules.map((rule) => rule.textContent).join('\n'),
			width: document.documentElement.clientWidth,
			overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
			rows: [...document.querySelectorAll('#area .siteorigin-panels-stretch')].map((row) => {
				const box = row.getBoundingClientRect();
				const cells = [...row.querySelectorAll('[data-so-cell]')].map(
					(el) => el.getBoundingClientRect().width,
				);
				return {
					color: getComputedStyle(row).backgroundColor,
					edges: [box.left, box.right],
					ratio: cells[0] / (cells[0] + cells[1]),
				};
			}),
		};
	});
	const trace = key + ' ' + JSON.stringify(result);
	const count = variant === 'change' ? 2 : 1;
	assert.equal(result.head, variant === 'block' && location !== 'footer' ? 1 : 0, trace);
	assert.equal(result.ids.length, count, trace);
	assert.equal(new Set(result.ids).size, count, trace);
	assert.equal(result.css.match(/\/\* Layout w?coast \*\//g)?.length, count, trace);
	assert.doesNotMatch(result.css, /dropped/, trace);
	assert.equal(result.overflow, 0, trace);
	for (const row of result.rows) {
		assert.equal(row.color, 'rgb(40, 172, 206)', trace);
		assert.ok(Math.abs(row.edges[0]) < 1, trace);
		assert.ok(Math.abs(row.edges[1] - result.width) < 1, trace);
		const ratio = variant === 'change' ? 0.65 : 0.35;
		assert.ok(Math.abs(row.ratio - ratio) < 0.002, trace);
	}
}

export async function checkFooter(t, location) {
	mountFixture(
		t,
		'so-panels-editor-footer-test.php',
		new URL('./editor-footer.php', import.meta.url),
	);
	const browser = await engine.launch();
	t.after(() => browser.close());
	// Keep the visitor anonymous. No test content is saved.
	const page = await browser.newPage({ viewport: { width: 1280, height: 850 } });
	const origin = new URL(url('')).origin;
	await page.route('**/*', (route) =>
		new URL(route.request().url()).origin === origin ? route.continue() : route.abort(),
	);
	for (const order of [10, 20, 100, 'max']) {
		await check(page, location, order, 'block');
		await check(page, location, order, 'widget');
	}
	await check(page, location, 10, 'same');
	await check(page, location, 10, 'change');
	await check(page, location, 'max', 'discard');
}
