import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import test from 'node:test';
import { engine } from './browser/engine.mjs';

const { WP_CLI_PATH, WP_ROOT, WP_USER } = process.env;
const skip =
	WP_CLI_PATH && WP_ROOT && WP_USER
		? false
		: 'Run on an isolated WordPress site with a sample image.';
function documentFor(mode) {
	return execFileSync(
		'php',
		[
			'-d',
			'memory_limit=512M',
			WP_CLI_PATH,
			'--path=' + WP_ROOT,
			'--user=' + WP_USER,
			'eval-file',
			fileURLToPath(new URL('./browser/parallax.php', import.meta.url)),
			mode,
		],
		{ encoding: 'utf8' },
	).trim();
}
async function read(page) {
	await page.evaluate(
		() =>
			new Promise((resolve) =>
				requestAnimationFrame(() => requestAnimationFrame(() => resolve())),
			),
	);
	return page.evaluate(() =>
		[...document.querySelectorAll('.so-parallax')].map((el) => {
			const photo = el.querySelector(':scope > .so-parallax-layer img');
			const style = getComputedStyle(photo || el);
			const layer = getComputedStyle(el, '::before');
			const box = el.getBoundingClientRect();
			const img = photo?.getBoundingClientRect();
			return {
				type: (photo || el).dataset.soMotion,
				opacity: +(photo ? style.opacity : layer.opacity),
				loaded: photo
					? photo.complete && photo.naturalWidth > 0
					: layer.backgroundImage.includes('url('),
				amount: photo
					? photo.style.getPropertyValue('--so-parallax-y')
					: layer.backgroundPositionY,
				position: photo ? style.transform : layer.backgroundPositionY,
				scale: photo ? +photo.style.getPropertyValue('--so-parallax-scale') : 0,
				delay: photo ? style.transitionDuration : null,
				covered: img
					? img.top <= box.top + 1 && img.bottom >= box.bottom - 1
					: layer.backgroundSize === 'cover' ||
						parseFloat(layer.backgroundSize.split(' ')[1]) >= box.height,
			};
		}),
	);
}
test(
	'Motion, mobile opt-out and static fallbacks for both parallax engines',
	{ skip, timeout: 90000 },
	async (t) => {
		const browser = await engine.launch();
		t.after(() => browser.close());
		for (const mode of [
			'modern',
			'modern-static',
			'legacy',
			'legacy-static',
			'classic-modern',
			'classic-legacy',
		])
			await t.test(mode, async () => {
				const classic = mode.startsWith('classic');
				const modern = mode.includes('modern');
				const disable = mode.endsWith('static');
				const markup = documentFor(mode);
				const page = await browser.newPage({ viewport: { width: 1120, height: 800 } });
				const errors = [];
				page.on('pageerror', (e) => errors.push(e.message));
				await page.route('**/*', (route) =>
					['127.0.0.1', '[::1]', 'localhost'].includes(
						new URL(route.request().url()).hostname,
					)
						? route.continue()
						: route.abort(),
				);
				await page.setContent(markup, { waitUntil: 'load' });
				await page.waitForFunction(
					() => document.querySelectorAll('[data-so-motion]').length >= 3,
					null,
					{ timeout: 4500 },
				);
				assert.equal(await page.locator('.so-parallax-layer').count(), modern ? 3 : 0);
				assert.equal(
					await page.locator('.so-parallax-layer[data-so-crop="classic"]').count(),
					modern && classic ? 3 : 0,
				);
				assert.equal(await page.locator('.so-panels-background-alt').count(), 3);
				assert.equal(
					await page.locator('[data-soprem-motion] [data-so-motion]').count(),
					0,
				);
				const first = await read(page);
				assert.equal(first.length, 3);
				await page.evaluate(() => scrollTo(0, 360));
				await page.waitForTimeout(150);
				const next = await read(page);
				for (const [i, item] of next.entries()) {
					assert.equal(item.type, modern ? 'image' : 'legacy');
					assert.equal(item.loaded, true);
					assert.equal(item.opacity, classic ? 0.5 : 0.05);
					assert.ok(item.covered, JSON.stringify(item));
					assert.notEqual(item.amount, first[i].amount);
					if (modern) {
						assert.equal(item.scale, 1.35);
						assert.match(item.amount, classic ? /^-?\d+px$/ : /%$/);
						assert.equal(item.delay, '0.075s');
					}
				}
				for (const width of [641, 640, 390, 990]) {
					await page.setViewportSize({ width, height: 800 });
					await page.waitForTimeout(130);
					for (const item of await read(page)) {
						assert.equal(!!item.type, !disable || width > 640);
						assert.ok(item.covered, JSON.stringify(item));
					}
				}
				await page.emulateMedia({ reducedMotion: 'reduce' });
				await page.waitForFunction(
					() => !document.querySelector('[data-so-motion]'),
					null,
					{ timeout: 3500 },
				);
				const still = await read(page);
				await page.evaluate(() => scrollTo(0, 40));
				assert.deepEqual(await read(page), still);
				await page.emulateMedia({ reducedMotion: 'no-preference' });
				await page.waitForFunction(
					() => document.querySelectorAll('[data-so-motion]').length === 3,
					null,
					{ timeout: 3500 },
				);
				await page.evaluate(() => {
					document.dispatchEvent(new Event('siteorigin-panels-reflow'));
					window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }));
				});
				assert.equal(await page.locator('.so-parallax-layer').count(), modern ? 3 : 0);
				assert.equal(
					await page.evaluate(() => document.documentElement.scrollWidth - innerWidth),
					0,
				);
				assert.deepEqual(errors, []);
				await page.close();
			});
	},
);
