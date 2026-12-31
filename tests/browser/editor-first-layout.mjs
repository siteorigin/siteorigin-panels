import assert from 'node:assert/strict';
import { cli, localSite, mountFixture } from './editor-cli.mjs';
import { session } from './session.mjs';
import { blockName, apply, dialog, gutenberg, menu, saveBlock, textbox } from './editor-page.mjs';
import { walkingGuide } from './editor-pace.mjs';
import { editSite, editorRecords, saveSite } from './editor-site.mjs';

const canvas = (page) => page.frameLocator('iframe[name="editor-canvas"]').first();

async function read(page, path) {
	return page.evaluate(async (path) => {
		const raw = (await wp.apiFetch({ path: path + '?context=edit' })).content.raw;
		return wp.blockSerializationDefaultParser.parse(raw).filter((entry) => entry.blockName);
	}, path);
}

async function clean(page) {
	const state = await page.evaluate(() => ({
		valid: wp.data
			.select('core/block-editor')
			.getBlocks()
			.every((block) => block.isValid),
		dirty: wp.data.select('core/editor').isEditedPostDirty(),
	}));
	assert.deepEqual(state, { valid: true, dirty: false });
}

function walk() {
	const data = walkingGuide(2);
	// Exercise both convertible text and widgets with private extension fields.
	for (const item of data.widgets.slice(0, 3)) {
		delete item.languages;
		delete item.panels_info.style;
		delete item.title;
	}
	data.widgets.push({
		panels_info: {
			class: 'SiteOrigin_Panels_Widgets_Layout',
			grid: 1,
			cell: 1,
			id: 8,
			widget_id: 'child-pane',
		},
		title: 'Beacon or landmark',
		panels_data: walkingGuide(1),
	});
	return data;
}

async function insertWalk(page, board) {
	await page.evaluate(
		({ name, panelsData }) =>
			wp.data
				.dispatch('core/block-editor')
				.insertBlock(
					wp.blocks.createBlock(name, { panelsData, builder_id: 'walk-through' }),
					1,
				),
		{ name: blockName, panelsData: walk() },
	);
	await board.waitFor();
}

async function editWalk(page, board, title) {
	const edit = board.locator('.sop-preview-edit');
	if (await edit.count()) await edit.press('Enter');
	const card = board.locator('.sop-card-main').nth(6);
	await card.click();
	await textbox(page, 'Title').fill(title);
	const instant = dialog(page).getByRole('checkbox', { name: 'Save all changes now' });
	if (await instant.count()) await instant.uncheck();
	await apply(page);
	await card.filter({ hasText: title }).waitFor();
}

function unchanged(before, after) {
	const skipEdit = (block) => block.attrs.panelsData.widgets.filter((_, i) => i !== 6);
	assert.deepEqual(skipEdit(after), skipEdit(before));
}

async function newPage(t, page, template = false) {
	localSite('');
	const detach =
		template &&
		mountFixture(
			t,
			'so-panels-draft-template.php',
			new URL('./editor-draft-template.php', import.meta.url),
		);
	const board = await gutenberg(page);
	if (detach) detach();
	const { id, status } = await page.evaluate(() => {
		const editor = wp.data.select('core/editor');
		return { id: Number(editor.getCurrentPostId()), status: editor.getCurrentPost().status };
	});
	assert.ok(Number.isSafeInteger(id) && id > 0);
	t.after(() => cli('post', 'delete', String(id), '--force'));
	assert.equal(status, 'auto-draft');
	if (template) {
		await board.waitFor();
		await page.evaluate(() =>
			wp.data.dispatch('core/editor').editPost({ title: 'Template weather guide' }),
		);
		return { id, board };
	}
	await page.evaluate(() => {
		const create = wp.blocks.createBlock;
		wp.data.dispatch('core/editor').editPost({ title: 'Native weather guide' });
		wp.data
			.dispatch('core/block-editor')
			.resetBlocks([
				create('core/paragraph', { content: 'Morning crossing' }),
				create('core/heading', { content: 'After the crossing' }),
				create('core/paragraph', { content: 'Track of returning birds' }),
			]);
	});
	return { id, board };
}

