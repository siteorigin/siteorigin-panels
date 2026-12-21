import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip } from './browser/session.mjs';
import { draft, gutenberg, insert } from './browser/editor-page.mjs';

test(
	'The WordPress language pack translates PHP, editor controls, plurals and reordered values',
	{
		skip:
			skip ||
			(process.env.WP_TEST_FRENCH_PACK !== '1' &&
				'Install the test translation pack and use fr_FR.'),
		timeout: 70000,
	},
	async (t) => {
		const page = await session(t);
		const classic = await draft(page);
		const title = page.locator('#siteorigin-panels-metabox .hndle').first();
		assert.equal((await title.textContent()).trim(), 'Créateur de pages');
		async function verify(board) {
			await board
				.locator('.sop-toolbar button')
				.filter({ hasText: 'Ajouter une ligne' })
				.first()
				.waitFor();
			const labels = await page.evaluate(() => {
				const { _n, __, sprintf } = wp.i18n;
				const domain = 'siteorigin-panels';
				return [
					...[0, 1, 2].map((n) => sprintf(_n('%d row', '%d rows', n, domain), n)),
					sprintf(__('Resize columns %1$d and %2$d', domain), 2, 3),
				];
			});
			assert.deepEqual(labels, [
				'0 ligne',
				'1 ligne',
				'2 lignes',
				'Redimensionner les colonnes 3 et 2',
			]);
		}
		await verify(classic);
		const block = await gutenberg(page);
		await insert(page);
		await block.waitFor();
		assert.equal(
			await page.evaluate(
				() => wp.blocks.getBlockType('siteorigin-panels/layout-block').title,
			),
			'Mise en page SiteOrigin',
		);
		await verify(block);
	},
);
