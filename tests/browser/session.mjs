import assert from 'node:assert/strict';
import { chromium, firefox, webkit } from 'playwright';

const { WP_BASE_URL, WP_USER, WP_PASSWORD, WP_ALLOW_WRITES } = process.env;
export const skip =
	WP_BASE_URL && WP_USER && WP_PASSWORD && WP_ALLOW_WRITES === '1'
		? false
		: 'Set WP_BASE_URL, WP_USER, WP_PASSWORD and WP_ALLOW_WRITES=1 on a disposable site.';
export const url = (path) => new URL(path, WP_BASE_URL.replace(/\/?$/, '/')).href;

export async function session(t, options = {}) {
	const engine = [chromium, firefox, webkit].find(
		(candidate) => candidate.name() === (process.env.WP_BROWSER || 'chromium'),
	);
	assert.ok(engine, 'WP_BROWSER must be chromium, firefox or webkit');
	const browser = await engine.launch({ headless: true });
	t.after(() => browser.close());
	const page = await browser.newPage({ viewport: { width: 1280, height: 900 }, ...options });
	const failures = [];
	const origin = new URL(WP_BASE_URL).origin;
	await page.route('**/*', (route) => {
		const requested = new URL(route.request().url());
		return requested.origin === origin || !/^https?:$/.test(requested.protocol)
			? route.continue()
			: route.abort();
	});
	page.on('pageerror', (error) => failures.push(error.message));
	// Wait for WordPress to finish arranging the password and submit controls.
	// A late layout change in WebKit can move the button during a pointer click.
	await page.goto(url('wp-login.php'), { waitUntil: 'load' });
	await page.locator('#user_login').fill(WP_USER);
	await page.locator('#user_pass').fill(WP_PASSWORD);
	await Promise.all([
		page.waitForURL(/\/wp-admin\//, { waitUntil: 'domcontentloaded' }),
		page.locator('#user_pass').press('Enter'),
	]);
	t.after(() => assert.deepEqual(failures, [], 'Uncaught browser errors'));
	return page;
}
