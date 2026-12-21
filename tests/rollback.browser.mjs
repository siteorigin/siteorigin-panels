import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip, url } from './browser/session.mjs';
import { blockName, post } from './browser/editor-page.mjs';

test(
	'An administrator can prepare a mixed draft for Page Builder 2 and restore the exact original',
	{ skip, timeout: 60000 },
	async (t) => {
		const page = await session(t);
		await page.goto(url('wp-admin/post-new.php?post_type=page'), {
			waitUntil: 'domcontentloaded',
		});
		await page.waitForFunction(() => !!window.wp?.apiFetch);
		const draft = await page.evaluate(async (name) => {
			const panelsData = {
				grids: [{ cells: 1 }],
				grid_cells: [{ grid: 0, weight: 1 }],
				widgets: [
					{
						panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0 },
						text: 'Coastal path • Cape Town',
						visual: true,
					},
				],
			};
			const block = '<!-- wp:' + name + ' ' + JSON.stringify({ panelsData }) + ' /-->';
			const neighbor = '<!-- wp:paragraph --><p>Sunrise</p><!-- /wp:paragraph -->';
			return wp.apiFetch({
				path: '/wp/v2/pages',
				method: 'POST',
				data: {
					title: 'SiteOrigin downgrade test',
					status: 'draft',
					content: neighbor + '\n\n' + block,
				},
			});
		}, blockName);
		const id = draft.id;
		assert.equal(draft.status, 'draft');
		try {
			const initial = (await post(page, id)).content.raw;
			assert.match(initial, /class="so-content"/);
			const tools = await session(t);
			await tools.goto(url('wp-admin/tools.php?page=siteorigin-panels-convert&post=' + id));
			const click = async (label) => {
				const section = tools.locator('details.so-rollback');
				await section.locator('summary').click();
				await Promise.all([
					tools.waitForNavigation({ waitUntil: 'domcontentloaded' }),
					section.getByRole('button', { name: label, exact: true }).click(),
				]);
				assert.ok(tools.url().includes('so_rollback_count=1'));
			};
			await click('Prepare for Page Builder 2');
			const prepared = (await post(page, id)).content.raw;
			assert.doesNotMatch(prepared, /class="so-content"/);
			assert.ok(prepared.includes('<p>Sunrise</p>') && prepared.includes('Coastal path'));
			assert.ok(prepared.trimEnd().endsWith('/-->'));
			await click('Restore readable copies');
			const restored = await post(page, id);
			assert.equal(restored.content.raw, initial);
			assert.equal(restored.status, 'draft');
			await tools.close();
		} finally {
			await page.evaluate(
				(id) =>
					wp.apiFetch({ path: '/wp/v2/pages/' + id + '?force=true', method: 'DELETE' }),
				id,
			);
		}
	},
);

const { WP_RELEASE_CLASSIC_DRAFT: classic, WP_RELEASE_BLOCK_DRAFT: block } = process.env;
test(
	'Page Builder 2 can reopen conversion drafts edited in Page Builder 3',
	{
		skip:
			skip ||
			(!(classic && block) &&
				'Supply upgrade draft IDs after preparing and installing both previous releases.'),
		timeout: 60000,
	},
	async (t) => {
		const page = await session(t);
		for (const id of [classic, block]) assert.match(id, /^[1-9]\d*$/);
		await page.goto(url('wp-admin/post.php?post=' + block + '&action=edit'));
		await page.waitForFunction(
			() => window.wp?.data?.select('core/block-editor')?.getBlocks?.().length,
		);
		const result = await page.evaluate(() => {
			const state = wp.data.select('core/block-editor').getBlocks()[0];
			return {
				name: state.name,
				valid: state.isValid,
				doc: state.attributes.panelsData,
				dirty: wp.data.select('core/editor').isEditedPostDirty(),
			};
		});
		assert.equal(result.name, blockName);
		assert.equal(result.valid, true);
		assert.equal(result.dirty, false);
		assert.ok(result.doc.widgets.some((w) => w.text === 'Explore the dunes'));
		await page.goto(
			url('wp-admin/post.php?post=' + classic + '&action=edit&siteorigin_panels=1'),
		);
		const input = page.locator('[name="panels_data"]').first();
		await input.waitFor({ state: 'attached' });
		const other = JSON.parse(await input.inputValue());
		assert.equal(other.widgets.length, result.doc.widgets.length);
		assert.ok(other.widgets.some((w) => w.text === 'Explore the dunes'));
	},
);
