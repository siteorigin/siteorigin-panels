/**
 * Exercise real WordPress entity boundaries. Every record is new and deleted
 * by its returned REST ID, including the disposable draft page.
 */
import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import { session } from './session.mjs';
import { apply, blockName, control, dialog, gutenberg, open, textbox } from './editor-page.mjs';

const collection = {
	wp_template: '/wp/v2/templates',
	wp_template_part: '/wp/v2/template-parts',
	wp_block: '/wp/v2/blocks',
	page: '/wp/v2/pages',
};
const command = process.platform === 'darwin' ? 'Meta+s' : 'Control+s';
const canvas = (page) => page.frameLocator('iframe[name="editor-canvas"]').first();
const boards = (page) => canvas(page).locator('[data-so-editor="block"]');

function layout(title) {
	return [
		blockName,
		{
			builder_id: 'route',
			panelsData: {
				grids: [{ cells: 1 }],
				grid_cells: [{ grid: 0, index: 0, weight: 1 }],
				widgets: [
					{
						title,
						text: 'A field note.',
						filter: true,
						panels_info: {
							class: 'WP_Widget_Text',
							grid: 0,
							cell: 0,
							id: 0,
							widget_id: 'trail-example',
						},
					},
				],
			},
		},
	];
}

function fixtures(page) {
	const created = [];
	const suffix = randomUUID().slice(0, 10);
	async function add(type, name, entries, fields = {}) {
		const slug = 'so-test-' + type.replaceAll('_', '-') + '-' + suffix;
		const title = name + ' ' + suffix;
		const path = collection[type];
		const record = await page.evaluate(
			async ({ type, path, slug, title, entries, fields }) => {
				const blocks = entries.map(([name, attrs]) => wp.blocks.createBlock(name, attrs));
				const data = {
					...(type === 'page' ? { status: 'draft' } : { status: 'publish', slug }),
					title,
					content: wp.blocks.serialize(blocks),
					...fields,
				};
				const saved = await wp.apiFetch({ path, method: 'POST', data });
				return {
					id: saved.id,
					type,
					slug,
					theme: saved.theme,
					title,
					path: path + '/' + saved.id,
				};
			},
			{ type, path, slug, title, entries, fields },
		);
		created.push(record);
		return record;
	}
	async function remove() {
		// Clear the edited entity before deleting it. Try all the owned
		// records even if a previous removal reports a WordPress error.
		await open(page, 'post-new.php?post_type=page&block-editor=1');
		const failures = await page.evaluate(async (records) => {
			const failed = [];
			for (const { id, path } of records) {
				try {
					await wp.apiFetch({ path: path + '?force=true', method: 'DELETE' });
				} catch (error) {
					failed.push([id, error.message]);
				}
			}
			return failed;
		}, created.reverse());
		assert.deepEqual(failures, [], 'Clean up temporary Site Editor records');
	}
	return { add, remove };
}

async function entityReady(page, record) {
	await page.waitForFunction(({ type, id }) => {
		const editor = wp.data.select('core/editor');
		return (
			editor?.getCurrentPostType?.() === type &&
			String(editor.getCurrentPostId()) === String(id)
		);
	}, record);
	await page.locator('iframe[name="editor-canvas"]').first().waitFor();
}
async function editSite(page, record) {
	await open(
		page,
		'site-editor.php?postType=' +
			record.type +
			'&postId=' +
			encodeURIComponent(record.id) +
			'&canvas=edit',
	);
	await entityReady(page, record);
}

async function preview(page, index, title) {
	const board = boards(page).nth(index);
	await board.frameLocator('iframe.sop-frame').getByText(title, { exact: true }).waitFor();
	return board;
}

async function assertSaved(page, record, title) {
	const result = await page.evaluate(
		async ({ path, name }) => {
			const saved = await wp.apiFetch({ path: path + '?context=edit' });
			const entries = wp.blocks
				.parse(saved.content.raw)
				.filter((entry) => entry.name === name);
			const block = entries[0];
			return {
				total: entries.length,
				valid: block?.isValid,
				owner: saved.status,
				builder: block?.attributes.builder_id,
				title: block?.attributes.panelsData?.widgets[0].title,
				content: block?.attributes.soFallback || '',
			};
		},
		{ path: record.path, name: blockName },
	);
	assert.equal(result.total, 1);
	assert.equal(result.valid, true);
	assert.equal(result.owner, record.type === 'page' ? 'draft' : 'publish');
	assert.equal(result.builder, 'route');
	assert.equal(result.title, title);
	assert.ok(
		result.content.includes(title) && result.content.includes('A field note.'),
		'The portable copy includes the latest widget',
	);
}

