import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { join } from 'node:path';
import { test } from 'node:test';
import { chromium, firefox, webkit } from 'playwright';

const { WP_CLI_PATH, WP_ROOT, WP_USER, WP_BROWSER } = process.env;
const skip = WP_CLI_PATH && WP_ROOT && WP_USER ? false : 'Requires a local WordPress site.';
const engine = [chromium, firefox, webkit].find(
	(item) => item.name() === (WP_BROWSER || 'chromium'),
);
test(
	'Older Premium embeds scale without wrapping ignored media or overriding another FitVids provider',
	{ skip, timeout: 45000 },
	async (t) => {
		const assets = JSON.parse(
			execFileSync(
				'php',
				[
					'-d',
					'memory_limit=512M',
					WP_CLI_PATH,
					'--path=' + WP_ROOT,
					'--user=' + WP_USER,
					'eval',
					'if (wp_get_environment_type() !== "local") exit(1); do_action("wp_enqueue_scripts"); $scripts=wp_scripts(); $asset=$scripts->registered["fitvids"]; echo wp_json_encode([$asset->src,$asset->deps,home_url("/")]);',
				],
				{ encoding: 'utf8' },
			),
		);
		const [source, dependencies, origin] = assets;
		assert.ok(['127.0.0.1', 'localhost', '[::1]'].includes(new URL(origin).hostname));
		assert.equal(new URL(source).origin, new URL(origin).origin);
		assert.equal(
			new URL(source).pathname.endsWith('/siteorigin-panels/assets/fitvids.js'),
			true,
		);
		assert.ok(dependencies.includes('jquery'));
		const browser = await engine.launch();
		t.after(() => browser.close());
		const page = await browser.newPage();
		const problems = [];
		page.on('pageerror', (error) => problems.push(error.message));
		await page.route('**/*', (route) =>
			route.request().url() === source ? route.continue() : route.abort(),
		);
		await page.setContent(
			'<style>body{margin:0}</style><main class="so-premium-video-background">' +
				'<iframe title="The route" srcdoc="Sample" src="https://player.vimeo.com/video/local" width="640" height="360"></iframe>' +
				'<video class="square" width="480" height="480"></video>' +
				'<div class="fitvidsignore"><iframe srcdoc="Ignored" src="https://www.youtube.com/embed/example"></iframe></div>' +
				'<div class="theme-exclusion"><video class="square"></video></div>' +
				'</main>',
		);
		await page.addScriptTag({ path: join(WP_ROOT, 'wp-includes/js/jquery/jquery.min.js') });
		await page.addScriptTag({ url: source });
		const result = await page.evaluate(() => {
			const group = window.jQuery('.so-premium-video-background');
			const options = { customSelector: '.square', ignore: '.theme-exclusion' };
			group.fitVids({ customSelector: ']' });
			const first = group.fitVids(options);
			group.fitVids(options);
			return [
				first === group,
				document.querySelectorAll('.fluid-width-video-wrapper').length,
			];
		});
		assert.deepEqual(result, [true, 2]);
		for (const width of [375, 880, 320]) {
			await page.setViewportSize({ width, height: 860 });
			const dimensions = await page
				.locator('.fluid-width-video-wrapper > *')
				.evaluateAll((media) =>
					media.map((item) => {
						const box = item.getBoundingClientRect();
						return [box.width, box.height];
					}),
				);
			assert.ok(Math.abs(dimensions[0][1] - (width * 9) / 16) < 1);
			assert.equal(dimensions[0][0], width);
			assert.deepEqual(dimensions[1], [width, width]);
		}
		assert.equal(await page.getByTitle('The route').count(), 1);
		await page.evaluate(() => {
			window.jQuery.fn.fitVids = () => 'Theme';
		});
		await page.addScriptTag({ url: source });
		assert.equal(await page.evaluate(() => window.jQuery.fn.fitVids()), 'Theme');
		assert.deepEqual(problems, []);
	},
);
