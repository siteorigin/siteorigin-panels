import assert from 'node:assert/strict';
import test from 'node:test';
import { session, skip, url } from './browser/session.mjs';

test(
	'The Page Builder dashboard respects screen options and opens local management screens',
	{ skip, timeout: 75000 },
	async (t) => {
		const page = await session(t);
		const dashboard = url('wp-admin/index.php');
		const box = page.locator('#so-dashboard-news');
		const option = page.locator('#so-dashboard-news-hide');
		const change = async (enabled) => {
			if (!(await option.isVisible())) await page.locator('#show-settings-link').click();
			const saved = page.waitForResponse(
				(response) =>
					response.url().includes('admin-ajax.php') &&
					response.request().postData()?.includes('action=closed-postboxes'),
			);
			await option.setChecked(enabled);
			assert.equal((await saved).ok(), true);
			await page.goto(dashboard);
			assert.equal(await option.isChecked(), enabled);
			assert.equal(await box.isVisible(), enabled);
		};
		await page.goto(dashboard);
		const visible = await option.isChecked();
		try {
			await change(!visible);
			if (visible) await change(true);
			assert.equal(
				await box.locator('form input[name="action"]').inputValue(),
				'so_panels_news',
			);
			assert.equal(await page.locator('link#so-panels-dashboard-css').count(), 1);
			assert.equal(
				await box.locator('a[href^="mailto:"],a[href*="siteorigin.com/thread/"]').count(),
				1,
			);
			await page.setViewportSize({ width: 320, height: 700 });
			assert.equal(
				await box.evaluate((node) => node.scrollWidth <= node.clientWidth + 1),
				true,
			);
			const local = await box
				.locator('a')
				.evaluateAll((nodes) =>
					nodes
						.map((node) => node.href)
						.filter((link) => new URL(link).origin === location.origin),
				);
			assert.ok(local.some((link) => link.includes('page=siteorigin-panels-convert')));
			assert.ok(local.some((link) => link.includes('page=siteorigin_panels')));
			for (const link of local) {
				if (!link.includes('page=')) continue;
				assert.equal((await page.goto(link)).status(), 200, link);
				assert.equal(await page.locator('link#so-panels-dashboard-css').count(), 0);
			}
		} finally {
			await page.goto(dashboard);
			if (visible !== (await option.isChecked())) await change(visible);
		}
	},
);
