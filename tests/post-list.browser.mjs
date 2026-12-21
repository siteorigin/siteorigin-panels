import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import test from 'node:test';
import { session, skip, url } from './browser/session.mjs';
import { blockName, classic, post } from './browser/editor-page.mjs';

test(
	'Quick Edit retains a grouped widget count and both choices for a new page',
	{ skip, timeout: 90000 },
	async (t) => {
		const page = await session(t);
		const title = 'Network draft ' + randomUUID();
		const list = url('wp-admin/edit.php?post_type=page&s=' + encodeURIComponent(title));
		const settings = url('wp-admin/options-general.php?page=siteorigin_panels');
		const openSettings = async () => {
			await page.goto(settings);
			await page.locator('[data-so-preferences] nav a[aria-current]').waitFor();
		};
		const choice = page.locator('#so-pref-use-classic');
		const count = page.locator('#so-pref-admin-widget-count');
		const update = async (useClassic, showCounts) => {
			await openSettings();
			await choice.setChecked(useClassic);
			await count.setChecked(showCounts);
			await page.locator('[data-so-preferences] #submit').click();
			await page.locator('[data-so-preferences] .notice-success').waitFor();
		};
		await openSettings();
		const before = [await choice.isChecked(), await count.isChecked()];
		const editor = await session(t);
		await editor.goto(url('wp-admin/post-new.php?post_type=page&block-editor=1'));
		await editor.waitForFunction(() => !!window.wp?.apiFetch);
		const id = await editor.evaluate(
			async ({ title, name }) => {
				const block =
					'<!-- wp:' +
					name +
					' ' +
					JSON.stringify({
						panelsData: {
							grids: [{ cells: 1 }],
							grid_cells: [{ grid: 0, weight: 1 }],
							widgets: [
								{
									panels_info: { grid: 0, cell: 0, class: 'WP_Widget_Text' },
									text: 'Sea spray',
									visual: true,
								},
							],
						},
					}) +
					' /-->';
				const content =
					'<!-- wp:group --><div class="wp-block-group">' +
					block +
					'\n\n' +
					block +
					'</div><!-- /wp:group -->';
				return (
					await wp.apiFetch({
						path: '/wp/v2/pages',
						method: 'POST',
						data: { title, content, status: 'draft' },
					})
				).id;
			},
			{ title, name: blockName },
		);
		try {
			const source = (await post(editor, id)).content.raw;
			await update(false, true);
			await page.goto(list);
			const row = page.locator('#post-' + id);
			const amount = row.locator('td.column-panels');
			await amount.waitFor();
			assert.equal((await amount.textContent()).trim(), '2 Widgets');
			await row.hover();
			await row.locator('.editinline').click();
			const inline = page.locator('#edit-' + id);
			await inline.locator('[name="post_title"]').fill(title + ' after edit');
			await inline.locator('button.save').click();
			await inline.waitFor({ state: 'detached' });
			assert.equal((await amount.textContent()).trim(), '2 Widgets');
			const after = await post(editor, id);
			assert.equal(after.title.raw, title + ' after edit');
			assert.equal(after.content.raw, source);
			assert.equal(after.status, 'draft');
			await page.locator('[data-so-new]').click();
			await classic(page).waitFor();
			assert.ok(page.url().includes('siteorigin-page-builder=1'));
			await update(true, false);
			await page.goto(list);
			assert.equal(await amount.count(), 0);
			await page.locator('[data-so-new]').click();
			await page.waitForFunction(
				() => !!window.wp?.data?.select('core/editor')?.getCurrentPostId?.(),
			);
			assert.ok(page.url().includes('block-editor=1'));
		} finally {
			await editor.evaluate(
				(id) =>
					wp.apiFetch({ path: '/wp/v2/pages/' + id + '?force=true', method: 'DELETE' }),
				id,
			);
			await update(...before);
		}
	},
);