/** First save on a page with a native paragraph before and after the new Layout. */
async function nativePage(t, page) {
	const { id } = await newPage(t, page);
	assert.equal(await saveBlock(page), id);
	const board = await gutenberg(page, id);
	await page.waitForFunction(() => wp.data.select('core/block-editor').getBlocks().length === 3);
	await clean(page);
	return { id, board };
}

function recordWrites(page) {
	const writes = [];
	page.on('request', (request) => {
		const url = new URL(request.url());
		const path = url.searchParams.get('rest_route') ?? url.pathname;
		if (
			/\/wp\/v2\/pages\/\d+(?:\/autosaves)?$/.test(path) &&
			['PUT', 'POST', 'PATCH'].includes(request.method())
		)
			writes.push({
				header: request.headers()['x-siteorigin-layout-base'],
				prior: request.postDataJSON().siteoriginNativeBase,
			});
	});
	return writes;
}

/** The first tab stays open throughout. Its prior native save or autosave
 * changed the body since load. A newly opened tab then saves a different
 * widget, with no competing-user lock to warn the first tab. */
export async function checkFirstGuard(t, insecure = false) {
	const page = await session(t);
	const writes = recordWrites(page);
	const { id, board } = await nativePage(t, page);
	const path = '/wp/v2/pages/' + id;
	await page.evaluate(() => {
		const first = wp.data.select('core/block-editor').getBlocks()[0];
		wp.data.dispatch('core/block-editor').updateBlockAttributes(first.clientId, {
			content: 'Morning crossing. 午前の散歩 — keep this paragraph.',
		});
	});
	if (insecure) await saveBlock(page);
	else await page.evaluate(() => wp.data.dispatch('core/editor').autosave());
	const previous = await page.evaluate(
		async (path) => (await wp.apiFetch({ path: path + '?context=edit' })).content.raw,
		path,
	);
	assert.match(previous, /午前の散歩/);
	assert.ok(writes.length >= 2 && writes.every((entry) => !entry.header && !entry.prior));
	const original = await read(page, path);
	await insertWalk(page, board);
	if (insecure)
		await page.evaluate(() => {
			Object.defineProperty(window.crypto, 'subtle', {
				value: undefined,
				configurable: true,
			});
		});
	try {
		await saveBlock(page);
	} finally {
		if (insecure) await page.evaluate(() => delete window.crypto.subtle);
	}
	const write = writes.at(-1);
	assert.match(write.header, insecure ? /:native:raw$/ : /:native:[a-f0-9]{64}$/);
	assert.equal(write.prior, insecure ? previous : undefined);
	const first = await read(page, path);
	assert.deepEqual([first[0], ...first.slice(-2)], original);
	await clean(page);

	await checkLaterEdits(page, board, id, first, writes);
}

/** WordPress changes the URL on the first save, without reloading the
 * scripts or block data supplied by the initial Add New screen. */
export async function checkAddNew(t, start) {
	const page = await session(t);
	const writes = recordWrites(page);
	const { id, board } = await newPage(t, page, start === 'template');
	if (start === 'native') {
		assert.equal(await saveBlock(page), id);
		assert.ok(writes.length && writes.every((write) => !write.header && !write.prior));
	}
	if (start !== 'template') await insertWalk(page, board);

	const path = '/wp/v2/pages/' + id;
	const before = await page.evaluate(() =>
		wp.blockSerializationDefaultParser
			.parse(wp.data.select('core/editor').getEditedPostContent())
			.filter((block) => block.blockName),
	);
	assert.equal(before.length, 4);
	assert.equal(before[1].blockName, blockName);
	if (start === 'template') {
		await page.evaluate(() => wp.data.dispatch('core/editor').autosave());
	} else assert.equal(await saveBlock(page), id);
	const first = await read(page, path);
	assert.match(
		writes.at(-1).header,
		start === 'native' ? /:native:[a-f0-9]{64}$/ : /^\d+:\d+:[a-f0-9]{64}$/,
	);
	assert.deepEqual([first[0], ...first.slice(-2)], [before[0], ...before.slice(-2)]);
	assert.deepEqual(first[1].attrs.panelsData.widgets[6].languages, {
		fr: {},
		en: { 0: 'Trail 7' },
		ar: [],
	});
	await checkLaterEdits(page, board, id, first, writes);
}

