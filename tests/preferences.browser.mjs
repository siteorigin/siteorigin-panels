import assert from 'node:assert/strict';
import test from 'node:test';
import { session, skip, url } from './browser/session.mjs';

test(
	'Page Builder settings are searchable, saved and usable on a phone',
	{ skip, timeout: 60000 },
	async (t) => {
		const page = await session(t);
		await page.goto(url('wp-admin/options-general.php?page=siteorigin_panels'));
		const panel = page.locator('[data-so-preferences]');
		await panel.locator('nav a[aria-current]').waitFor();
		assert.ok((await panel.locator('nav a').count()) >= 5);
		const search = panel.getByRole('searchbox');
		await search.fill('spacing');
		assert.ok((await panel.locator('[data-field]:visible').count()) >= 2);
		await search.fill('no-such-preference');
		assert.ok(await panel.locator('[data-no-results]').isVisible());
		await search.fill('');
		await panel.locator('a[href="#so-layout"]').click();
		const width = panel.locator('#so-pref-mobile-width');
		const before = await width.inputValue();
		const other = before === '731' ? '771' : '731';
		async function update(value) {
			await width.fill(value);
			await panel.locator('#submit').click();
			await panel.locator('.notice-success').waitFor();
			await panel.locator('a[href="#so-layout"]').click();
			assert.equal(await width.inputValue(), value);
		}
		try {
			await update(other);
			await page.setViewportSize({ width: 375, height: 760 });
			for (const link of await panel.locator('nav a').all()) {
				await link.click();
				assert.equal(await panel.locator('section:visible').count(), 1);
				assert.ok(
					await panel.evaluate((el) => el.scrollWidth <= el.clientWidth + 1),
					'All fields fit a phone',
				);
			}
		} finally {
			await panel.locator('a[href="#so-layout"]').click();
			await update(before);
		}
	},
);
