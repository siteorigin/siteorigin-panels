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
test(
	'A saved image that becomes restricted can be reviewed only in a new draft',
	{ skip, timeout: 65000 },
	async (t) => {
		const owner = await session(t);
		await owner.goto(url('wp-admin/post-new.php?post_type=page'), {
			waitUntil: 'domcontentloaded',
		});
		await owner.waitForFunction(() => !!window.wp?.apiFetch);
		const visit = await owner.context().newPage();
		const remove = [];
		const api = (path, data) =>
			owner.evaluate(
				({ path, data }) => wp.apiFetch({ path: '/wp/v2/' + path, method: 'POST', data }),
				{ path, data },
			);
		try {
			const attachment = await owner.evaluate(async (source) => {
				const file = await fetch(source);
				if (!file.ok) throw new Error('The test requires a local WordPress image.');
				const body = new FormData();
				body.append('file', await file.blob(), 'siteorigin-coastal-marker.png');
				return wp.apiFetch({ path: '/wp/v2/media', method: 'POST', body });
			}, url('wp-includes/images/media/default.png'));
			remove.push('media/' + attachment.id);
			const doc = {
				grids: [{ cells: 1 }],
				grid_cells: [{ grid: 0, weight: 1 }],
				widgets: [
					{
						panels_info: { class: 'WP_Widget_Media_Image', grid: 0, cell: 0 },
						attachment_id: attachment.id,
						alt: 'Coastal marker',
					},
					{
						panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0 },
						text: 'The sandbanks are visible at low tide.',
					},
				],
			};
			const draft = await api('pages', {
				title: 'Harbour image review',
				content:
					'<!-- wp:' + blockName + ' ' + JSON.stringify({ panelsData: doc }) + ' /-->',
				status: 'draft',
			});
			remove.push('pages/' + draft.id);
			const original = (await post(owner, draft.id)).content.raw;
			assert.match(original, /<img\b/);
			const parent = await api('pages', { title: 'Winter walk', status: 'private' });
			remove.push('pages/' + parent.id);
			await api('media/' + attachment.id, { post: parent.id });
			const report = 'wp-admin/tools.php?page=siteorigin-panels-convert&so_copies=1&after=';
			await visit.goto(url(report + String(draft.id - 1)));
			const row = visit
				.locator('tbody tr')
				.filter({ hasText: '#' + draft.id + ' Harbour image review' });
			assert.match(await row.innerText(), /media that is now restricted/);
			assert.doesNotMatch(await row.innerText(), /coastal-marker|Winter walk/);
			await Promise.all([
				visit.waitForNavigation({ waitUntil: 'domcontentloaded' }),
				row.getByRole('link', { name: 'Review page', exact: true }).click(),
			]);
			const control = visit.locator('#so-recover-media');
			assert.equal(await control.locator('input[name="in_place"]').count(), 0);
			assert.equal(await visit.locator('option[value="refresh"]').count(), 0);
			await Promise.all([
				visit.waitForNavigation({ waitUntil: 'domcontentloaded' }),
				control.getByRole('button', { name: /media copy in a new draft/ }).click(),
			]);
			const id = Number(new URL(visit.url()).searchParams.get('post'));
			assert.ok(id && id !== draft.id);
			remove.push('pages/' + id);
			const copy = await post(owner, id);
			assert.equal(copy.status, 'draft');
			assert.match(copy.content.raw, /sandbanks/);
			assert.doesNotMatch(copy.content.raw, /<img\b|siteorigin-coastal-marker/);
			assert.ok(copy.content.raw.includes('"attachment_id":' + attachment.id));
			assert.equal((await post(owner, draft.id)).content.raw, original);
		} finally {
			await visit.close();
			for (const path of remove.reverse())
				await owner.evaluate(
					(path) =>
						wp.apiFetch({ path: '/wp/v2/' + path + '?force=true', method: 'DELETE' }),
					path,
				);
		}
	},
);
