/**
 * Run separately on a disposable site with both companions installed. Include
 * Premium 1, where Classic and Gutenberg both submit the original meta box.
 */
import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { cli, localSite } from '../browser/editor-cli.mjs';
import { classic, gutenberg, open, saveBlock, saveClassic } from '../browser/editor-page.mjs';
import { session, skip } from '../browser/session.mjs';

const documentKey = 'siteorigin_premium_meta';
const options = {
	custom_body_class: { body_class: 'trail-guide' },
	toggle_visibility: { target: 'none', action: 'show' },
	test_extension: { notes: 'Translated on the coast', opaque: false },
};
const layout = {
	grids: [{ cells: 1 }],
	grid_cells: [{ grid: 0, index: 0, weight: 1 }],
	widgets: [
		{
			panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0, id: 0 },
			title: 'Tide times',
			text: 'Follow the rock pools at low tide.',
		},
	],
	test_extension: { guide: 'Ferry', options: [0, false, ''] },
};
const identity = 'shore-block';
const paragraph = '<!-- wp:paragraph --><p>Walking routes</p><!-- /wp:paragraph -->';
const block =
	'<!-- wp:siteorigin-panels/layout-block ' +
	JSON.stringify({ panelsData: layout, builder_id: identity }) +
	' /-->';

function fixture(t, blocks) {
	const site = localSite(
		"'home'=>untrailingslashit(home_url()),'builder'=>SITEORIGIN_PANELS_VERSION,'bundle'=>SOW_BUNDLE_VERSION,'premium'=>SITEORIGIN_PREMIUM_VERSION,",
	);
	assert.equal(site.home, site.url);
	assert.match(site.builder, /^3\./);
	assert.match(site.bundle, /^[12]\./);
	t.diagnostic([site.builder, site.bundle, site.premium].join(' / '));
	const marker = 'Coastal walks ' + randomUUID();
	const id = cli(
		'post',
		'create',
		'--post_type=page',
		'--post_status=draft',
		'--post_title=' + marker,
		'--post_content=' + (blocks ? paragraph + '\n\n' + block : ''),
		'--porcelain',
	);
	assert.match(id, /^[1-9][0-9]*$/);
	t.after(() => {
		const post = JSON.parse(
			cli('post', 'get', id, '--fields=post_status,post_title', '--format=json'),
		);
		assert.equal(post.post_status, 'draft');
		assert.equal(post.post_title, marker);
		cli('post', 'delete', id, '--force');
	});
	function meta(key, value) {
		cli('post', 'meta', 'update', id, key, JSON.stringify(value), '--format=json');
	}
	meta(documentKey, options);
	if (!blocks) meta('panels_data', layout);
	const reader = fileURLToPath(new URL('./document-read.php', import.meta.url));
	const read = () => JSON.parse(cli('eval-file', reader, id, marker));
	return { id: Number(id), read, sidebar: blocks && /^2\./.test(site.premium) };
}

async function bodyClasses(page, { id, sidebar }, blocks) {
	if (blocks) await gutenberg(page, id);
	else {
		await open(page, 'post.php?post=' + id + '&action=edit&siteorigin_panels=1');
		await classic(page).waitFor();
	}
	const panel = page.locator(sidebar ? '.soprem-sidebar' : '#siteorigin_premium_metabox');
	await panel.waitFor({ state: 'attached' });
	if (blocks && !sidebar && !(await panel.isVisible())) {
		const toggle = page.getByRole('button', { name: 'Meta Boxes', exact: true });
		if ((await toggle.isVisible()) && (await toggle.getAttribute('aria-expanded')) !== 'true')
			await toggle.press('Enter');
	}
	const header = panel.locator(sidebar ? 'h2 button' : '.handlediv').first();
	if ((await header.isVisible()) && (await header.getAttribute('aria-expanded')) === 'false')
		await header.click();
	const field = panel
		.locator('input[name$="[body_classes]"]')
		.or(panel.getByRole('textbox', { name: /Body Classes/i, includeHidden: true }))
		.first();
	// A closed section can mount its fields only after the first click.
	await panel
		.locator('summary, input[name$="[body_classes]"]')
		.first()
		.waitFor({ state: 'attached' });
	// Legacy tabs and React fieldsets expose the same option differently.
	const tab = panel
		.locator('.siteorigin-widget-field-type-tabs li:visible')
		.filter({ hasText: /Advanced/ })
		.first();
	if (await tab.isVisible()) await tab.click();
	for (const name of [/^Advanced$/, /^Body Class/]) {
		const link = panel.locator('summary').filter({ hasText: name }).first();
		if ((await link.isVisible()) && !(await link.evaluate((e) => e.parentElement.open)))
			await link.click();
	}
	const section = panel
		.locator(
			'.siteorigin-widget-field-custom_body_class .siteorigin-widget-section-visible:visible,.siteorigin-widget-field-custom_body_class > label:visible',
		)
		.first();
	if (!(await field.isVisible()) && (await section.isVisible())) await section.click();
	await field.waitFor();
	return field;
}

for (const blocks of [false, true]) {
	test(
		(blocks ? 'Gutenberg' : 'Classic') +
			' saves and clears a Premium class without discarding dormant fields',
		{
			skip:
				skip ||
				(process.env.WP_TEST_DOCUMENT_CONTROLS !== '1' &&
					'Enable WP_TEST_DOCUMENT_CONTROLS on a disposable site.'),
			timeout: 120000,
		},
		async (t) => {
			const doc = fixture(t, blocks);
			const original = doc.read();
			assert.deepEqual(original.settings, options);
			const page = await session(t, {
				viewport: { width: 1470, height: 988 },
				reducedMotion: 'reduce',
			});
			let field = await bodyClasses(page, doc, blocks);
			assert.equal(await field.inputValue(), '');
			assert.deepEqual(doc.read(), original);
			for (const value of ['day-walk sunrise', '']) {
				await field.fill(value);
				await field.blur();
				const text = value ? 'Walking routes along the coast' : 'A walk from the harbor';
				if (blocks) {
					await page.evaluate((content) => {
						const first = wp.data.select('core/block-editor').getBlocks()[0];
						wp.data
							.dispatch('core/block-editor')
							.updateBlockAttributes(first.clientId, { content });
					}, text);
					assert.equal(await saveBlock(page), doc.id);
					await page.waitForFunction(() => !wp.data.select('core/editor').isSavingPost());
				} else {
					assert.equal(await saveClassic(page), doc.id);
				}
				const saved = doc.read();
				const { settings } = saved;
				assert.deepEqual(settings.custom_body_class, {
					...options.custom_body_class,
					body_classes: value,
				});
				assert.deepEqual(settings.test_extension, options.test_extension);
				for (const [key, v] of Object.entries(options.toggle_visibility))
					assert.equal(settings.toggle_visibility[key], v);
				if (blocks) {
					assert.ok(saved.html.includes(text));
					assert.equal(saved.blocks.length, 1);
					assert.equal(saved.blocks[0].attrs.builder_id, identity);
				}
				const data = blocks ? saved.blocks[0].attrs.panelsData : saved.layout;
				assert.deepEqual(data.test_extension, layout.test_extension);
				assert.equal(data.widgets[0].text, layout.widgets[0].text);
				field = await bodyClasses(page, doc, blocks);
				assert.equal(await field.inputValue(), value);
				assert.deepEqual(doc.read(), saved);
			}
		},
	);
}
