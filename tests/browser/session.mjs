import assert from 'node:assert/strict';
import { after } from 'node:test';
import { engine } from './engine.mjs';

const { WP_BASE_URL, WP_USER, WP_PASSWORD, WP_ALLOW_WRITES } = process.env;
export const skip =
	WP_BASE_URL && WP_USER && WP_PASSWORD && WP_ALLOW_WRITES === '1'
		? false
		: 'Set WP_BASE_URL, WP_USER, WP_PASSWORD and WP_ALLOW_WRITES=1 on a disposable site.';
export const url = (path) => new URL(path, WP_BASE_URL.replace(/\/?$/, '/')).href;

// Start one browser per test file. Tests still get fresh contexts, logins,
// cookies, storage and request handlers. If the browser exits, start another.
let launched;
function browserForFile() {
	if (launched) return launched;
	const reset = () => {
		launched = undefined;
	};
	launched = engine.launch({ headless: true }).then(
		(browser) => {
			browser.once('disconnected', reset);
			return browser;
		},
		(error) => {
			reset();
			throw error;
		},
	);
	return launched;
}
after(async () => {
	const browser = await launched;
	await browser?.close();
});

export async function session(
	t,
	options = {},
	{ user, password } = { user: WP_USER, password: WP_PASSWORD },
) {
	const browser = await browserForFile();
	const context = await browser.newContext({
		viewport: { width: 1280, height: 900 },
		...options,
	});
	t.after(() => context.close());
	const failures = [];
	const origin = new URL(WP_BASE_URL).origin;
	await context.route('**/*', (route) => {
		const requested = new URL(route.request().url());
		return requested.origin === origin || !/^https?:$/.test(requested.protocol)
			? route.continue()
			: route.abort();
	});
	const page = await context.newPage();
	page.on('pageerror', (error) => failures.push(error.stack || error.message));
	await signIn(page, user, password);
	t.after(() => assert.deepEqual(failures, [], 'Uncaught browser errors'));
	return page;
}

/** Renew the local test account in the same browser without reloading an editor. */
export async function reauthenticate(page) {
	const login = await page.context().newPage();
	try {
		await signIn(login, WP_USER, WP_PASSWORD, true);
	} finally {
		await login.close();
	}
}

/** Exercise the ordinary Heartbeat transport after signing in again. Keep
 * the tokens inside the browser and report only whether they changed. */
export function refreshEditor(page, { postId, widget, automatic = false } = {}) {
	return page.evaluate(
		({ postId, widget, automatic }) => {
			const key = 'wp-refresh-post-nonces';
			const current = (id) => document.getElementById(id)?.value;
			const core = current('_wpnonce');
			const builder = current('_sopanels_nonce');
			const version = document.querySelector('[name="so_panels_document_version"]');
			const before = version?.value;
			const ajax = window.SiteOriginPanelsConfig?.[widget];
			const token = ajax?.nonce;
			return new Promise((resolve, reject) => {
				const timeout = setTimeout(
					() => reject(new Error('No editor nonce refresh')),
					10000,
				);
				wp.hooks.addAction(
					'heartbeat.tick',
					'siteorigin-panels/test-refresh',
					(data) => {
						if (postId && !data[key]) return;
						clearTimeout(timeout);
						wp.hooks.removeAction('heartbeat.tick', 'siteorigin-panels/test-refresh');
						resolve({
							expired: !!data.nonces_expired,
							...(postId && {
								core: !!core && core !== current('_wpnonce'),
								builder: !!builder && builder !== current('_sopanels_nonce'),
								sameVersion: !!version && before === version.value,
							}),
							...(widget && { widget: !!token && token !== ajax?.nonce }),
						});
					},
					100,
				);
				if (postId && !automatic) wp.heartbeat.enqueue(key, { post_id: String(postId) });
				wp.heartbeat.connectNow();
			});
		},
		{ postId, widget, automatic },
	);
}

async function signIn(page, user, password, renew = false) {
	// WordPress schedules login autofocus 200ms after rendering the form.
	// Let that settle before filling the fields on slower browser engines.
	// Custom login screens can opt out of autofocus.
	await page.goto(url(renew ? 'wp-login.php?reauth=1' : 'wp-login.php'), { waitUntil: 'load' });
	await page.locator('#user_login').evaluate((field) => {
		if (document.activeElement === field || !window.wp_attempt_focus) return;
		return new Promise((resolve) => {
			const timeout = setTimeout(done, 500);
			function done() {
				clearTimeout(timeout);
				field.removeEventListener('focus', done);
				resolve();
			}
			field.addEventListener('focus', done);
		});
	});
	await page.locator('#user_login').fill(user);
	await page.locator('#user_pass').fill(password);
	await Promise.all([
		page.waitForURL(/\/wp-admin\//, { waitUntil: 'domcontentloaded' }),
		page.locator('#wp-submit').evaluate((button) => button.form.requestSubmit(button)),
	]);
}
