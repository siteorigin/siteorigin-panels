import assert from 'node:assert/strict';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { cli, localSite } from './browser/editor-cli.mjs';
import { session, skip, url } from './browser/session.mjs';

const settings = 'wp-admin/options-general.php?page=siteorigin_panels';
const alternate = { legacy: 'modern', modern: 'legacy' };
const layout = { legacy: 'flex', modern: 'grid' };

async function guestPage(t, page, origin) {
	const guest = await page
		.context()
		.browser()
		.newPage({ viewport: { width: 1280, height: 900 } });
	t.after(() => guest.close());
	await guest.route('**/*', (route) =>
		new URL(route.request().url()).origin === origin ? route.continue() : route.abort(),
	);
	return guest;
}

test(
	'Preview, switch and restore styles without changing a page or sharing the preview',
	{
		skip:
			skip ||
			(!process.env.WP_CLI_PATH || !process.env.WP_ROOT
				? 'Set WP_CLI_PATH and WP_ROOT on the disposable site.'
				: false),
		timeout: 90000,
	},
	async (t) => {
		localSite('');
		const fixture = JSON.parse(
			cli('eval-file', fileURLToPath(new URL('./browser/css-preview.php', import.meta.url))),
		);
		assert.ok(Number.isSafeInteger(fixture.id) && fixture.id > 0);
		t.after(() => cli('post', 'delete', String(fixture.id), '--force'));
		const content = () => [
			cli(
				'post',
				'get',
				String(fixture.id),
				'--fields=post_content,post_modified_gmt',
				'--format=json',
			),
			cli('post', 'meta', 'get', String(fixture.id), 'panels_data', '--format=json'),
		];
		const original = content();
		const page = await session(t);
		const visitor = await guestPage(t, page, new URL(fixture.page).origin);
		const mode = async (view, expected) => {
			const row = view.locator('#pg-' + fixture.id + '-0');
			assert.match(await row.innerText(), /Tidal pools[\s\S]*Coastal paths/);
			assert.equal(
				await row.evaluate(
					(el) =>
						getComputedStyle(el.querySelector(':scope > .panel-row-style') || el)
							.display,
				),
				layout[expected],
			);
		};
		const checkVisitor = async (address, expected) => {
			assert.equal((await visitor.goto(address)).status(), 200);
			await mode(visitor, expected);
			assert.equal(
				await visitor.locator('#so-css-preview,#wp-admin-bar-so-css-preview').count(),
				0,
			);
		};
		const pref = page.locator('#so-pref-siteorigin-css-mode');
		async function open() {
			await page.goto(url(settings));
			await page.locator('a[href="#so-layout"]').click();
		}
		async function choose(value) {
			await open();
			await pref.selectOption(value);
			await Promise.all([
				page.waitForNavigation(),
				page.locator('[data-so-preferences] #submit').click(),
			]);
			await page.locator('[data-so-preferences] .notice-success').waitFor();
			assert.equal(await pref.inputValue(), value);
		}
		await open();
		assert.equal(await pref.inputValue(), fixture.selection);
		for (const target of ['legacy', 'modern']) {
			const link = await page
				.locator('a[href*="so_styles_preview=' + target + '"]')
				.getAttribute('href');
			assert.equal(new URL(link).origin, new URL(fixture.page).origin);
		}
		await page.goto(fixture.page);
		await mode(page, fixture.mode);
		const next = alternate[fixture.mode];
		const preview = await page.locator('#wp-admin-bar-so-css-preview a').getAttribute('href');
		assert.equal(new URL(preview).searchParams.get('so_styles_preview'), next);
		const response = await page.goto(preview);
		assert.match(response.headers()['cache-control'], /no-store/);
		assert.match(response.headers()['x-robots-tag'], /noindex/);
		assert.equal(response.headers()['referrer-policy'], 'no-referrer');
		await mode(page, next);
		const bar = page.locator('#so-css-preview');
		assert.ok(await bar.isVisible());
		await checkVisitor(preview, fixture.mode);
		await checkVisitor(fixture.page, fixture.mode);
		await page.setViewportSize({ width: 320, height: 760 });
		assert.ok(await bar.evaluate((el) => el.scrollWidth <= el.clientWidth + 1));
		await page.setViewportSize({ width: 1280, height: 900 });
		await bar.locator('a[href*="so_styles_preview="]').click();
		await mode(page, fixture.mode);
		await bar.getByRole('link', { name: 'Exit preview' }).click();
		await mode(page, fixture.mode);
		assert.equal(await bar.count(), 0);
		await open();
		assert.equal(await pref.inputValue(), fixture.selection);
		try {
			await choose(next);
			await checkVisitor(fixture.page, next);
			await choose(fixture.mode);
			await checkVisitor(fixture.page, fixture.mode);
		} finally {
			await choose(fixture.selection);
		}
		await checkVisitor(fixture.page, fixture.mode);
		assert.deepEqual(content(), original);
	},
);

