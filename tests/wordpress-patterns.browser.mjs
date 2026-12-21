import { test } from 'node:test';
import assert from 'node:assert/strict';
import { session, skip, url } from './browser/session.mjs';

test(
	'WordPress inserts the SiteOrigin patterns as editable layouts with portable content',
	{ skip, timeout: 90000 },
	async (t) => {
		const page = await session(t);
		await page.goto(url('wp-admin/post-new.php?post_type=page&block-editor=1'), {
			waitUntil: 'domcontentloaded',
		});
		await page.waitForFunction(
			() =>
				window.wp?.data?.select('core/editor')?.getCurrentPostId() &&
				wp.blocks.getBlockType('siteorigin-panels/layout-block'),
		);
		const check = await page.evaluate(async () => {
			const editor = wp.data.select('core/editor');
			const canvas = wp.data.select('core/block-editor');
			const id = editor.getCurrentPostId();
			const patterns = canvas.getSettings().__experimentalBlockPatterns;
			const listed = patterns?.some((p) => p.name === 'siteorigin-panels/feature')
				? patterns
				: await wp.apiFetch({ path: '/wp/v2/block-patterns/patterns' });
			const starters = listed.filter((p) => p.name.startsWith('siteorigin-panels/'));
			const examples = starters
				.flatMap((p) => wp.blocks.parse(p.content))
				.filter((block) => block.name === 'siteorigin-panels/layout-block');
			wp.data.dispatch('core/editor').editPost({ title: 'Native SiteOrigin patterns' });
			wp.data.dispatch('core/block-editor').resetBlocks(examples);
			await wp.data.dispatch('core/editor').savePost();
			const stored = await wp.apiFetch({ path: '/wp/v2/pages/' + id + '?context=edit' });
			const blocks = wp.blocks.parse(stored.content.raw);
			return {
				id,
				names: starters.map((p) => p.name).sort(),
				inserted: examples.length,
				status: stored.status,
				valid: blocks.filter(
					(block) => block.isValid && block.attributes.panelsData?.widgets?.length > 0,
				).length,
				portable:
					stored.content.raw.includes('A quieter coast') &&
					stored.content.raw.includes('Mara Reyes') &&
					stored.content.raw.includes('so-content-row'),
			};
		});
		assert.equal(check.status, 'draft');
		assert.deepEqual(
			check.names,
			['event', 'feature', 'profile', 'services'].map((key) => 'siteorigin-panels/' + key),
		);
		assert.equal(check.inserted, 4);
		assert.equal(check.valid, 4);
		assert.ok(check.portable);
		await page.goto(url('wp-admin/post.php?post=' + check.id + '&action=edit'), {
			waitUntil: 'domcontentloaded',
		});
		await page.waitForFunction(
			() => window.wp?.data?.select('core/block-editor')?.getBlocks()?.length === 4,
		);
		const blocks = await page.evaluate(() =>
			wp.data
				.select('core/block-editor')
				.getBlocks()
				.map((block) => [
					block.name,
					block.isValid,
					block.attributes.panelsData.widgets.length,
				]),
		);
		assert.equal(
			blocks.every(
				([name, valid, count]) =>
					name === 'siteorigin-panels/layout-block' && valid && count > 1,
			),
			true,
		);
		await page.evaluate(async (id) => {
			if (wp.data.select('core/editor').getCurrentPostId() !== id) return;
			const current = await wp.apiFetch({ path: '/wp/v2/pages/' + id + '?context=edit' });
			if (current.status === 'draft' && current.title.raw === 'Native SiteOrigin patterns')
				await wp.apiFetch({ path: '/wp/v2/pages/' + id + '?force=true', method: 'DELETE' });
		}, check.id);
	},
);
test(
	'Classic upload, layout export and style controls work through WordPress AJAX',
	{ skip, timeout: 60000 },
	async (t) => {
		const page = await session(t);
		await page.goto(url('wp-admin/post-new.php?post_type=page&siteorigin_panels=1'), {
			waitUntil: 'domcontentloaded',
		});
		await page.waitForFunction(
			() => window.SiteOriginPanelsConfig?.postId && window.panelsOptions?.ajaxurl,
		);
		const result = await page.evaluate(async () => {
			const send = async (action, fields) => {
				const body = new FormData();
				body.append('action', 'so_panels_' + action);
				body.append('postId', String(SiteOriginPanelsConfig.postId));
				for (const [key, value] of Object.entries(fields)) body.append(key, value);
				const res = await fetch(panelsOptions.ajaxurl, {
					method: 'POST',
					body,
					credentials: 'same-origin',
				});
				if (!res.ok) throw new Error(action + ' failed with HTTP ' + res.status);
				return res;
			};
			const text = 'Surf & sand, "a walk" and C:\\Trail';
			const doc = {
				name: 'My coastline',
				languages: { fr: {}, en: { 0: 'Coast' }, ar: [] },
				grids: [{ cells: 1 }],
				grid_cells: [{ grid: 0, weight: 1 }],
				widgets: [
					{
						text,
						title: '',
						filter: false,
						panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0 },
					},
				],
			};
			const download = await send('export_layout', {
				panels_export_data: JSON.stringify(doc),
			});
			const filename = download.headers.get('content-disposition');
			const exported = await download.json();
			const file = new File([JSON.stringify(JSON.stringify(exported))], 'saved.json', {
				type: 'application/json',
			});
			const uploaded = await (
				await send('import_layout', { panels_import_data: file })
			).json();
			const list = await (await send('layouts_query', { type: 'prebuilt' })).json();
			const styles = await (
				await send('style_form', { type: 'cell', 'style[background_image_size]': 'thumb' })
			).text();
			const dom = new DOMParser().parseFromString(styles, 'text/html');
			return {
				filename,
				exported: exported.widgets[0].text === text,
				imported: uploaded.widgets[0].text === text,
				exportedTypes: exported.languages,
				importedTypes: uploaded.languages,
				listed: Array.isArray(list.items),
				selected: dom.querySelector('select[name="style[background_image_size]"]')?.value,
			};
		});
		assert.match(result.filename, /my-coastline\.json/);
		assert.equal(result.exported, true);
		assert.equal(result.imported, true);
		assert.deepEqual(result.exportedTypes, { fr: {}, en: { 0: 'Coast' }, ar: [] });
		assert.deepEqual(result.importedTypes, result.exportedTypes);
		assert.equal(result.listed, true);
		assert.equal(result.selected, 'thumb');
	},
);
