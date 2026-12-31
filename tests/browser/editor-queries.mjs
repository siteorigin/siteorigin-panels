import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip, url } from './session.mjs';
import {
	control,
	dialog,
	textbox,
	apply,
	layout,
	open,
	draft,
	saveClassic,
	gutenberg,
	getBlocks,
	insert,
	saveBlock,
} from './editor-page.mjs';

test(
	'Post Loop finds real posts and terms, then keeps the chosen query after each editor saves',
	{ skip, timeout: 90000 },
	async (t) => {
		const page = await session(t);
		const loop = 'SiteOrigin_Panels_Widgets_PostLoop';
		for (const block of [false, true]) {
			let board = block ? await gutenberg(page) : await draft(page);
			if (block) await insert(page);
			const sample = await page.evaluate(async () => {
				const items = await wp.apiFetch({
					path: '/wp/v2/posts?status=publish&per_page=8&_fields=id,title,categories',
				});
				const item = items.find(
					(entry) => entry.title.rendered && entry.categories?.length,
				);
				if (!item) return null;
				const category = await wp.apiFetch({
					path: '/wp/v2/categories/' + item.categories[0],
				});
				const text = document.createElement('textarea');
				text.innerHTML = item.title.rendered.replace(/</g, '&lt;');
				return {
					id: String(item.id),
					title: text.value,
					term: category.name,
					slug: category.slug,
				};
			});
			await control(board, 'One column').click();
			await board.locator('.sop-add-widget').click();
			await dialog(page)
				.locator('[data-so-widget="' + loop + '"]')
				.click();
			const modal = dialog(page);
			await textbox(page, 'Title').fill('A collection of walks');
			const choice = (name) => modal.getByRole('combobox', { name, exact: true });
			await choice('Template').selectOption('');
			await modal.getByRole('checkbox', { name: 'Follow the more tag' }).check();
			await textbox(page, 'Posts per page').fill('4');
			await choice('Order by').selectOption('ID');
			await choice('Order').selectOption('ASC');
			await choice('Sticky posts').selectOption('ignore');
			if (sample) {
				await modal.getByText('Include or exclude posts', { exact: true }).click();
				const search = (name) => modal.getByRole('searchbox', { name, exact: true });
				await search('Find posts by title').fill(sample.title);
				const row = modal
					.locator('.sop-loop-results li')
					.filter({ hasText: '#' + sample.id })
					.first();
				await row.getByText('Exclude', { exact: true }).click();
				assert.equal(await textbox(page, 'Excluded post IDs').inputValue(), sample.id);
				await row.getByText('Include', { exact: true }).click();
				assert.equal(await textbox(page, 'Excluded post IDs').inputValue(), '');
				assert.equal(await textbox(page, 'Included post IDs').inputValue(), sample.id);
				await modal.getByText('Categories, tags and authors', { exact: true }).click();
				await choice('Taxonomy').selectOption('category');
				await search('Find terms').fill(sample.term);
				await modal
					.locator('.sop-loop-results li')
					.filter({ hasText: sample.term })
					.first()
					.getByText('Select', { exact: true })
					.click();
				assert.equal(
					await textbox(page, 'Taxonomy terms').inputValue(),
					'category:' + sample.slug,
				);
			}
			await apply(page);
			await modal.waitFor({ state: 'hidden' });
			const id = block ? await saveBlock(page) : await saveClassic(page);
			if (sample) {
				await page.goto(url('?page_id=' + id + '&preview=true'), { waitUntil: 'load' });
				await page.getByText('A collection of walks', { exact: true }).first().waitFor();
				await page
					.locator('.so-panel article h3 a')
					.filter({ hasText: sample.title })
					.first()
					.waitFor();
			}
			if (block) board = await gutenberg(page, id);
			else await open(page, 'post.php?post=' + id + '&action=edit&siteorigin_panels=1');
			await board.waitFor();
			if (await board.locator('.sop-preview-edit').count())
				await board.locator('.sop-preview-edit').click();
			await board.locator('.sop-card-main').first().click();
			assert.equal(await textbox(page, 'Posts per page').inputValue(), '4');
			assert.equal(await choice('Order by').inputValue(), 'ID');
			assert.equal(await choice('Order').inputValue(), 'ASC');
			assert.equal(await choice('Sticky posts').inputValue(), 'ignore');
			assert.equal(
				await modal.getByRole('checkbox', { name: 'Follow the more tag' }).isChecked(),
				true,
			);
			const saved = block
				? (await getBlocks(page))[0].attributes.panelsData
				: await layout(page);
			const widget = saved.widgets[0];
			assert.equal(widget.template, '');
			if (sample) {
				assert.equal(String(widget.posts.post__in), sample.id);
				assert.equal(widget.posts.tax_query, 'category:' + sample.slug);
			}
			await control(modal, 'Cancel').click();
		}
	},
);