// The shop is a product archive. Use its public URL, independently of the product
// left in the loop, and keep the comparison on that archive through both switches.
if (process.env.WP_TEST_SHOP_PREVIEW === '1') {
	test(
		'The WooCommerce shop keeps a private style comparison on the catalog',
		{ skip, timeout: 90000 },
		async (t) => {
			const shop = localSite(
				"'id' => wc_get_page_id('shop'), 'archive' => get_post_type_archive_link('product'),",
			);
			assert.ok(shop.id > 0 && shop.archive);
			const page = await session(t);
			const canonical = new URL(shop.archive);
			assert.equal(canonical.origin, new URL(url('/')).origin);
			const read = () =>
				cli('post', 'meta', 'get', String(shop.id), 'panels_data', '--format=json');
			const saved = read();
			const display = (view = page) =>
				view
					.locator('#pg-' + shop.id + '-0')
					.evaluate(
						(el) =>
							getComputedStyle(el.querySelector(':scope > .panel-row-style') || el)
								.display,
					);
			const start = new URL(canonical);
			start.searchParams.set('so_unused_parameter', 'drop');
			assert.equal((await page.goto(start.href)).status(), 200);
			const original = await display();
			assert.ok(Object.values(layout).includes(original));
			const link = page.locator('#wp-admin-bar-so-css-preview a');
			assert.equal(await link.count(), 1, 'The shop should offer a style comparison');
			const preview = new URL(await link.getAttribute('href'));
			const mode = preview.searchParams.get('so_styles_preview');
			assert.equal(layout[alternate[mode]], original);
			const bar = page.locator('#so-css-preview');
			const verify = async (destination, expected) => {
				const response = await page.goto(destination);
				assert.equal(response.status(), 200);
				assert.match(response.headers()['cache-control'], /no-store/);
				assert.equal(response.headers()['referrer-policy'], 'no-referrer');
				const location = new URL(page.url());
				assert.ok(location.searchParams.get('_so_style_nonce'));
				assert.equal(location.searchParams.get('so_styles_preview'), expected);
				location.searchParams.delete('so_styles_preview');
				location.searchParams.delete('_so_style_nonce');
				assert.equal(location.href, canonical.href);
				assert.equal(await display(), layout[expected]);
				assert.ok(await bar.isVisible());
				assert.equal(
					await bar.getByRole('link', { name: 'Exit preview' }).getAttribute('href'),
					canonical.href,
				);
			};
			await verify(preview.href, mode);
			const guest = await guestPage(t, page, canonical.origin);
			assert.equal((await guest.goto(preview.href)).status(), 200);
			assert.equal(await display(guest), original);
			assert.equal(
				await guest.locator('#so-css-preview,#wp-admin-bar-so-css-preview').count(),
				0,
			);
			await verify(
				await bar.locator('a[href*="so_styles_preview="]').getAttribute('href'),
				alternate[mode],
			);
			await bar.getByRole('link', { name: 'Exit preview' }).click();
			assert.equal(await display(), original);
			assert.equal(page.url(), canonical.href);
			assert.equal(await bar.count(), 0);
			assert.equal(read(), saved);
		},
	);
}
