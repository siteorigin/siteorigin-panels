/** Build and verify a clean release from the working tree, independent of dist/. */
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import {
	cpSync,
	existsSync,
	mkdtempSync,
	readFileSync,
	readdirSync,
	realpathSync,
	rmSync,
	symlinkSync,
	writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parseArgs } from 'node:util';
import { verifyWordPress } from './wordpress-ci.mjs';

const path = { type: 'string' };
const { values } = parseArgs({
	args: process.argv.slice(2).map((v) => (v === '--browser' ? '--browser=chromium' : v)),
	options: {
		fixtures: path,
		widgets: path,
		premium: path,
		mcp: path,
		panels: path,
		php: { ...path, multiple: true },
		profiles: path,
		browser: path,
		hooks: { type: 'boolean' },
		help: { type: 'boolean' },
	},
});
if (values.help) {
	console.log(
		'npm run ci [-- --fixtures=DIR --widgets=ZIP --premium=ZIP --panels=ZIP --mcp=ZIP]',
	);
	console.log(
		'  [--profiles=standalone,widgets,premium,both] [--php=BIN ...] [--browser=chromium|firefox|webkit] [--hooks]',
	);
	process.exit(0);
}
const root = fileURLToPath(new URL('../', import.meta.url));
process.chdir(root);
for (const key of ['fixtures', 'widgets', 'premium', 'panels', 'mcp']) {
	if (values[key] !== undefined) values[key] = realpathSync(values[key]);
}
assert.ok(
	values.fixtures ||
		!(
			values.widgets ||
			values.premium ||
			values.profiles ||
			values.browser ||
			values.mcp ||
			values.hooks
		),
	'Provide --fixtures=DIR for WordPress tests.',
);
if (values.browser)
	assert.ok(
		['chromium', 'webkit', 'firefox'].includes(values.browser),
		'Unknown Playwright browser.',
	);
const cli = values.fixtures
	? join(values.fixtures, 'wp-cli.phar')
	: process.env.WP_CLI_PHAR
		? resolve(process.env.WP_CLI_PHAR)
		: undefined;
if (cli) assert.ok(existsSync(cli), 'Missing WP-CLI at ' + cli);
const php = (values.php || ['php']).map((p) =>
	p.includes('/') || p.includes('\\') ? realpathSync(p) : p,
);
const temporary = realpathSync(mkdtempSync(join(tmpdir(), 'page-builder-ci-')));
const work = join(temporary, 'source');
const env = Object.fromEntries(
	Object.entries(process.env).filter(
		([key]) => !key.startsWith('WP_') && !key.startsWith('SITEORIGIN_'),
	),
);
Object.assign(env, {
	COMPOSER_DISABLE_NETWORK: '1',
	npm_config_offline: 'true',
	WP_CLI_CONFIG_PATH: join(temporary, 'empty.yml'),
	WP_CLI_CACHE_DIR: join(temporary, 'cache'),
	WP_CLI_PACKAGES_DIR: join(temporary, 'packages'),
});
if (cli) env.WP_CLI_PHAR = cli;
function run(binary, args, { cwd = work, extra = {}, capture = false, input } = {}) {
	const result = spawnSync(binary, args, {
		cwd,
		env: { ...env, ...extra },
		encoding: 'utf8',
		input,
		stdio: capture ? ['pipe', 'pipe', 'pipe'] : 'inherit',
		maxBuffer: 16 * 1024 * 1024,
	});
	if (result.error) throw result.error;
	const output = capture ? result.stdout + result.stderr : '';
	if (result.status !== 0) {
		if (capture) console.error(output.slice(-4000));
		throw new Error(
			binary + ' ' + args[0] + ' failed (' + (result.signal || result.status) + ')',
		);
	}
	return output;
}
try {
	writeFileSync(env.WP_CLI_CONFIG_PATH, '{}\n');
	// Verify the generated files that are under version control. Rebuilding in
	// place could hide missing release files or alter an in-progress checkout.
	for (const item of [
		'admin',
		'assets',
		'editor',
		'inc/installer',
		'lang',
		'src',
		'tests',
		'tools',
		'widgets',
		'block.json',
		'build.mjs',
		'changelog.txt',
		'composer.json',
		'composer.lock',
		'license.txt',
		'package-lock.json',
		'package.json',
		'package.mjs',
		'phpcs.xml.dist',
		'readme.txt',
		'siteorigin-panels.php',
		'tsconfig.json',
		'wpml-config.xml',
	])
		cpSync(item, join(work, item), { recursive: true });
	for (const dir of ['node_modules', 'vendor']) {
		assert.ok(existsSync(dir), 'Install the Node and Composer development dependencies.');
		symlinkSync(realpathSync(dir), join(work, dir), 'junction');
	}
	const assets = join(work, 'assets');
	const shipped = new Map(
		readdirSync(assets).map((name) => [name, readFileSync(join(assets, name))]),
	);
	rmSync(assets, { recursive: true });
	run('composer', ['validate', '--no-check-publish']);
	run('php', ['vendor/bin/phpcs', '-s']);
	run('php', [
		'vendor/bin/phpcs',
		'--standard=PHPCompatibilityWP',
		'--runtime-set',
		'testVersion',
		'7.0-',
		'--extensions=php',
		'src',
		'siteorigin-panels.php',
	]);
	for (const binary of php) {
		run(binary, ['tests/layout.php']);
		run(binary, ['tests/css.php']);
	}
	run('npm', ['test']);
	run('npm', ['run', 'package'], { extra: { TZ: 'Pacific/Auckland' } });
	assert.deepEqual(
		readdirSync(assets).sort(),
		[...shipped.keys()].sort(),
		'Check tracked assets.',
	);
	for (const [name, contents] of shipped) {
		assert.ok(
			readFileSync(join(assets, name)).equals(contents),
			'Rebuild assets/' + name + ' using npm run build.',
		);
	}
	const { version } = JSON.parse(readFileSync(join(work, 'package.json')));
	const zip = join(work, 'dist', 'siteorigin-panels-' + version + '.zip');
	const bytes = readFileSync(zip);
	run(process.execPath, ['package.mjs'], { extra: { TZ: 'America/New_York' } });
	assert.ok(bytes.equals(readFileSync(zip)), 'Package differs between time zones.');
	if (values.panels)
		assert.ok(
			bytes.equals(readFileSync(values.panels)),
			'The supplied Page Builder ZIP does not match this source.',
		);
	if (cli || spawnSync('wp', ['--version'], { cwd: work, env }).status === 0) {
		run(process.execPath, ['tools/pot.mjs', '--check']);
		run(process.execPath, ['tools/test-pack.mjs']);
	} else
		console.log(
			'WP-CLI unavailable. Set WP_CLI_PHAR to include POT extraction and French language packaging.',
		);
	if (values.fixtures) await verifyWordPress({ work, temporary, zip, values, php, run, env });
	else console.log('Use --fixtures=DIR to include disposable WordPress sites.');
	console.log('All requested Page Builder checks passed.');
} finally {
	rmSync(temporary, { recursive: true, force: true });
}