test(
	'Old Post Loop query formats, missing templates and custom metadata survive editing',
	{ skip, timeout: 65000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		const original = [
			{ post_type: 'page', posts_per_page: 6, orderby: 'ID', pagination_id: 23 },
			{ posts: 'post_type=post&posts_per_page=6&orderby=ID&custom=one%20two' },
			{
				posts: JSON.stringify({
					post_type: ['post'],
					posts_per_page: 6,
					orderby: 'ID',
					vendor: ['x'],
				}),
			},
			{
				posts: {
					posts_per_page: 2,
					orderby: 'ID',
					tax_query: [{ taxonomy: 'category', terms: [1, 2] }],
				},
				additional: 'posts_per_page=6&extra=ABC',
			},
			{
				posts: 'post_type=post&amp;posts_per_page=6&amp;orderby=post__in&amp;post__in=8%2C7&amp;custom=Rock%20%26%20Jazz',
			},
			{
				posts: {
					posts_per_page: 2,
					additional: 'orderby=ID&amp;posts_per_page=6&amp;vendor=one%20two',
				},
			},
		].map((item, id) => ({
			...item,
			template: 'old-loop.php',
			title: 'List ' + id,
			extra: { label: 'Café' },
			panels_info: { class: 'SiteOrigin_Panels_Widgets_PostLoop', id, grid: 0, cell: 0 },
		}));
		await page.evaluate(
			(widgets) =>
				window.soPanelsBuilderView.setData({
					grids: [{ cells: 1 }],
					grid_cells: [{ grid: 0, weight: 1 }],
					widgets,
				}),
			original,
		);
		for (let i = 0; i < original.length; i++) {
			await board.locator('.sop-card-main').nth(i).click();
			assert.equal(
				await dialog(page)
					.getByRole('combobox', { name: 'Template', exact: true })
					.inputValue(),
				'old-loop.php',
			);
			assert.equal(await textbox(page, 'Posts per page').inputValue(), '6');
			await textbox(page, 'Posts per page').fill('7');
			await apply(page);
		}
		await saveClassic(page);
		await board.locator('.sop-card-main').first().waitFor();
		const saved = (await layout(page)).widgets;
		assert.equal(saved[0].pagination_id, 23);
		assert.equal(saved[0].posts_per_page, 7);
		assert.equal(saved[1].posts, 'post_type=post&posts_per_page=7&orderby=ID&custom=one%20two');
		assert.deepEqual(JSON.parse(saved[2].posts), {
			...JSON.parse(original[2].posts),
			posts_per_page: 7,
		});
		assert.deepEqual(saved[3].posts, original[3].posts);
		assert.equal(saved[3].additional, 'posts_per_page=7&extra=ABC');
		assert.equal(saved[4].posts, original[4].posts.replace('page=6', 'page=7'));
		assert.deepEqual(saved[5].posts, {
			posts_per_page: 2,
			additional: 'orderby=ID&amp;posts_per_page=7&amp;vendor=one%20two',
		});
		for (const widget of saved) {
			assert.deepEqual(widget.extra, { label: 'Café' });
			assert.equal(widget.template, 'old-loop.php');
		}
	},
);