async function change(page, record, index, previous, next, mode = 'board') {
	const board = await preview(page, index, previous);
	if (mode === 'inline') {
		await board.frameLocator('iframe.sop-frame').locator('[data-so-edit="0"]').click();
	} else {
		await board.locator('.sop-preview-edit').click();
		await board.locator('.sop-card-main').click();
	}
	assert.equal(await textbox(page, 'Title').inputValue(), previous);
	if (record.type === 'wp_template' || record.type === 'wp_template_part')
		assert.equal(
			await dialog(page).getByRole('checkbox', { name: 'Save all changes now' }).count(),
			0,
		);
	await textbox(page, 'Title').fill(next);
	if (mode === 'template') {
		// The post editor is still bootstrapped with a numeric page ID.
		// The separately edited template must not claim that page.
		await control(dialog(page), 'Preview').click();
		await dialog(page)
			.frameLocator('iframe.sop-frame')
			.getByText(next, { exact: true })
			.waitFor();
	}
	await apply(page);
	// No layout response, timer or reopened dialog between Apply and Save.
	await page.keyboard.press(command);
	await page.waitForFunction(({ type, id }) => {
		const editor = wp.data.select('core/editor');
		const entities = wp.data.select('core');
		return (
			!editor.isSavingPost() &&
			!entities.isSavingEntityRecord('postType', type, id) &&
			!entities.hasEditsForEntityRecord('postType', type, id)
		);
	}, record);
	await assertSaved(page, record, next);
}

async function editOriginal(page, template, record, wrapper) {
	await editSite(page, template);
	await canvas(page)
		.locator('[data-type="' + wrapper + '"]')
		.first()
		.click();
	await control(page, 'Edit original').first().click();
	await entityReady(page, record);
}

export async function checkSiteEditor(t) {
	assert.ok(
		['localhost', '127.0.0.1', '[::1]'].includes(new URL(process.env.WP_BASE_URL).hostname),
		'Use a local disposable WordPress site',
	);
	const page = await session(t);
	const previews = [];
	page.on('request', (request) => {
		if (!/siteorigin-panels(?:%2f|\/)v3(?:%2f|\/)preview\b/i.test(request.url())) return;
		const { postId, panelsData } = request.postDataJSON();
		previews.push([panelsData?.widgets?.[0]?.title, postId]);
	});
	await gutenberg(page);
	await page.addLocatorHandler(
		page.locator('.components-modal__screen-overlay .components-guide:visible').first(),
		() => page.keyboard.press('Escape'),
	);
	const fixture = fixtures(page);
	try {
		const part = await fixture.add(
			'wp_template_part',
			'Route header',
			[layout('Header notes')],
			{ area: 'header' },
		);
		const pattern = await fixture.add('wp_block', 'Shared route', [layout('Shared notes')]);
		const template = await fixture.add('wp_template', 'Route template', [
			['core/template-part', { slug: part.slug, theme: part.theme, area: 'header' }],
			layout('Template notes'),
			['core/post-content', {}],
			['core/block', { ref: pattern.id }],
		]);
		const entry = await fixture.add('page', 'Route draft', [layout('Page notes')], {
			template: template.slug,
		});
		await editSite(page, template);
		await preview(page, 0, 'Header notes');
		await preview(page, 2, 'Shared notes');
		await change(page, template, 1, 'Template notes', 'New template notes', 'inline');
		await editSite(page, part);
		await change(page, part, 0, 'Header notes', 'New header notes');
		await editOriginal(page, template, part, 'core/template-part');
		await change(page, part, 0, 'New header notes', 'Header from template');
		await editOriginal(page, template, pattern, 'core/block');
		await change(page, pattern, 0, 'Shared notes', 'Shared from template');
		await editSite(page, entry);
		await change(page, entry, 0, 'Page notes', 'Page from site editor');

		// Reopen the assigned template through the post sidebar. Changes
		// belong to the template and must not overwrite the underlying draft.
		await gutenberg(page, entry.id);
		await preview(page, 0, 'Page from site editor');
		await control(page, 'Template: ' + template.title).click();
		await page
			.locator('button:visible')
			.filter({ hasText: /^Edit$/ })
			.last()
			.click();
		await entityReady(page, template);
		await change(page, template, 1, 'New template notes', 'Template from page', 'template');
		assert.ok(previews.some(([title, id]) => title === 'Template from page' && id === 0));
		await assertSaved(page, entry, 'Page from site editor');
		await assertSaved(page, pattern, 'Shared from template');
		await assertSaved(page, part, 'Header from template');

		await editSite(page, template);
		await preview(page, 0, 'Header from template');
		await preview(page, 1, 'Template from page');
		await preview(page, 2, 'Shared from template');
		assert.equal(await boards(page).count(), 3);
		assert.ok(previews.some(([title, id]) => title === 'Shared notes' && id === 0));
		assert.ok(previews.some(([title, id]) => title === 'Page notes' && id === entry.id));
		assert.ok(
			previews.every(([, id]) => [0, entry.id, pattern.id].includes(id)),
			'Never send a template slug as a post ID',
		);
	} finally {
		await fixture.remove();
	}
}
