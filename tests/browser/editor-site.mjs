/**
 * Exercise real WordPress entity boundaries. Every record is new and deleted
 * by its returned REST ID, including the disposable draft page.
 */
import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import { mkdirSync, writeFileSync, rmSync } from 'node:fs';
import { join } from 'node:path';
import { cli, localSite } from './editor-cli.mjs';
import { session } from './session.mjs';
import {
	apply,
	blockName,
	control,
	dialog,
	getBlocks,
	gutenberg,
	open,
	saveBlock,
	textbox,
} from './editor-page.mjs';

const collection = {
	wp_template: '/wp/v2/templates',
	wp_template_part: '/wp/v2/template-parts',
	wp_block: '/wp/v2/blocks',
	page: '/wp/v2/pages',
};
const command = process.platform === 'darwin' ? 'Meta+s' : 'Control+s';
const canvas = (page) => page.frameLocator('iframe[name="editor-canvas"]').first();
const boards = (page) => canvas(page).locator('[data-so-editor="block"]');

export function layout(title) {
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

/** WordPress displays a synced pattern using context=view, then resolves
 * the editable record separately. Keep that second request pending so
 * the test sees an unsaved edit even on an otherwise fast local server. */
export async function whilePatternIsLoading(page, pattern, change, check) {
	assert.equal(pattern.type, 'wp_block');
	await page.evaluate(
		({ id, path, change }) => {
			const hold = new Promise((resolve) => {
				window.releasePatternRead = resolve;
			});
			// Pause delivery through WordPress's middleware. The browser
			// may cancel a network route as soon as Detach unmounts the
			// original block, before core can consume the response.
			wp.apiFetch.use(async (options, next) => {
				const result = await next(options);
				const url = new URL(options.url || options.path, document.baseURI);
				if (
					(!options.method || options.method === 'GET') &&
					(url.pathname.endsWith(path) || url.searchParams.get('rest_route') === path)
				)
					await hold;
				return result;
			});
			wp.data.dispatch('core').editEntityRecord('postType', 'wp_block', id, change);
		},
		{ id: pattern.id, path: pattern.path, change },
	);
	try {
		await check();
	} finally {
		await page.evaluate(() => window.releasePatternRead());
	}
}

export function editorRecords(page) {
	const created = [];
	const suffix = randomUUID().slice(0, 10);
	async function add(type, name, entries, fields = {}) {
		const slug = 'so-test-' + type.replaceAll('_', '-') + '-' + suffix + '-' + created.length;
		const title = name + ' ' + suffix;
		const path = collection[type];
		const record = await page.evaluate(
			async ({ type, path, slug, title, entries, fields }) => {
				const create = ([name, attrs, children]) =>
					wp.blocks.createBlock(name, attrs, children?.map(create));
				const blocks = entries.map(create);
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
	function restrictPattern(shared) {
		assert.ok(created.includes(shared) && shared.type === 'wp_block');
		assert.ok(Number.isSafeInteger(shared.id));
		assert.equal(
			cli(
				'eval',
				`
					$post=get_post(${shared.id});
					if(!$post || $post->post_type!=='wp_block' || $post->post_name!=='${shared.slug}')return;
					update_post_meta($post->ID,'siteorigin_premium_meta',array('toggle_visibility'=>array('target'=>'content','action'=>'hide')));
					echo 'hidden';
				`,
			),
			'hidden',
		);
	}

	return { add, remove, restrictPattern };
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
export async function editSite(page, record) {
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

/** WordPress 6.6 starts Site Editor pages in the locked template. A later
 * editor can start with the post alone. Check both states explicitly. */
async function pageMode(page, mode) {
	await page.waitForFunction(() => wp.data.select('core/editor').getCurrentTemplateId());
	await page.evaluate((mode) => {
		const editor = wp.data.select('core/editor');
		if (editor.getRenderingMode() !== mode)
			wp.data.dispatch('core/editor').setRenderingMode(mode);
	}, mode);
	await page.waitForFunction((mode) => {
		const entries = wp.data.select('core/block-editor').getBlocks();
		return (
			entries.length &&
			wp.data.select('core/editor').getRenderingMode() === mode &&
			entries.some((block) => block.name === 'core/post-content') ===
				(mode === 'template-locked')
		);
	}, mode);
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
	await saveSite(page, record);
	await assertSaved(page, record, next);
}

export async function saveSite(page, record) {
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
}

async function editAssignedTemplate(page, template) {
	const settings = control(page, 'Settings').first();
	const closed = (await settings.getAttribute('aria-pressed')) === 'false';
	try {
		// Gutenberg remembers a closed inspector across editor sessions.
		if (closed) await settings.click();
		const tab = page.getByRole('tab', { name: 'Page', exact: true });
		if ((await tab.isVisible()) && (await tab.getAttribute('aria-selected')) === 'false')
			await tab.click();
		const toggle = control(page, 'Template: ' + template.title);
		const previous = control(page, 'Template options');
		await toggle.or(previous).first().click();
		await page
			.locator('button:visible')
			.filter({ hasText: /^Edit( template)?$/ })
			.last()
			.click();
		await entityReady(page, template);
	} finally {
		if (closed && (await settings.getAttribute('aria-pressed')) === 'true')
			await settings.click();
	}
}

async function editOriginal(page, template, record, wrapper) {
	await editSite(page, template);
	await canvas(page)
		.locator('[data-type="' + wrapper + '"]')
		.first()
		.click();
	const action = control(page, 'Edit original');
	// WordPress 6.6 labels the template part toolbar action simply Edit.
	const edit =
		wrapper === 'core/template-part'
			? action.or(control(page.getByRole('toolbar'), 'Edit'))
			: action;
	await edit.first().click();
	await entityReady(page, record);
}

/** This fixture switches only an explicitly selected, disposable local
 * install. Cleanup is restricted to the UUID theme created here. */
function installFileTheme(t, site, direct, shared) {
	const theme = 'so-files-' + randomUUID();
	const root = join(site.root, theme);
	function fileLayout(title, id, extension) {
		const [name, attributes] = layout(title);
		attributes.builder_id = id;
		attributes.panelsData.extension = extension;
		return '<!-- wp:' + name + ' ' + JSON.stringify(attributes) + ' /-->';
	}
	const note = (text) => '<!-- wp:paragraph --><p>' + text + '</p><!-- /wp:paragraph -->';
	const pattern = theme + '/harbour';
	const body = [
		note('Harbour report'),
		fileLayout('Tide charts', 'direct', direct),
		note('Read the chart'),
	];
	mkdirSync(root);
	t.after(() => {
		const active = cli('option', 'get', 'stylesheet');
		if (active === theme) cli('theme', 'activate', site.previous);
		assert.equal(cli('option', 'get', 'stylesheet'), site.previous);
		cli(
			'eval',
			`
			$theme = '${theme}';
			$term = get_term_by( 'name', $theme, 'wp_theme' );
			if ( $term ) {
				$ids = get_posts( [
					'post_type'   => [ 'wp_template', 'wp_template_part', 'wp_global_styles' ],
					'post_status' => 'any',
					'numberposts' => -1,
					'fields'      => 'ids',
					'tax_query'   => [ [ 'taxonomy' => 'wp_theme', 'terms' => [ $term->term_id ] ] ],
				] );
				foreach ( $ids as $id ) {
					if ( ! wp_delete_post( $id, true ) ) WP_CLI::error( 'Could not remove a test template.' );
				}
				wp_delete_term( $term->term_id, 'wp_theme' );
			}
			delete_option( 'theme_mods_' . $theme );
		`,
		);
		rmSync(root, { recursive: true });
	});
	mkdirSync(join(root, 'templates'));
	mkdirSync(join(root, 'parts'));
	mkdirSync(join(root, 'patterns'));
	writeFileSync(join(root, 'style.css'), '/*\nTheme Name: SiteOrigin template test\n*/\n');
	writeFileSync(
		join(root, 'theme.json'),
		JSON.stringify({
			version: 3,
			templateParts: [{ name: 'header', title: 'Report header', area: 'header' }],
		}),
	);
	writeFileSync(join(root, 'templates/index.html'), '<!-- wp:post-content /-->');
	writeFileSync(
		join(root, 'patterns/harbour.php'),
		'<?php\n/**\n * Title: Harbour\n * Slug: ' +
			pattern +
			'\n */\n?>\n' +
			fileLayout('Pattern tide', 'shared', shared),
	);
	const template = [
		body[0],
		'<!-- wp:pattern ' + JSON.stringify({ slug: pattern }) + ' /-->',
		note('Morning tides'),
		...body.slice(1),
	];
	writeFileSync(join(root, 'templates/page.html'), template.join('\n\n'));
	writeFileSync(join(root, 'parts/header.html'), body.join('\n\n'));
	cli('theme', 'activate', theme);
	return theme;
}

/** Before the first save there is no corresponding wp_posts record.
 * A paragraph edit still writes the complete Layout through the REST API. */
export async function checkThemeFiles(t) {
	const site = localSite("'root' => get_theme_root(), 'previous' => get_stylesheet(),");
	assert.ok(site.theme, 'Use a local block theme');
	const direct = { all: { 0: 'Coast', 1: {} }, empty: {}, list: [], steps: [{}, { 0: [] }] };
	const shared = { tides: { 0: 'Harbour' }, note: {}, times: [] };
	const page = await session(t, { reducedMotion: 'reduce' });
	const theme = installFileTheme(t, site, direct, shared);
	await page.addLocatorHandler(
		page.locator('.components-modal__screen-overlay .components-guide:visible').first(),
		() => page.keyboard.press('Escape'),
	);
	for (const [type, slug] of [
		['wp_template', 'page'],
		['wp_template_part', 'header'],
	]) {
		const id = theme + '//' + slug;
		const record = { type, id };
		const hasPattern = type === 'wp_template';
		const read = (body) =>
			page.evaluate(
				async ({ path, name, body }) => {
					const saved = body === undefined ? await wp.apiFetch({ path }) : null;
					const blocks = wp.blocks.parse(saved?.content.raw ?? body);
					const current = wp.data.select('core/block-editor').getBlocks();
					const shape = (items) =>
						items.map((block) => {
							const attrs = block.attributes;
							if (block.name === name)
								return [attrs.builder_id, attrs.panelsData.extension];
							if (block.name === 'core/paragraph') return String(attrs.content);
							return block.name;
						});
					return {
						owner: saved?.source,
						id: saved?.wp_id,
						raw: shape(blocks),
						editor: shape(current),
					};
				},
				{ path: collection[type] + '/' + id + '?context=edit', name: blockName, body },
			);
		await editSite(page, record);
		await preview(page, 0, hasPattern ? 'Pattern tide' : 'Tide charts');
		if (hasPattern) await preview(page, 1, 'Tide charts');
		const before = await read();
		assert.equal(before.owner, 'theme');
		assert.ok(!before.id);
		const paragraph = canvas(page).locator('[data-type="core/paragraph"]').first();
		await paragraph.fill('Revised report');
		await page.waitForFunction(
			({ type, id }) => wp.data.select('core').hasEditsForEntityRecord('postType', type, id),
			record,
		);
		await page.keyboard.press(command);
		await page.waitForFunction(
			({ type, id }) => !wp.data.select('core').hasEditsForEntityRecord('postType', type, id),
			record,
		);
		const after = await read();
		assert.equal(after.owner, 'custom');
		assert.ok(Number.isSafeInteger(after.id) && after.id > 0);
		assert.equal(after.raw[0], 'Revised report');
		const stored = (await read(cli('post', 'get', String(after.id), '--field=post_content')))
			.raw;
		await editSite(page, record);
		await preview(page, hasPattern ? 1 : 0, 'Tide charts');
		const reopened = await read();
		assert.equal(reopened.id, after.id);
		const neighbours = [
			...(hasPattern ? [['shared', shared], 'Morning tides'] : []),
			['direct', direct],
			'Read the chart',
		];
		for (const [stage, step] of Object.entries({ before, after, reopened })) {
			const expected = [step === before ? 'Harbour report' : 'Revised report', ...neighbours];
			assert.deepEqual(step.raw, expected, type + ' REST content ' + stage);
			assert.deepEqual(step.editor, expected, type + ' editor content ' + stage);
		}
		assert.deepEqual(stored, ['Revised report', ...neighbours], type + ' database content');
	}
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
	const fixture = editorRecords(page);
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
		await pageMode(page, 'post-only');
		await change(page, entry, 0, 'Page notes', 'Page from site editor');

		// Reopen the assigned template through the post sidebar. Changes
		// belong to the template and must not overwrite the underlying draft.
		await gutenberg(page, entry.id);
		await preview(page, 0, 'Page from site editor');
		await editAssignedTemplate(page, template);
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

/** Exercise the pattern thumbnail and its keyboard activation, not just
 * the block pattern catalog returned by WordPress. */
export async function checkPatternInserter(t) {
	assert.ok(localSite('').theme, 'Use a disposable local block theme site');
	const page = await session(t, { reducedMotion: 'reduce' });
	await gutenberg(page);
	const fixture = editorRecords(page);
	try {
		const record = await fixture.add('page', 'Coastal journal', [
			['core/paragraph', { content: 'Read the tide tables.' }],
		]);
		const board = await gutenberg(page, record.id);
		await control(page, 'Block Inserter').first().click();
		await page.getByRole('tab', { name: 'Patterns', exact: true }).click();
		await page.getByRole('tab', { name: 'SiteOrigin', exact: true }).click();
		const thumbnail = page.getByRole('option', { name: 'Editorial feature', exact: true });
		const frame = thumbnail.frameLocator('iframe').first();
		await frame
			.frameLocator('iframe.sop-frame')
			.getByText('A quieter coast', { exact: true })
			.waitFor();
		assert.equal(await frame.locator('.sop-preview-edit').count(), 0);
		assert.equal((await getBlocks(page)).length, 1, 'The thumbnail changed the document');
		await thumbnail.press('Enter');
		await board.waitFor();
		const close = control(page, 'Close Block Inserter');
		if (await close.isVisible()) await close.click();
		if (await board.locator('.sop-preview-edit').count())
			await board.locator('.sop-preview-edit').click();
		await board.locator('.sop-card-main').first().click();
		await textbox(page, 'Title').fill('At the harbour');
		await apply(page);
		assert.equal(await saveBlock(page), record.id);
		await gutenberg(page, record.id);
		await board.waitFor();
		const entries = await getBlocks(page);
		assert.deepEqual(
			entries.map((block) => block.name),
			['core/paragraph', blockName],
		);
		assert.ok(entries.every((block) => block.isValid));
		assert.match(entries[0].originalContent, /Read the tide tables/);
		const attrs = entries[1].attributes;
		assert.equal(attrs.metadata.patternName, 'siteorigin-panels/feature');
		assert.equal(attrs.panelsData.widgets[0].title, 'At the harbour');
		assert.match(attrs.soFallback, /At the harbour/);
		assert.match(attrs.soFallback, /A quieter coast/);
	} finally {
		await fixture.remove();
	}
}

/** A template can render the current post from its Post Content widget.
 * Only the locked page preview should have access to that context. */
export async function checkTemplatePreview(t) {
	assert.ok(localSite('').theme, 'Use a disposable local block theme site');
	const page = await session(t, { reducedMotion: 'reduce' });
	await gutenberg(page);
	await page.addLocatorHandler(
		page.locator('.components-modal__screen-overlay .components-guide:visible').first(),
		() => page.keyboard.press('Escape'),
	);
	const fixture = editorRecords(page);
	const ids = [];
	page.on('request', (request) => {
		if (
			request.method() !== 'POST' ||
			!decodeURIComponent(request.url()).includes('/siteorigin-panels/v3/preview')
		)
			return;
		const data = request.postDataJSON();
		if (data?.panelsData?.widgets?.[0]?.title === 'Ferry details') ids.push(data.postId);
	});
	try {
		const details = layout('Ferry details');
		const widgets = details[1].panelsData.widgets;
		for (const type of ['title', 'post_content'])
			widgets.push({
				type,
				panels_info: {
					...widgets[0].panels_info,
					class: 'SiteOrigin_Panels_Widgets_PostContent',
					id: widgets.length,
					widget_id: 'field-' + type,
				},
			});
		const template = await fixture.add('wp_template', 'Ferry schedule', [
			details,
			['core/post-content', {}],
		]);
		const entries = [];
		for (const name of ['Autumn tickets', 'Winter tickets']) {
			const text = name + ' are valid all day.';
			const page = await fixture.add('page', name, [['core/paragraph', { content: text }]], {
				template: template.slug,
			});
			entries.push({ ...page, text });
		}
		async function verify(entry) {
			const board = await preview(page, 0, 'Ferry details');
			const frame = board.frameLocator('iframe.sop-frame');
			if (entry) {
				await frame.getByText(entry.title, { exact: true }).waitFor();
				await frame.getByText(entry.text, { exact: true }).waitFor();
				assert.equal(await board.locator('.sop-preview-edit').count(), 0);
			}
			const output = await frame.locator('body').textContent();
			for (const source of entries) {
				assert.equal(output.includes(source.title), source === entry);
				assert.equal(output.includes(source.text), source === entry);
			}
			assert.equal(ids.at(-1), entry?.id ?? 0);
		}
		for (const entry of entries) {
			await editSite(page, entry);
			await pageMode(page, 'template-locked');
			await verify(entry);
			await pageMode(page, 'post-only');
			await boards(page).waitFor({ state: 'detached' });
			await pageMode(page, 'template-locked');
			await verify(entry);
			await editSite(page, template);
			await verify();
		}
		// The post sidebar also opens the assigned template in the same
		// app. Switching entity must drop the previous preview's page ID.
		await gutenberg(page, entries[0].id);
		await pageMode(page, 'template-locked');
		await verify(entries[0]);
		const previousDocument = await page.evaluateHandle(() => window.document);
		await editAssignedTemplate(page, template);
		assert.ok(await previousDocument.evaluate((before) => before === window.document));
		await previousDocument.dispose();
		await verify();
	} finally {
		await fixture.remove();
	}
}

/** Analysis consumes the page, even if the template framing it contains
 * Layouts and references of its own. Check inactive and active providers. */
export async function checkLockedAnalysis(t) {
	assert.ok(localSite('').theme, 'Use a disposable local block theme site');
	const page = await session(t, { reducedMotion: 'reduce' });
	await gutenberg(page);
	const fixture = editorRecords(page);
	try {
		const header = await fixture.add('wp_block', 'Shared header', [layout('Header menu')]);
		const pattern = await fixture.add('wp_block', 'Shared path', [layout('Path hours')]);
		const template = await fixture.add('wp_template', 'Walking tour', [
			layout('General directions'),
			['core/block', { ref: header.id }],
			['core/post-content', {}],
		]);
		const entry = await fixture.add(
			'page',
			'Walking times',
			[
				layout('Rope ferry'),
				['core/block', { ref: pattern.id }],
				['core/paragraph', { content: 'Arrive at noon.' }],
			],
			{ template: template.slug },
		);
		await gutenberg(page, entry.id);
		const yoast = await page.evaluate(() => !!SiteOriginPanelsConfig.seo?.yoast);
		if (yoast) {
			await page.waitForFunction(() => !!window.YoastSEO?.app?.registerModification);
			await page.evaluate(() => {
				const app = window.YoastSEO.app;
				const name = 'SiteOriginPageProjectionTest';
				app.registerPlugin(name, { status: 'ready' });
				app.registerModification(
					'content',
					(value) => {
						window.projectedPage = value;
						return value;
					},
					name,
					99,
				);
			});
		}
		async function verify(ending) {
			await page.waitForFunction((ending) => {
				const raw = wp.data.select('core/editor').getEditedPostContent();
				const html = SiteOriginPanels.analysis(raw);
				// Undo updates the editor record before WordPress replaces
				// the controlled Post Content list on some releases.
				const blocks = wp.data.select('core/block-editor');
				const displayed = blocks
					.getBlocksByName('core/paragraph')
					.some((id) => blocks.getBlockAttributes(id).content?.toString() === ending);
				return (
					displayed &&
					html.includes('Rope ferry') &&
					html.includes('Path hours') &&
					html.includes(ending) &&
					window.soPanelsBuilderView?.length === 2
				);
			}, ending);
			const results = await page.evaluate(() => {
				const raw = wp.data.select('core/editor').getEditedPostContent();
				return {
					html: SiteOriginPanels.analysis(raw),
					current: SiteOriginPanels.analysis(''),
					views: window.soPanelsBuilderView.map((view) => view.layoutPreview),
				};
			});
			assert.match(results.views[0], /Rope ferry/);
			assert.match(results.views[1], /Path hours/);
			for (const html of [results.html, results.current]) {
				assert.match(html, /Rope ferry.*Path hours.*Arrive at/s);
				assert.ok(html.includes(ending));
				assert.doesNotMatch(
					html,
					/Header menu|General directions|<!-- wp:block |panelsData/,
				);
			}
			if (yoast) {
				await page.evaluate(() => {
					window.projectedPage = '';
					window.YoastSEO.app.refresh();
				});
				await page.waitForFunction(
					(ending) => window.projectedPage?.includes(ending),
					ending,
				);
				const provider = await page.evaluate(() => window.projectedPage);
				assert.match(provider, /Rope ferry.*Path hours.*Arrive at/s);
				assert.doesNotMatch(provider, /Header menu|General directions|panelsData/);
			}
		}
		for (const mode of ['post-only', 'template-locked', 'post-only']) {
			const locked = mode === 'template-locked';
			await pageMode(page, mode);
			await preview(page, locked ? 3 : 1, 'Path hours');
			await verify('Arrive at noon.');
			if (!locked) continue;
			await page.evaluate(() => {
				const store = 'core/block-editor';
				const blocks = wp.data.select(store);
				const id = blocks
					.getBlocksByName('core/paragraph')
					.find(
						(id) =>
							blocks.getBlockAttributes(id).content?.toString() === 'Arrive at noon.',
					);
				if (!id) throw Error('Missing page paragraph');
				wp.data.dispatch(store).updateBlockAttributes(id, { content: 'Arrive at dawn.' });
			});
			await verify('Arrive at dawn.');
			await control(page, 'Undo').first().click();
			await verify('Arrive at noon.');
		}
	} finally {
		await fixture.remove();
	}
}

/** The page is published briefly on loopback only. The three hidden
 * branches must not remove the page content or overwrite shared records. */
export async function checkSiteVisibility(t) {
	const site = localSite('');
	assert.ok(site.theme, 'Use a disposable local block theme site');
	const page = await session(t, { reducedMotion: 'reduce' });
	await gutenberg(page);
	await page.addLocatorHandler(
		page.locator('.components-modal__screen-overlay .components-guide:visible').first(),
		() => page.keyboard.press('Escape'),
	);
	const fixture = editorRecords(page);
	const read = (record) =>
		page.evaluate((path) => wp.apiFetch({ path: path + '?context=edit' }), record.path);
	try {
		const part = await fixture.add('wp_template_part', 'Bay header', [layout('Coastal map')], {
			area: 'header',
		});
		const pattern = await fixture.add('wp_block', 'Shared journey', [layout('Last crossing')]);
		const [name, attrs] = layout('Station entrance');
		const extra = { notes: {}, flags: { 0: 'West' }, links: [] };
		const imported = await page.evaluate(
			async (source) => {
				const result = await wp.apiFetch({
					path: '/siteorigin-panels/v3/library/import',
					method: 'POST',
					data: { postId: wp.data.select('core/editor').getCurrentPostId(), source },
				});
				return result.panelsData;
			},
			JSON.stringify({ ...attrs.panelsData, extra }),
		);
		assert.deepEqual(imported.extra, extra);
		const template = await fixture.add('wp_template', 'Bay directions', [
			['core/template-part', { slug: part.slug, theme: part.theme, area: 'header' }],
			[name, { ...attrs, panelsData: imported }],
			['core/post-content', {}],
			['core/group', {}, [['core/block', { ref: pattern.id }]]],
		]);
		const entry = await fixture.add('page', 'Bay route', [layout('Day tickets')], {
			template: template.slug,
			status: 'publish',
		});
		const original = [];
		for (const record of [entry, part, pattern]) original.push(await read(record));
		const { link } = original[0];
		assert.equal(new URL(link).origin, new URL(site.url).origin);
		async function publicView(visible) {
			const response = await fetch(link, { redirect: 'error' });
			assert.equal(response.status, 200);
			const html = await response.text();
			assert.ok(html.includes('Day tickets'));
			for (const marker of ['Coastal map', 'Station entrance', 'Last crossing'])
				assert.equal(html.includes(marker), visible, marker);
		}
		const names = ['core/template-part', blockName, 'core/group'];
		async function state(hidden) {
			await page.waitForFunction(
				({ names, hidden }) => {
					const entries = wp.data
						.select('core/block-editor')
						.getBlocks()
						.filter((block) => names.includes(block.name));
					return (
						entries.length === names.length &&
						entries.every(
							(block) =>
								(block.attributes.metadata?.blockVisibility === false) === hidden,
						)
					);
				},
				{ names, hidden },
			);
		}
		async function toggle(hidden) {
			await state(!hidden);
			await page.evaluate(
				({ names, hidden }) => {
					const store = 'core/block-editor';
					const entries = wp.data
						.select(store)
						.getBlocks()
						.filter((block) => names.includes(block.name));
					wp.data.dispatch(store).updateBlockAttributes(
						entries.map((block) => block.clientId),
						Object.fromEntries(
							entries.map(({ clientId, attributes }) => [
								clientId,
								{
									metadata: {
										...attributes.metadata,
										blockVisibility: hidden ? false : undefined,
									},
								},
							]),
						),
						{ uniqueByBlock: true },
					);
				},
				{ names, hidden },
			);
			await state(hidden);
			await control(page, 'Undo').first().click();
			await state(!hidden);
			await control(page, 'Redo').first().click();
			await state(hidden);
			await saveSite(page, template);
			await editSite(page, template);
			await state(hidden);
			const saved = await getBlocks(page);
			assert.ok(saved.every((block) => block.isValid));
			const direct = saved.find((block) => block.name === name).attributes;
			assert.equal(direct.panelsData.widgets[0].title, 'Station entrance');
			assert.deepEqual(direct.panelsData.extra, extra);
			assert.equal(!!direct.soFallback, !hidden);
			if (hidden) assert.ok(!direct.contentPreview);
			else assert.match(direct.soFallback, /Station entrance/);
			await publicView(!hidden);
		}
		await editSite(page, template);
		await publicView(true);
		await toggle(true);
		await toggle(false);
		for (const [i, record] of [entry, part, pattern].entries())
			assert.equal((await read(record)).content.raw, original[i].content.raw);
	} finally {
		await fixture.remove();
	}
}

/** Automatic JSON property enumeration puts integer-like names first. Seed
 * the original PHP order independently of all current plugin save filters.
 * Only the exact records just created by this test can be updated. */
export async function reorderFixture(page, record, order) {
	const postId = await page.evaluate(async (path) => {
		const item = await wp.apiFetch({ path: path + '?context=edit' });
		return item.wp_id ?? item.id;
	}, record.path);
	assert.ok(Number.isSafeInteger(postId) && postId > 0);
	const encoded = Buffer.from(JSON.stringify([record.type, record.title, order])).toString(
		'base64',
	);
	const result = cli(
		'eval',
		`
		list($type,$title,$keys)=json_decode(base64_decode('${encoded}'),true);
		$post=get_post(${postId});
		if(!$post || $post->post_type!==$type || $post->post_title!==$title)return;
		$blocks=parse_blocks($post->post_content);
		$count=0;
		foreach($blocks as &$block){
			if($block['blockName']!=='siteorigin-panels/layout-block')continue;
			$original=$block['attrs']['panelsData']['widgets'][0];
			$widgets=array();
			foreach($keys as $key){
				$widget=$original;
				$widget['title'].=' '.$key;
				$widget['panels_info']['widget_id']='trail-'.$key;
				$widgets[$key]=$widget;
			}
			$block['attrs']['panelsData']['widgets']=$widgets;
			$count++;
		}
		unset($block);
		if($count===1 && wp_update_post(wp_slash(array('ID'=>$post->ID,'post_content'=>serialize_blocks($blocks)))))echo 'ordered';
	`,
		'--skip-plugins',
	);
	assert.equal(result, 'ordered');
}

export async function checkSiteOrder(t) {
	assert.ok(localSite('').theme, 'Use a local block theme');
	const page = await session(t, {
		viewport: { width: 1480, height: 940 },
		reducedMotion: 'reduce',
	});
	await gutenberg(page);
	await page.addLocatorHandler(
		page.locator('.components-modal__screen-overlay .components-guide:visible').first(),
		() => page.keyboard.press('Escape'),
	);
	const fixture = editorRecords(page);
	try {
		const entities = [];
		async function add(type, title, keys, above = [], below = [], fields = {}) {
			const item = await fixture.add(
				type,
				title,
				[...above, layout(title), ...below],
				fields,
			);
			await reorderFixture(page, item, keys);
			const index = above.filter(([name]) =>
				['core/template-part', 'core/block'].includes(name),
			).length;
			entities.push({ item, title, keys, index });
			return item;
		}
		const part = await add('wp_template_part', 'Shore part', ['north', '7', '0'], [], [], {
			area: 'header',
		});
		const pattern = await add('wp_block', 'Shore pattern', ['7', 'north', '0']);
		const shared = ['core/block', { ref: pattern.id }];
		const paragraph = ['core/paragraph', { content: 'The coast at dawn.' }];
		const template = await add(
			'wp_template',
			'Shore template',
			['north', '0', '7'],
			[
				['core/template-part', { slug: part.slug, theme: part.theme, area: 'header' }],
				shared,
				paragraph,
			],
			[shared, ['core/post-content', {}], ['core/template-part', { slug: part.slug }]],
		);
		const entry = await add(
			'page',
			'Shore page',
			['0', 'north', '7'],
			[paragraph, shared],
			[shared, paragraph],
			{ template: template.slug },
		);
		const updatedTitles = (source) => {
			const { keys, title } = entities.find(({ item }) => item === source);
			return ['Updated ' + title, ...keys.slice(1).map((key) => title + ' ' + key)];
		};
		async function sharedPreview(index, source) {
			const titles = updatedTitles(source);
			const board = await preview(page, index, titles[0]);
			const headings = board.frameLocator('iframe.sop-frame').locator('h3');
			assert.deepEqual(await headings.allTextContents(), titles);
		}
		for (const { item, title, keys, index } of entities) {
			await editSite(page, item);
			if (item === entry) {
				await pageMode(page, 'template-locked');
				await sharedPreview(2, template);
				const nested = await preview(page, 5, title + ' ' + keys[0]);
				const heads = nested.frameLocator('iframe.sop-frame').locator('h3');
				assert.deepEqual(
					await heads.allTextContents(),
					keys.map((key) => title + ' ' + key),
				);
				await pageMode(page, 'post-only');
			}
			const board = await preview(page, index, title + ' ' + keys[0]);
			// Each placement reads its own source order even when every builder
			// ID and every widget key matches that of the host document.
			if (item === template) {
				await sharedPreview(0, part);
				await sharedPreview(index + 2, part);
				// The server may already have supplied a theme when reading
				// template files. Newly inserted references can still omit it.
				const id = await page.evaluate((slug) => {
					const block = wp.blocks.createBlock('core/template-part', { slug });
					wp.data.dispatch('core/block-editor').insertBlocks(block, 0);
					return block.clientId;
				}, part.slug);
				const inserted = canvas(page)
					.locator(`[data-block="${id}"]`)
					.frameLocator('iframe.sop-frame')
					.locator('h3');
				await inserted.nth(2).waitFor();
				assert.deepEqual(await inserted.allTextContents(), updatedTitles(part));
				await control(page, 'Undo').first().click();
				await page.waitForFunction(
					(id) => !wp.data.select('core/block-editor').getBlock(id),
					id,
				);
			}
			if (index) {
				await sharedPreview(index - 1, pattern);
				await sharedPreview(index + 1, pattern);
			}
			const active = await page.evaluate(
				() => wp.data.select('core/editor').getCurrentPost()?.siteoriginLayoutOrders,
			);
			assert.deepEqual(active, [{ builderId: 'route', order: { widgets: keys } }]);
			await board.locator('.sop-preview-edit').click();
			const cards = board.locator('.sop-card-main');
			await cards.nth(2).waitFor();
			for (const [i, key] of keys.entries())
				assert.ok((await cards.nth(i).textContent()).includes(title + ' ' + key));
			await cards.first().click();
			const next = 'Updated ' + title;
			await textbox(page, 'Title').fill(next);
			await apply(page);
			await page.keyboard.press(command);
			await page.waitForFunction(({ type, id }) => {
				const core = wp.data.select('core');
				return (
					!wp.data.select('core/editor').isSavingPost() &&
					!core.isSavingEntityRecord('postType', type, id) &&
					!core.hasEditsForEntityRecord('postType', type, id)
				);
			}, item);
			const stored = await page.evaluate(
				async ({ path, name, keys }) => {
					const entry = await wp.apiFetch({ path: path + '?context=edit' });
					const blocks = wp.blocks.parse(entry.content.raw);
					const widgets = blocks.find((b) => b.name === name).attributes.panelsData
						.widgets;
					return {
						order: entry.siteoriginLayoutOrders?.[0]?.order?.widgets,
						titles: keys.map((key) => widgets[key]?.title),
						references: blocks
							.filter((b) => b.name === 'core/block')
							.map((b) => b.attributes.ref),
					};
				},
				{ path: item.path, name: blockName, keys },
			);
			assert.deepEqual(stored.order, keys);
			assert.deepEqual(stored.titles, updatedTitles(item));
			assert.deepEqual(stored.references, index ? [pattern.id, pattern.id] : []);
			await editSite(page, item);
			if (item === entry) await pageMode(page, 'post-only');
			const reloaded = await preview(page, index, next);
			await reloaded.locator('.sop-preview-edit').click();
			assert.ok(
				(await reloaded.locator('.sop-card-main').first().textContent()).includes(next),
			);
		}
		await open(page, 'post.php?post=' + entry.id + '&action=edit&block-editor=1');
		await sharedPreview(0, pattern);
		await sharedPreview(1, entry);
		await sharedPreview(2, pattern);
		if (
			await page.evaluate(() => Object.values(SiteOriginPanelsConfig.seo || {}).some(Boolean))
		) {
			await page.waitForFunction((expected) => {
				const views = window.soPanelsBuilderView;
				if (!Array.isArray(views) || views.length !== expected.length) return false;
				return views.every((view, index) => {
					const container = document.createElement('template');
					container.innerHTML = view.layoutPreview;
					const headings = Array.from(container.content.querySelectorAll('h3'), (node) =>
						node.textContent.trim(),
					);
					return JSON.stringify(headings) === JSON.stringify(expected[index]);
				});
			}, [pattern, entry, pattern].map(updatedTitles));
		}
	} finally {
		await fixture.remove();
	}
}
