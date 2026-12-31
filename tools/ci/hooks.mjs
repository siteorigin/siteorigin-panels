import assert from 'node:assert/strict';
import { copyFileSync, existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';

// Keep the three nested prefixes distinct. A sanitizer must never count as
// evidence that the form control itself ran.
function family(hook) {
	if (/^origin_widget_presets_.+_.+$/.test(hook)) return 'origin_widget_presets_{widget}_{style}';
	if (/^siteorigin_panels_load_layout_.+$/.test(hook))
		return 'siteorigin_panels_load_layout_{id}';
	for (const suffix of ['sanitize_all_', 'sanitize_', '']) {
		const prefix = 'siteorigin_panels_style_field_' + suffix;
		if (hook.startsWith(prefix) && hook.length > prefix.length) return prefix + '{type}';
	}
	return hook;
}

export function verifyCalls(contract, samples) {
	const expected = new Map();
	for (const [kind, hooks] of Object.entries(contract)) {
		for (const [name, count] of Object.entries(hooks)) {
			assert.ok(!expected.has(name), 'Duplicate hook ' + name);
			expected.set(name, { kind, count });
		}
	}
	const reached = new Set();
	for (const report of samples) {
		for (const [kind, calls] of Object.entries(report)) {
			for (const [hook, argc] of Object.entries(calls)) {
				const key = family(hook);
				const rule = expected.get(key);
				if (!rule) continue;
				assert.equal(kind, rule.kind, 'Changed hook type for ' + hook);
				assert.ok(
					Number.isInteger(argc) && argc >= rule.count,
					hook + ' passed ' + argc + ' arguments, expected at least ' + rule.count,
				);
				reached.add(key);
			}
		}
	}
	const missed = [...expected.keys()].filter((hook) => !reached.has(hook));
	assert.equal(missed.length, 0, 'No Page Builder dispatch for ' + missed.join(', '));
	return reached.size;
}

// Repeat these on the private standalone installation only after its ordinary
// tests. The all-hook observer changes whether some CSS paths can be cached.
const cases = [
	'ability-writes',
	'admin-assets',
	'audience',
	'cache',
	'classic-choice',
	'colors',
	'editor-hooks',
	'editor-missing',
	'extension-api',
	'extension-screens',
	'grid',
	'home',
	'keyed-layouts',
	'layout-requests',
	'legacy',
	'library',
	'lifecycle',
	'post-content',
	'post-loop',
	'style-forms',
	'style-hooks',
	'styles',
	'widget-controls',
];

export function auditHooks({ work, folder, content, fixtures, wp, expand, logProblems }) {
	const contract = JSON.parse(readFileSync(join(work, 'tests/fixtures/2.39-hooks.json'), 'utf8'));
	assert.equal(Object.keys(contract.action).length, 15);
	assert.equal(Object.keys(contract.filter).length, 166);
	copyFileSync(join(work, 'tools/ci/hooks.php'), join(content, 'mu-plugins/hooks.php'));
	const inspect = (name) => {
		const output = wp(['eval-file', join(work, 'tests', name + '.php'), '--user=builder']);
		assert.deepEqual(logProblems(output), [], 'Hook test diagnostics in ' + name);
		assert.match(output, /^Success:/m, 'Hook test failed in ' + name);
		return output;
	};
	for (const name of cases) inspect(name);
	let optional = 0;
	for (const [provider, test, prefix] of [
		['ditty-news-ticker', 'integrations', /^siteorigin_panels_(admin_conflict_|ditty_)/],
		['events-manager', 'mirrors', /^siteorigin_panels_compat_events_manager$/],
		// These providers own the filters. Assert the visible results separately.
		['popup-maker', 'integrations', null],
		['wp-event-manager', 'mirrors', null],
	]) {
		const archive = join(fixtures, provider + '.zip');
		if (!existsSync(archive)) {
			for (const key of Object.keys(contract.filter)) {
				if (prefix?.test(key)) {
					delete contract.filter[key];
					optional++;
				}
			}
			console.log('Hook provider omitted, no ' + provider + '.zip');
			continue;
		}
		expand(archive, join(content, 'plugins'), provider);
		wp(['plugin', 'activate', provider, '--user=builder']);
		wp(['plugin', 'is-active', provider]);
		const result = inspect(test);
		if (provider === 'popup-maker') {
			assert.match(result, /compatibility checks passed with .*Popup Maker/);
			console.log('Popup Maker layout and shortcode checks passed.');
		}
		if (provider === 'wp-event-manager') {
			assert.match(
				result,
				/mirror checks passed with .*WP Event Manager, event listing template/,
			);
			console.log('WP Event Manager listing template and description checks passed.');
		}
		wp(['plugin', 'deactivate', provider, '--user=builder']);
	}
	const samples = readFileSync(join(folder, 'hooks.jsonl'), 'utf8')
		.trim()
		.split('\n')
		.map((s) => JSON.parse(s));
	const size = verifyCalls(contract, samples);
	console.log(size + ' historical hooks observed. ' + optional + ' optional hooks untested.');
}
