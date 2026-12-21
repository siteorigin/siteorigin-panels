import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip, url } from './browser/session.mjs';

test(
	'The native WordPress Preview button opens the current layout and leaves the draft private',
	{ skip, timeout: 60000 },
	async (t) => {
		const page = await session(t);
		const origin = new URL(page.url()).origin;
		await page.context().route('**/*', (route) => {
			const destination = new URL(route.request().url());
			return destination.origin === origin || !/^https?:$/.test(destination.protocol)
				? route.continue()
				: route.abort();
		});
		await page.goto(url('wp-admin/post-new.php?post_type=page&siteorigin_panels=1'), {
			waitUntil: 'domcontentloaded',
		});
		const id = Number(await page.locator('#post_ID').inputValue());
		const board = page.locator('[data-so-post] .sop-builder').first();
		await board.waitFor();
		await page.locator('#title').fill('Native WordPress preview');
		await board.getByRole('button', { name: 'Two columns', exact: true }).click();
		await board.locator('.sop-add-widget').first().click();
		const modal = page.locator('.sop-modal').last();
		await modal.locator('[data-so-widget="WP_Widget_Text"]').click();
		await modal
			.getByRole('textbox', { name: 'Title', exact: true })
			.fill('Footpaths near the coast');
		await modal
			.getByRole('textbox', { name: 'Text', exact: true })
			.fill('Preview the south-facing route.');
		await modal.locator('.sop-main-actions .sop-primary').click();
		const [popup] = await Promise.all([
			page.waitForEvent('popup'),
			page.locator('#post-preview').click(),
		]);
		await popup.waitForURL(/so_layout_preview=/, { timeout: 15000 });
		await popup.locator('.panel-layout').getByText('Footpaths near the coast').waitFor();
		assert.match(await popup.locator('.panel-layout').innerText(), /south-facing route/);
		assert.equal(await popup.locator('.panel-grid-cell').count(), 2);
		const draft = await page.evaluate(
			async (postId) =>
				window.wp.apiFetch({ path: '/wp/v2/pages/' + postId + '?context=edit' }),
			id,
		);
		assert.ok(['draft', 'auto-draft'].includes(draft.status), draft.status);
		assert.doesNotMatch(draft.content.raw, /Footpaths near the coast/);
		await popup.close();
	},
);
