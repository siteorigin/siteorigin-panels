import assert from 'node:assert/strict';
import { test } from 'node:test';
import { logProblems } from '../tools/wordpress-ci.mjs';

test('WordPress package checks report diagnostics in all three SiteOrigin plugins', () => {
	const paths = [
		'wp-content/plugins/siteorigin-panels/src/Layout.php',
		'wp-content/plugins/so-widgets-bundle/src/Values.php',
		'wp-content/plugins/siteorigin-premium/src/Value.php',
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
