import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip, url } from './browser/session.mjs';
import { blockName, post } from './browser/editor-page.mjs';

for (const mixed of [false, true])
	test(
		'Review and refresh a readable draft with ' +
			(mixed ? 'two Layouts and a neighboring paragraph' : 'one dynamic Layout'),
		{ skip, timeout: 65000 },
		async (t) => {
			const owner = await session(t);
			await owner.goto(url('wp-admin/post-new.php?post_type=page'), {
				waitUntil: 'domcontentloaded',
			});
			await owner.waitForFunction(() => !!window.wp?.apiFetch);
			const neighbor = '<!-- wp:paragraph --><p>A different walk.</p><!-- /wp:paragraph -->';
			const draft = await owner.evaluate(
				async ({ name, neighbor, mixed }) => {
					const panelsData = {
						grids: [{ cells: 1 }],
						grid_cells: [{ grid: 0, weight: 1 }],
						widgets: [
							{
								panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0 },
								text: 'A quiet afternoon near the lagoon.',
							},
						],
					};
					const block =
						'<!-- wp:' + name + ' ' + JSON.stringify({ panelsData }) + ' /-->';
					return wp.apiFetch({
						path: '/wp/v2/pages',
						method: 'POST',
						data: {
							status: 'draft',
							title: 'Saved copy review — Sand & rock',
							content: mixed ? block + '\n\n' + neighbor + '\n\n' + block : block,
						},
					});
				},
				{ name: blockName, neighbor, mixed },
			);
			const ids = [draft.id];
			const home = 'wp-admin/tools.php?page=siteorigin-panels-convert';
			try {
				const page = await session(t);
				const go = async (target) =>
					Promise.all([
						page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
						target.click(),
					]);
				await page.goto(url(home + '&post=' + draft.id));
				const downgrade = page.locator('details.so-rollback');
				await downgrade.locator('summary').click();
				await go(downgrade.getByRole('button', { name: 'Prepare for Page Builder 2' }));
				const raw = (await post(owner, draft.id)).content.raw;
				assert.doesNotMatch(raw, /class="so-content"/);
				await page.goto(url(home));
				await go(page.getByRole('link', { name: 'Check saved copies', exact: true }));
				const view = new URL(page.url());
				assert.equal(view.searchParams.get('so_copies'), '1');
				view.searchParams.set('after', String(draft.id - 1));
				await page.goto(view.href);
				const row = page
					.locator('tbody tr')
					.filter({ hasText: '#' + draft.id + ' Saved copy review' });
				await row.waitFor();
				assert.match(await row.innerText(), /no readable HTML/);
				assert.doesNotMatch(await row.innerText(), /afternoon near the lagoon/);
				assert.equal((await post(owner, draft.id)).content.raw, raw);
				await go(row.getByRole('link', { name: 'Review page', exact: true }));
				const form = page.locator('#so-convert');
				if (mixed) {
					assert.equal(await form.locator('select[name="target"] option').count(), 1);
					assert.match(
						await page.locator('.wrap.so-preferences').innerText(),
						/2 rows.*2 widgets/,
					);
				}
				assert.equal(await form.locator('[name="in_place"]').isChecked(), false);
				await form.locator('select[name="target"]').selectOption('refresh');
				await go(form.getByRole('button', { name: 'Apply conversion', exact: true }));
				const location = new URL(page.url());
				assert.equal(location.searchParams.get('so_converted'), '1');
				const id = Number(location.searchParams.get('post'));
				assert.ok(id > 0 && id !== draft.id);
				const copy = await post(owner, id);
				assert.equal(copy.status, 'draft');
				assert.match(copy.title.raw, /Saved copy review/);
				ids.push(id);
				assert.equal(
					copy.content.raw.split('class="so-content"').length - 1,
					mixed ? 2 : 1,
				);
				if (mixed) assert.ok(copy.content.raw.includes('\n\n' + neighbor + '\n\n'));
				assert.match(copy.content.raw, /afternoon near the lagoon/);
				assert.equal((await post(owner, draft.id)).content.raw, raw);
				await page.close();
			} finally {
				for (const id of ids)
					await owner.evaluate(
						(id) =>
							wp.apiFetch({
								path: '/wp/v2/pages/' + id + '?force=true',
								method: 'DELETE',
							}),
						id,
					);
			}
		},
	);
