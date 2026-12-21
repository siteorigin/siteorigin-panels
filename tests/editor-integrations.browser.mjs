/**
 * Additional checks for disposable sites prepared with the documented fixtures.
 * Run with the same local session variables as tests/editor.browser.mjs.
 */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip } from './browser/session.mjs';
import { gutenberg, post } from './browser/editor-page.mjs';

if (process.env.WP_LEGACY_LAYOUT_POST_ID)
	test(
		'An older layout appears only as a dismissible recovery link on a current block page',
		{ skip, timeout: 45000 },
		async (t) => {
			const id = Number(process.env.WP_LEGACY_LAYOUT_POST_ID);
			assert.ok(
				Number.isSafeInteger(id) && id > 0,
				'Set WP_LEGACY_LAYOUT_POST_ID to a page ID',
			);
			const page = await session(t);
			await gutenberg(page, id);
			const source = (await post(page, id)).content.raw;
			const link = page.getByRole('link', { name: 'View recovery options' });
			await link.waitFor();
			const state = () =>
				page.evaluate(() => {
					const legacy = window.SiteOriginPanelsConfig.legacyLayout;
					const notices = wp.data
						.select('core/notices')
						.getNotices()
						.filter(({ id }) => id === 'siteorigin-panels-legacy-layout');
					return {
						url: legacy?.toolsUrl,
						notices: notices.map(({ actions, isDismissible }) => ({
							actions: actions.map(({ url }) => url),
							isDismissible,
						})),
						dirty: wp.data.select('core/editor').isEditedPostDirty(),
						blocks: wp.data
							.select('core/block-editor')
							.getBlocks()
							.map(({ name }) => name),
					};
				});
			const first = await state();
			assert.equal(first.dirty, false);
			assert.deepEqual(first.notices, [{ actions: [first.url], isDismissible: true }]);
			assert.equal(await link.getAttribute('href'), first.url);
			assert.equal(new URL(first.url).origin, new URL(page.url()).origin);
			assert.equal(new URL(first.url).searchParams.get('post'), String(id));
			assert.deepEqual(
				first.blocks,
				await page.evaluate(
					(html) => wp.blocks.parse(html).map(({ name }) => name),
					source,
				),
			);
			await link
				.locator('xpath=ancestor::*[.//button][1]')
				.getByRole('button', { name: /dismiss|close/i })
				.click();
			await link.waitFor({ state: 'detached' });
			await page.evaluate(() =>
				wp.data
					.dispatch('core/block-editor')
					.selectBlock(wp.data.select('core/block-editor').getBlockOrder()[0]),
			);
			assert.deepEqual(await state(), { ...first, notices: [] });
			assert.equal((await post(page, id)).content.raw, source);
		},
	);
