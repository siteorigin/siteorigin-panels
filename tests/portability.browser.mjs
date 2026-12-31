import { execFileSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';
import { strict as assert } from 'node:assert';
import { engine } from './browser/engine.mjs';

const { WP_CLI_PATH, WP_ROOT, WP_BASE_URL, WP_USER, WP_TOGGLE_PLUGINS, WP_ALLOW_WRITES } =
	process.env;
const skip =
	WP_CLI_PATH &&
	WP_ROOT &&
	WP_BASE_URL &&
	WP_USER &&
	WP_TOGGLE_PLUGINS === '1' &&
	WP_ALLOW_WRITES === '1'
		? false
		: 'Opt in on an isolated single-site WordPress install with WP_TOGGLE_PLUGINS=1.';
const cli = (...args) =>
	execFileSync(
		'php',
		['-d', 'memory_limit=512M', WP_CLI_PATH, '--path=' + WP_ROOT, '--user=' + WP_USER, ...args],
		{ encoding: 'utf8' },
	).trim();
const panels = 'siteorigin-panels';
const bundle = 'so-widgets-bundle';
const premium = 'siteorigin-premium';
const matrix = [
	[true, true],
	[true, false],
	[false, false],
	[false, true],
];
const labels = [
	'Out beyond the harbour',
	'A guide to the shoreline',
	'Field journal',
	'Follow the headland to the lighthouse.',
	'Read the route',
	'A quiet place',
	'Pack a picnic',
	'Plan the day',
	'The dune path',
	'Walk at low tide',
	'The ridge',
	'Look for fynbos',
	'Before you go',
	'Arrive early.',
	'Use the footbridge.',
	'Bring binoculars.',
	'Where the cliffs end',
	'We saw dolphins.',
	'Hout Bay',
	'Nested note',
	'Keep to the path.',
	'Path open',
	'from sunrise.',
	'From the journal',
	'Harbour sailings',
	'Island walks',
];

test(
	'Classic and block content remain readable in every available plugin combination',
	{ skip, timeout: 150000 },
	async (t) => {
		const expected = new URL(WP_BASE_URL);
		assert.ok(
			['localhost', '127.0.0.1', '[::1]'].includes(expected.hostname),
			'Use a loopback test install',
		);
		assert.equal(
			cli('eval', 'echo untrailingslashit(site_url());'),
			WP_BASE_URL.replace(/\/$/, ''),
		);
		assert.equal(cli('eval', 'echo wp_get_environment_type();'), 'local');
		assert.equal(cli('eval', 'echo (int) is_multisite();'), '0');
		for (const slug of [panels, bundle]) cli('plugin', 'is-active', slug);
		const paid = cli('plugin', 'list', '--status=active', '--skip-update-check', '--field=name')
			.split(/\s+/)
			.includes(premium);
		const combinations = (paid ? [false, true] : [false]).flatMap((pr) =>
			matrix.map(([pb, wb]) => ({ pb, wb, pr })),
		);
		const fixture = fileURLToPath(new URL('./browser/portable.php', import.meta.url));
		const trace = randomUUID();
		const { pages, article, archive } = JSON.parse(cli('eval-file', fixture, trace));
		const flags = [true, true, paid];
		const setActive = (column, enabled) => {
			if (flags[column] === enabled) return;
			cli('plugin', enabled ? 'activate' : 'deactivate', [panels, bundle, premium][column]);
			flags[column] = enabled;
		};
		t.after(() => {
			setActive(0, true);
			setActive(1, true);
			setActive(2, paid);
			for (const { id } of pages) cli('post', 'delete', String(id), '--force');
			cli('post', 'delete', String(article), '--force');
		});
		assert.equal(pages.length, 2);
		const saved = () =>
			pages.map(({ id }) => cli('post', 'get', String(id), '--field=post_content'));
		const original = saved();
		assert.equal(new URL(archive).origin, expected.origin);
		const browser = await engine.launch();
		t.after(() => browser.close());
		const tab = await browser.newPage({ viewport: { width: 390, height: 840 } });
		await tab.route('**/*', (route) =>
			new URL(route.request().url()).origin === expected.origin
				? route.continue()
				: route.abort(),
		);
		const missing = [];
		for (const { pb, wb, pr } of combinations) {
			setActive(2, pr);
			setActive(0, pb);
			setActive(1, wb);
			for (const { id, url } of pages) {
				const state = JSON.stringify({ pb, wb, pr, id });
				assert.equal(new URL(url).origin, expected.origin);
				const response = await tab.goto(url, { waitUntil: 'domcontentloaded' });
				assert.equal(response.status(), 200);
				const content = tab.locator('main').first();
				if (!pb) {
					assert.equal(
						await content
							.locator('.so-content-row > .so-content-column img[alt="Trail marker"]')
							.count(),
						1,
						'The saved image needs a responsive column in ' + state,
					);
					const sizing = await content
						.locator('img[alt="Trail marker"]')
						.evaluate(async (image) => {
							await image.decode();
							const column = image.closest('.so-content-column');
							const row = column.closest('.so-content-row');
							return {
								fits: image.clientWidth <= column.clientWidth,
								square: Math.abs(image.clientWidth - image.clientHeight) < 1,
								fills: Math.abs(column.clientWidth - row.clientWidth) < 1,
								overflow: document.documentElement.scrollWidth - innerWidth,
							};
						});
					assert.deepEqual(sizing, {
						fits: true,
						square: true,
						fills: true,
						overflow: 0,
					});
				}
				const text = await content.textContent();
				assert.equal(
					await content.locator('#harbour').count(),
					1,
					'Missing row anchor in ' + state,
				);
				assert.equal(
					await content.locator('#harbour b').filter({ hasText: 'Out' }).count(),
					1,
					'Missing formatted heading in ' + state,
				);
				assert.ok(!text.includes('[buttons]'), 'Unexpanded Hero link in ' + state);
				const back = content.locator('a[href="#harbour"]');
				assert.equal(await back.count(), 1, 'Missing Hero link in ' + state);
				if (!pb || !wb) {
					await back.click({ timeout: 5000 });
					assert.equal(
						await content.locator('#harbour:target').count(),
						1,
						'Broken jump in ' + state,
					);
					const portrait = content.locator('img[alt="Mia"]');
					assert.equal(await portrait.count(), 1, 'Missing portrait in ' + state);
					await portrait.evaluate((image) => image.decode());
				}
				for (const link of ['/sailings/', '/walks/']) {
					assert.equal(
						await content.locator('a[href$="' + link + '"]').count(),
						1,
						'Expected one nested link ' + link + ' in ' + state,
					);
				}
				assert.equal(await content.locator('a[href$="/crew/"]').count(), 0);
				if (pb) {
					assert.ok(
						text.includes('High water ' + trace),
						'WordPress must run the current query',
					);
				} else {
					assert.ok(
						!text.includes('High water ' + trace),
						'No saved list of query results',
					);
					const links = await content
						.locator('.so-content a')
						.evaluateAll((nodes) =>
							nodes
								.filter((node) => node.textContent.trim())
								.map((node) => node.href),
						);
					assert.ok(
						links.includes(new URL(archive).href),
						'Missing link to the posts archive in ' + state,
					);
				}
				if (!pb || !wb) {
					assert.ok(
						text.includes('Ask the guide') &&
							text.includes('The contact form is currently unavailable.'),
						'Missing contact fallback in ' + state,
					);
				}
				for (const label of labels) {
					if (!text.includes(label)) missing.push({ pb, wb, pr, id, label });
				}
				assert.ok(
					!text.includes('staff-only@example.test'),
					'Private delivery details never become visible content',
				);
				for (const conditional of [
					'The club meeting point',
					'Next season announcement',
					'Team pass needed',
					'Crew schedule',
					'Old sailing preview',
					'toggle_visibility',
				]) {
					assert.ok(
						!text.includes(conditional),
						'Conditional text surfaced in a public page',
					);
				}
				if (!pb || !wb) {
					assert.equal(
						await content.locator('form input[type="hidden"][name*="nonce"]').count(),
						0,
					);
					for (const link of ['/guide/', '/plan/']) {
						if (!(await content.locator('a[href$="' + link + '"]').count()))
							missing.push({ pb, wb, pr, id, link });
					}
					const visible = await content.innerText();
					for (const sentence of [
						'Arrive early.',
						'Use the footbridge.',
						'Bring binoculars.',
					]) {
						if (!visible.includes(sentence))
							missing.push({ pb, wb, pr, id, hidden: sentence });
					}
				}
			}
		}
		assert.deepEqual(missing, []);
		// The post was renamed while Page Builder was off. Neither layout
		// should need another save to show its current title.
		cli('post', 'update', String(article), '--post_title=Low water ' + trace);
		setActive(0, true);
		for (const { url } of pages) {
			await tab.goto(url, { waitUntil: 'domcontentloaded' });
			const text = await tab.locator('main').first().textContent();
			assert.ok(text.includes('Low water ' + trace));
			assert.ok(!text.includes('High water ' + trace));
		}
		assert.deepEqual(
			saved(),
			original,
			'Toggling plugins or reading pages changed the saved content.',
		);
	},
);
