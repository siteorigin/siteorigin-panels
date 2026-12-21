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
