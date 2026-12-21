import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { existsSync, mkdirSync, readlinkSync, rmdirSync, symlinkSync, unlinkSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const { WP_CLI_PATH, WP_ROOT, WP_BASE_URL, WP_USER } = process.env;

export function cli(...args) {
	return execFileSync(
		'php',
		['-d', 'memory_limit=512M', WP_CLI_PATH, '--path=' + WP_ROOT, '--user=' + WP_USER, ...args],
		{ encoding: 'utf8' },
	).trim();
}

/** Administrative fixture changes must affect exactly the browser's own
 * disposable, loopback install. Check both the URL and the real WP environment. */
export function localSite(extra) {
	assert.ok(WP_CLI_PATH && WP_ROOT, 'Set WP_CLI_PATH and WP_ROOT on a disposable WordPress site');
	assert.ok(['localhost', '127.0.0.1', '[::1]'].includes(new URL(WP_BASE_URL).hostname));
	const site = JSON.parse(
		cli(
			'eval',
			`echo wp_json_encode( [
			'url' => untrailingslashit( site_url() ),
			'environment' => wp_get_environment_type(),
			'multisite' => is_multisite(),
			'theme' => wp_is_block_theme(),
			'admin' => current_user_can( 'manage_options' ),
			${extra}
		] );`,
		),
	);
	assert.equal(site.url, WP_BASE_URL.replace(/\/$/, ''));
	assert.equal(site.environment, 'local');
	assert.equal(site.multisite, false);
	assert.equal(site.admin, true);
	return site;
}

export function classicSite(extra) {
	const site = localSite(extra);
	assert.equal(site.theme, false, 'Use a classic theme');
	return site;
}

/** Mount one fixture only on the verified local install. Do not replace a
 * prior fixture or remove a file if the target has changed since setup. */
export function mountFixture(t, name, url) {
	const { dir } = localSite("'dir' => WPMU_PLUGIN_DIR,");
	const source = fileURLToPath(url);
	const target = join(dir, name);
	const exists = existsSync(dir);
	if (!exists) mkdirSync(dir);
	symlinkSync(source, target);
	let active = true;
	function remove() {
		if (!active) return;
		assert.equal(readlinkSync(target), source);
		unlinkSync(target);
		active = false;
		if (!exists) rmdirSync(dir);
	}
	t.after(remove);
	return remove;
}
