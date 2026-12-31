/** Exercise a packaged plugin, never the local checkout or an existing site. */
import assert from 'node:assert/strict';
import { randomBytes } from 'node:crypto';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import {
	closeSync,
	copyFileSync,
	cpSync,
	existsSync,
	mkdirSync,
	mkdtempSync,
	openSync,
	readFileSync,
	readdirSync,
	rmSync,
	writeFileSync,
} from 'node:fs';
import { createServer } from 'node:net';
import { dirname, join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';
import { unzipSync } from 'fflate';
import { auditHooks } from './ci/hooks.mjs';
import { checkSnapshot } from './ci/snapshot.mjs';

const plugins = {
	panels: 'siteorigin-panels',
	widgets: 'so-widgets-bundle',
	premium: 'siteorigin-premium',
};
const profiles = {
	standalone: [],
	widgets: ['widgets'],
	premium: ['premium'],
	both: ['widgets', 'premium'],
};

function expand(zip, parent, slug) {
	const files = unzipSync(readFileSync(zip));
	assert.ok(Object.keys(files).length, 'Empty archive ' + zip);
	for (const [name, bytes] of Object.entries(files)) {
		const path = name.replace(/\/$/, '').split('/');
		assert.ok(
			path[0] === slug &&
				path.every((p) => p && !['.', '..'].includes(p) && !/[\\:\0]/.test(p)),
			'Unexpected path in ' + zip,
		);
		if (name.endsWith('/')) continue;
		const location = join(parent, ...path);
		mkdirSync(dirname(location), { recursive: true });
		writeFileSync(location, bytes, { flag: 'wx' });
	}
}

async function loopback() {
	const probe = createServer();
	probe.listen(0, '127.0.0.1');
	await once(probe, 'listening');
	const { port } = probe.address();
	await new Promise((resolve, reject) => probe.close((err) => (err ? reject(err) : resolve())));
	return '127.0.0.1:' + port;
}

async function httpTests(
	{ work, run, values, env },
	{ site, origin, cli, extra, password, widgets, browser, mcp, wp, release },
) {
	const log = openSync(join(dirname(site), 'http.log'), 'wx');
	const php = spawn(
		'php',
		['-d', 'memory_limit=512M', '-S', new URL(origin).host, join(work, 'tools/ci/router.php')],
		{
			cwd: site,
			env: { ...env, ...extra },
			stdio: ['ignore', log, log],
		},
	);
	closeSync(log);
	const done = once(php, 'close');
	try {
		let ready = false;
		for (let i = 0; i < 60 && php.exitCode === null; i++) {
			await delay(100);
			const check = await fetch(origin + '/wp-login.php', {
				redirect: 'manual',
				signal: AbortSignal.timeout(5000),
			}).catch(() => null);
			if (check?.ok && (await check.text()).includes('name="log"')) {
				ready = true;
				break;
			}
		}
		assert.ok(
			ready && php.exitCode === null,
			'Unable to start the disposable WordPress server.',
		);
		if (browser) {
			// The previous bundle uses synchronous PHP forms. Ask the actual
			// plugin about its version, since release ZIPs can be renamed.
			const forms = widgets
				? wp([
						'eval',
						"echo version_compare( SOW_BUNDLE_VERSION, '2.0.0-dev', '>=' ) ? 'modern' : 'classic';",
					]).trim()
				: 'absent';
			assert.match(forms, /^(modern|classic|absent)$/);
			const asyncForms = forms === 'modern';
			const [major, minor] = release.split('.').map(Number);
			run(
				process.execPath,
				[
					'--test',
					'--test-concurrency=1',
					'tests/requests.browser.mjs',
					'tests/copy-review.browser.mjs',
					'tests/editor.browser.mjs',
					'tests/editor-surfaces.browser.mjs',
					...(asyncForms ? ['tests/browser/editor-bundle-flush.mjs'] : []),
					'tests/post-list.browser.mjs',
					'tests/preferences.browser.mjs',
					'tests/css-preview.browser.mjs',
					'tests/containers.browser.mjs',
					'tests/editor-area.browser.mjs',
					'tests/editor-stretch.browser.mjs',
					'tests/embeds.browser.mjs',
					'tests/grid.browser.mjs',
					'tests/parallax.browser.mjs',
					'tests/widget-sizing.browser.mjs',
					...(widgets ? ['tests/portability.browser.mjs'] : []),
				],
				{
					extra: {
						...extra,
						WP_BASE_URL: origin,
						WP_USER: 'builder',
						WP_PASSWORD: password,
						WP_ALLOW_WRITES: '1',
						// Old PHP maps can look like sparse arrays or reorder in
						// JavaScript. Exercise editing and reloading the real ZIP.
						WP_TEST_EDITOR_ORDER: '1',
						WP_TEST_BUNDLE_FLUSH: asyncForms ? '1' : '0',
						WP_TEST_STARTER_PATTERNS:
							major > 7 || (major === 7 && minor >= 2) ? '1' : '0',
						WP_TOGGLE_PLUGINS: widgets ? '1' : '0',
						WP_CLI_PATH: cli,
						WP_ROOT: site,
						WP_BROWSER: values.browser,
					},
				},
			);
		}
		if (mcp) {
			const { checkAdapter } = await import('./ci/mcp.mjs');
			const content = join(site, 'wp-content');
			expand(values.mcp, join(content, 'plugins'), 'mcp-adapter');
			copyFileSync(join(work, 'tools/ci/review.php'), join(content, 'mu-plugins/review.php'));
			wp(['--context=cli', '--user=builder', 'plugin', 'activate', 'mcp-adapter']);
			wp(['plugin', 'is-active', 'mcp-adapter']);
			await checkAdapter({ origin, site, password, wp, work });
		}
	} finally {
		php.kill();
		await done;
	}
}

export function logProblems(contents) {
	const folders = [...Object.values(plugins), 'mcp-adapter'].map(
		(slug) => '/plugins/' + slug + '/',
	);
	folders.push('/mu-plugins/review.php');
	return contents.split(/\r?\n/).filter((line) => {
		if (/(?:Fatal error|Parse error|Uncaught |WordPress database error)/i.test(line))
			return true;
		if (!/(?:Warning|Notice|Deprecated)/i.test(line)) return false;
		const path = line.replaceAll('\\', '/');
		// PHP reports eval-file warnings against the WP-CLI runner, outside
		// the plugin directories, including for a successful assertion run.
		if (/\/EvalFile_Command\.php\(\d+\)\s*:\s*eval\(\)'d code on line \d+/i.test(path))
			return true;
		return folders.some((folder) => path.includes(folder));
	});
}

function checkDebugLog(root) {
	const file = join(root, 'debug.log');
	if (!existsSync(file)) return;
	const problems = logProblems(readFileSync(file, 'utf8'));
	assert.equal(problems.length, 0, problems.slice(0, 6).join('\n'));
}

/** Catch a renamed or stale release archive before counting it toward coverage. */
export function coreVersion(source, name) {
	const match = /^\s*\$wp_version\s*=\s*['"](\d+)\.(\d+)([^'"]*)['"]\s*;/m.exec(source);
	assert.ok(match, 'Missing WordPress version in ' + name + '.zip');
	const [, major, minor, patch] = match;
	const version = major + '.' + minor + patch;
	if (name !== 'wordpress')
		assert.equal('wp' + major + minor, name, name + '.zip contains WordPress ' + version);
	return version;
}

async function exercise(ctx, { binary, cli, core, driver, profile, browser, mcp, name, hooks }) {
	const { work, values, temporary, zip, run } = ctx;
	const folder = mkdtempSync(join(temporary, 'install-'));
	try {
		expand(core, folder, 'wordpress');
		const site = join(folder, 'wordpress');
		const release = coreVersion(
			readFileSync(join(site, 'wp-includes/version.php'), 'utf8'),
			name,
		);
		if (mcp) {
			const [major, minor] = release.split('.').map((part) => Number.parseInt(part, 10));
			assert.ok(
				major > 6 || (major === 6 && minor >= 9),
				'MCP requires WordPress 6.9 or later.',
			);
		}
		console.log('Installed WordPress source ' + release + ' for ' + profile + '.');
		const content = join(site, 'wp-content');
		const extensions = join(content, 'plugins');
		assert.ok(
			!existsSync(join(site, 'wp-config.php')) && !existsSync(join(content, 'database')),
			'Use an unconfigured WordPress release.',
		);
		expand(driver, extensions, 'sqlite-database-integration');
		copyFileSync(
			join(extensions, 'sqlite-database-integration/db.copy'),
			join(content, 'db.php'),
		);
		mkdirSync(join(content, 'mu-plugins'), { recursive: true });
		copyFileSync(join(work, 'tools/ci/offline.php'), join(content, 'mu-plugins/offline.php'));
		copyFileSync(join(work, 'tools/ci/wp-config.php'), join(site, 'wp-config.php'));
		const hosts = ['panels', ...profiles[profile]];
		for (const host of hosts)
			expand(host === 'panels' ? zip : values[host], extensions, plugins[host]);
		const origin = 'http://' + (await loopback());
		const password = randomBytes(24).toString('hex');
		// PHP presets and templates are restricted to installed extensions and themes.
		// Exercise that boundary with a separate extension outside the Page Builder ZIP.
		const fixtures = join(extensions, 'page-builder-test-extension');
		cpSync(join(work, 'tests/fixtures'), fixtures, { recursive: true });
		const extra = {
			SITEORIGIN_CI_MANAGED: core.endsWith('wordpress.zip') ? '0' : '1',
			SITEORIGIN_TEST_FIXTURES: fixtures,
		};
		for (const type of ['AUTH', 'SECURE_AUTH', 'LOGGED_IN', 'NONCE']) {
			for (const part of ['KEY', 'SALT'])
				extra['SITEORIGIN_CI_' + type + '_' + part] = randomBytes(48).toString('hex');
		}
		const wp = (args, input) =>
			run(
				binary,
				[
					'-d',
					'memory_limit=512M',
					cli,
					'--path=' + site,
					'--skip-packages',
					'--no-color',
					...args,
				],
				{ cwd: site, extra, capture: true, input },
			);
		wp(
			[
				'core',
				'install',
				'--url=' + origin,
				'--title=Page Builder CI',
				'--admin_user=builder',
				'--admin_email=builder@example.invalid',
				'--skip-email',
				'--prompt=admin_password',
			],
			password + '\n',
		);
		wp(['rewrite', 'structure', '/%postname%/']);
		wp([
			'--context=cli',
			'--user=builder',
			'plugin',
			'activate',
			...hosts.map((key) => plugins[key]),
		]);
		for (const host of hosts) wp(['plugin', 'is-active', plugins[host]]);
		const files = readdirSync(join(work, 'tests'))
			.filter(
				(file) =>
					file.endsWith('.php') &&
					![
						'layout.php',
						'css.php',
						'multisite.php',
						'polylang.php',
						'shop.php',
					].includes(file),
			)
			.sort();
		files.push('installer/wordpress.php');
		let count = 0;
		for (const name of files) {
			const command = ['eval-file', join(work, 'tests', name), '--user=builder'];
			if (name.startsWith('installer/')) command.push('--context=admin');
			let output;
			try {
				output = wp(command);
			} catch (err) {
				console.error('Failed ' + name);
				throw err;
			}
			const problems = logProblems(output);
			assert.equal(problems.length, 0, name + '\n' + problems.slice(0, 6).join('\n'));
			if (name === 'abilities.php' && output.includes('does not include the Abilities API')) {
				console.log(
					'Skipped abilities.php because this WordPress release lacks the Abilities API.',
				);
				continue;
			}
			assert.match(
				output,
				/^Success:/m,
				name + ' did not report success.\n' + output.slice(-700),
			);
			++count;
		}
		console.log(count + ' WordPress scripts passed for ' + profile + '.');
		checkDebugLog(folder);
		if (browser) {
			// A real local attachment exercises image loading and both motion engines.
			wp([
				'--user=builder',
				'media',
				'import',
				join(site, 'wp-includes/images/media/default.png'),
				'--porcelain',
			]);
		}
		if (browser || mcp) {
			await httpTests(ctx, {
				site,
				release,
				origin,
				cli,
				extra,
				password,
				widgets: hosts.includes('widgets'),
				browser,
				mcp,
				wp,
			});
			for (const host of hosts) wp(['plugin', 'is-active', plugins[host]]);
			checkDebugLog(folder);
		}
		if (hooks) {
			auditHooks({
				work,
				folder,
				content,
				fixtures: values.fixtures,
				wp,
				expand,
				logProblems,
			});
			checkDebugLog(folder);
		}
		if (profile === 'standalone') {
			checkSnapshot(wp, work);
			checkDebugLog(folder);
		}
	} finally {
		rmSync(folder, { recursive: true, force: true });
	}
}

export async function verifyWordPress(ctx) {
	const { values, run, env, php } = ctx;
	const fixture = (name) => join(values.fixtures, name + '.zip');
	const available = Object.keys(profiles).filter((k) => profiles[k].every((key) => values[key]));
	const requested = values.profiles ? values.profiles.split(',') : available;
	for (const name of requested)
		assert.ok(available.includes(name), 'Unknown profile or missing companion ZIP for ' + name);
	const tasks = [];
	for (const binary of php) {
		const version = Number(
			run(binary, ['-r', 'echo PHP_VERSION_ID;'], { capture: true }).trim(),
		);
		assert.ok(version >= 70000, 'Page Builder requires PHP 7.0 or later.');
		const legacy = process.env.WP_CLI_LEGACY_PHAR
			? resolve(process.env.WP_CLI_LEGACY_PHAR)
			: join(values.fixtures, 'wp-cli-legacy.phar');
		const cli = version < 70224 ? legacy : env.WP_CLI_PHAR;
		assert.ok(existsSync(cli), 'Missing compatible WP-CLI at ' + cli);
		const start = tasks.length;
		for (const [name, driver, minimum] of [
			['wp59', 'sqlite2', 70000],
			['wp60', 'sqlite2', 70000],
			['wp61', 'sqlite2', 70000],
			['wp62', 'sqlite2', 70000],
			['wp63', 'sqlite2', 70000],
			['wp64', 'sqlite2', 70000],
			['wp65', 'sqlite2', 70000],
			['wp66', 'sqlite', 70224],
			['wp67', 'sqlite', 70224],
			['wp68', 'sqlite', 70224],
			['wp69', 'sqlite', 70224],
			['wp70', 'sqlite', 70400],
			['wp71', 'sqlite', 70400],
			['wordpress', 'sqlite', 70400],
		]) {
			if (!existsSync(fixture(name)) || version < minimum) continue;
			for (const profile of requested) {
				// Widgets Bundle 2 requires WordPress 6.6. Premium also runs on older cores.
				if (/^wp(?:59|6[0-5])$/.test(name) && profiles[profile].includes('widgets'))
					continue;
				assert.ok(existsSync(fixture(driver)), 'Missing ' + fixture(driver));
				tasks.push({
					binary,
					cli,
					core: fixture(name),
					driver: fixture(driver),
					profile,
					name,
					version,
				});
			}
		}
		assert.ok(tasks.length > start, 'No compatible core archive and profile for ' + binary);
	}
	for (const profile of requested)
		assert.ok(
			tasks.some((job) => job.profile === profile),
			'No core archive for ' + profile,
		);
	if (values.hooks) {
		const standalone = tasks.find(
			(job) =>
				job.name === 'wordpress' && job.binary === 'php' && job.profile === 'standalone',
		);
		assert.ok(standalone, 'Hook checks require wordpress.zip, standalone and the default PHP.');
		standalone.hooks = true;
	}
	if (values.browser) {
		const browser = tasks
			.filter((job) => job.name === 'wordpress' && job.binary === 'php')
			.pop();
		assert.ok(browser, 'Browser checks require wordpress.zip and the default php on PATH.');
		browser.browser = true;
	}
	if (values.mcp) {
		const mcp = tasks.findLast(
			(job) =>
				job.binary === 'php' &&
				job.version >= 70400 &&
				['wp69', 'wp70', 'wp71', 'wordpress'].includes(job.name),
		);
		assert.ok(
			mcp,
			'MCP requires a WordPress 6.9+ fixture and a default PHP binary at least 7.4.',
		);
		mcp.mcp = true;
	}
	for (const job of tasks) {
		console.log(
			'Testing ' +
				job.name +
				' on PHP ' +
				job.version +
				' with ' +
				job.profile +
				(job.browser ? ' and ' + values.browser : ''),
		);
		await exercise(ctx, job);
	}
	console.log(tasks.length + ' temporary WordPress installations passed.');
}
