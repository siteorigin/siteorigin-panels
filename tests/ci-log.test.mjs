import assert from 'node:assert/strict';
import { test } from 'node:test';
import { coreVersion, logProblems } from '../tools/wordpress-ci.mjs';

test('Report the WordPress release inside each fixture and reject misplaced archives', () => {
	for (const version of [
		'5.9',
		'6.0',
		'6.1.1',
		'6.2',
		'6.3',
		'6.4.3',
		'6.5',
		'6.6.2',
		'6.7.2',
		'6.8',
		'6.9',
		'7.0.1',
		'7.1',
	]) {
		const name = 'wp' + version.split('.').slice(0, 2).join('');
		const source = "<?php\n$wp_version = '" + version + "';\n";
		assert.equal(coreVersion(source, name), version);
		assert.equal(coreVersion(source, 'wordpress'), version);
	}
	assert.equal(coreVersion('$wp_version="7.2-RC1";', 'wordpress'), '7.2-RC1');
	assert.throws(
		() => coreVersion("$wp_version = '6.9.2';", 'wp70'),
		/contains WordPress 6\.9\.2/,
	);
	assert.throws(() => coreVersion("$required_php_version = '7.4';", 'wp71'), /Missing WordPress/);
});

test('WordPress package checks report diagnostics in SiteOrigin plugins and MCP fixtures', () => {
	const paths = [
		'wp-content/plugins/siteorigin-panels/src/Layout.php',
		'wp-content/plugins/so-widgets-bundle/src/Values.php',
		'wp-content/plugins/siteorigin-premium/src/Value.php',
		'wp-content/plugins/mcp-adapter/mcp-adapter.php',
		'wp-content/mu-plugins/review.php',
	];
	for (const path of paths) {
		for (const severity of ['Warning', 'Notice', 'Deprecated']) {
			const messages = [
				'[22-Dec-2026 00:01:02 UTC] PHP ' + severity + ': invalid ID in /tmp/site/' + path,
				'PHP ' + severity + ': conversion in C:\\site\\' + path.replaceAll('/', '\\'),
			];
			assert.deepEqual(logProblems(messages.join('\r\n') + '\r\n'), messages);
		}
	}
});

test('An eval-file test diagnostic fails even when PHP names WP-CLI and the script prints success', () => {
	const path = "wp-cli/eval-command/src/EvalFile_Command.php(116) : eval()'d code on line 86";
	const oldPHP =
		'[21-Dec-2026 23:54:02 UTC] PHP Deprecated:  Function ReflectionType::__toString() is deprecated in phar:///tools/wp-cli.phar/vendor/' +
		path;
	const windows = 'Warning: unexpected field in C:\\cli\\' + path.replaceAll('/', '\\');
	const cliNotice =
		'PHP Notice: in /tools/wp-cli/eval-command/src/EvalFile_Command.php on line 42';
	assert.deepEqual(
		logProblems([cliNotice, oldPHP, windows, 'Success: 3 tests passed.'].join('\n')),
		[oldPHP, windows],
	);
});

test('Critical WordPress errors always fail while unrelated notices stay separate', () => {
	const critical = [
		'PHP Fatal error: missing callback',
		'PHP Parse error: invalid template',
		'Uncaught Exception in a dependency',
		'WordPress database error for query',
	];
	const others = [
		'PHP Notice: definition in /tmp/site/wp-includes/functions.php',
		'PHP Warning: example in /tmp/site/wp-content/plugins/siteorigin-panels-example/test.php',
		'PHP Deprecated: example in /tmp/site/wp-content/themes/siteorigin-premium/theme.php',
		'Success: 23 checks passed.',
	];
	assert.deepEqual(logProblems([...others, ...critical].join('\n')), critical);
	assert.deepEqual(logProblems(''), []);
});