async function checkLaterEdits(page, board, id, first, writes) {
	const path = '/wp/v2/pages/' + id;
	const original = [first[0], ...first.slice(-2)];
	// Resume in the very same tab, without loading a newly issued editor
	// configuration. The current post must now use its full version.
	await editWalk(page, board, 'Ridge and beacon');
	await saveBlock(page);
	assert.match(writes.at(-1).header, /^\d+:\d+:[a-f0-9]{64}$/);
	assert.equal(writes.at(-1).prior, undefined);
	await clean(page);
	const second = await page.context().newPage();
	const other = await gutenberg(second, id);
	await other.waitFor();
	await editWalk(second, other, 'Return by ferry');
	await saveBlock(second);
	const winner = await read(second, path);
	assert.equal(winner[1].attrs.panelsData.widgets[6].title, 'Return by ferry');
	unchanged(first[1], winner[1]);
	assert.deepEqual([winner[0], ...winner.slice(-2)], original);
	await page.bringToFront();
	const widget = board.locator('.sop-card-main').nth(5);
	await widget.click();
	await textbox(page, 'Title').fill('Head south');
	await dialog(page).getByRole('checkbox', { name: 'Save all changes now' }).check();
	const blocked = page.waitForResponse(
		(response) =>
			response.status() === 409 && !!response.request().headers()['x-siteorigin-layout-base'],
	);
	await apply(page);
	assert.equal((await (await blocked).json()).code, 'so_layout_changed');
	await board
		.getByRole('alert')
		.filter({ hasText: /Download your edited layouts/ })
		.waitFor();
	await widget.filter({ hasText: 'Head south' }).waitFor();
	await board
		.locator('xpath=ancestor::*[@data-block][1]')
		.getByRole('button', { name: 'Download edited layout' })
		.waitFor();
	assert.equal(
		await page.evaluate(() => wp.data.select('core/editor').isEditedPostDirty()),
		true,
	);
	assert.deepEqual(await read(page, path), winner);
}

export async function checkFirstDuplicate(t) {
	const page = await session(t);
	const { id, board } = await nativePage(t, page);
	const snapshot = () => read(page, '/wp/v2/pages/' + id);
	const native = await snapshot();
	await insertWalk(page, board);
	await saveBlock(page);
	await clean(page);
	const entries = await snapshot();
	const original = entries[1].attrs.panelsData;
	const nested = original.widgets.at(-1);
	assert.ok(nested.builder_id);
	assert.deepEqual(
		nested.panels_data.widgets[1].languages,
		walk().widgets.at(-1).panels_data.widgets[1].languages,
	);

	const root = (await page.locator('iframe[name="editor-canvas"]').count()) ? canvas(page) : page;
	const copy = root.locator('[data-so-editor="block"]').nth(1);
	await page.evaluate(() => {
		const source = wp.data.select('core/block-editor').getBlocks()[1];
		const dispatch = wp.data.dispatch('core/block-editor');
		if (dispatch.duplicateBlocks) dispatch.duplicateBlocks([source.clientId], true);
		else dispatch.insertBlocks(wp.blocks.cloneBlock(source), 2);
	});
	await copy.waitFor();
	await saveBlock(page);
	await clean(page);
	const verify = (stored) => {
		assert.deepEqual([stored[0], ...stored.slice(-2)], native);
		assert.deepEqual(stored[1].attrs.panelsData, original);
	};
	const twice = await snapshot();
	verify(twice);
	const cloned = twice[2].attrs.panelsData;
	const newId = cloned.widgets.at(-1).builder_id;
	assert.ok(newId && newId !== nested.builder_id);
	const expected = structuredClone(original);
	expected.widgets.at(-1).builder_id = newId;
	assert.deepEqual(cloned, expected);

	// Core has not reloaded the saved attributes yet. It will submit both
	// nested widgets without a builder_id, including the original widget.
	await editWalk(page, copy, 'Seabird colony');
	await saveBlock(page);
	await clean(page);
	const edited = await snapshot();
	verify(edited);
	assert.equal(edited[2].attrs.panelsData.widgets[6].title, 'Seabird colony');
	unchanged(twice[2], edited[2]);
	await menu(copy, 'More layout actions', 'Convert to WordPress blocks');
	await apply(page);
	await page.waitForFunction(
		() => wp.data.select('core/block-editor').getBlocks()[2]?.name === 'core/group',
	);
	await saveBlock(page);
	await clean(page);
	const converted = await snapshot();
	verify(converted);
	const content = JSON.stringify(converted[2]);
	assert.match(content, /core\/paragraph/);
	assert.match(content, /Seabird colony/);
	assert.match(content, /child-pane/);
	const reopened = await gutenberg(page, id);
	await reopened.waitFor();
	await clean(page);
	assert.deepEqual(await snapshot(), converted);
}

export async function checkFirstSite(t) {
	assert.ok(localSite('').theme, 'Use a disposable local block theme site');
	const page = await session(t, { reducedMotion: 'reduce' });
	await gutenberg(page);
	await page.addLocatorHandler(
		page.locator('.components-modal__screen-overlay .components-guide:visible').first(),
		() => page.keyboard.press('Escape'),
	);
	const fixture = editorRecords(page);
	const marked = [];
	page.on('request', (request) => {
		if (request.headers()['x-siteorigin-layout-base']) marked.push(request.url());
	});
	const boards = canvas(page).locator('[data-so-editor="block"]');
	const board = boards.first();
	try {
		const native = [
			['core/paragraph', { content: 'Morning crossing' }],
			['core/paragraph', { content: 'After the crossing' }],
		];
		const part = await fixture.add('wp_template_part', 'Bay preview', native, {
			area: 'header',
		});
		const pattern = await fixture.add('wp_block', 'Estuary walk', native);
		const template = await fixture.add('wp_template', 'Departure', [
			['core/template-part', { slug: part.slug, theme: part.theme, area: 'header' }],
			['core/paragraph', { content: 'Intermission' }],
			['core/post-content', {}],
			['core/block', { ref: pattern.id }],
		]);
		const host = await fixture.add('page', 'Coast path', native, { template: template.slug });
		const beforeHost = await read(page, host.path);
		const beforeTemplate = await read(page, template.path);
		for (const item of [part, pattern]) {
			const original = await read(page, item.path);
			await editSite(page, item);
			await page.waitForFunction(
				() => wp.data.select('core/block-editor').getBlocks().length === 2,
			);
			await clean(page);
			await insertWalk(page, board);
			await saveSite(page, item);
			await clean(page);
			const added = await read(page, item.path);
			assert.deepEqual([added[0], added[2]], original);
			await editSite(page, item);
			await board
				.frameLocator('iframe.sop-frame')
				.getByText('Walk 7', { exact: true })
				.first()
				.waitFor();
			await clean(page);
			await editWalk(page, board, item.type + ' added');
			await saveSite(page, item);
			await clean(page);
			const changed = await read(page, item.path);
			assert.deepEqual([changed[0], changed[2]], original);
			assert.equal(changed[1].attrs.panelsData.widgets[6].title, item.type + ' added');
			unchanged(added[1], changed[1]);
			await editSite(page, item);
			await board.waitFor();
			await clean(page);
			assert.deepEqual(await read(page, item.path), changed);
		}
		await editSite(page, template);
		for (const [index, type] of ['wp_template_part', 'wp_block'].entries())
			await boards
				.nth(index)
				.frameLocator('iframe.sop-frame')
				.getByText(type + ' added', { exact: true })
				.first()
				.waitFor();
		await clean(page);
		assert.deepEqual(await read(page, template.path), beforeTemplate);
		assert.deepEqual(await read(page, host.path), beforeHost);
		assert.deepEqual(marked, []);
	} finally {
		await fixture.remove();
	}
}
