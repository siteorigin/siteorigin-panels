/** Only fresh loopback fixtures, including the WP-CLI checks on inactive plugins. */
import assert from 'node:assert/strict';
import { cli, localSite } from './editor-cli.mjs';
import {
	apply,
	blockName,
	control,
	dialog,
	getBlocks,
	gutenberg,
	isolatedClipboard,
	menu,
	saveBlock,
	textbox,
} from './editor-page.mjs';
import {
	editSite,
	editorRecords,
	layout,
	reorderFixture,
	saveSite,
	whilePatternIsLoading,
} from './editor-site.mjs';
import { session } from './session.mjs';

const note = ['core/paragraph', { content: 'Approach on foot.' }];
const pattern = (item, extra = {}) => ['core/block', { ref: item.id, ...extra }];
const writing = async (page) =>
	(await page.locator('iframe[name="editor-canvas"]').count())
		? page.frameLocator('iframe[name="editor-canvas"]').first()
		: page;
const read = (page, record) =>
	page.evaluate(async (path) => wp.apiFetch({ path: path + '?context=edit' }), record.path);
const names = async (page) => (await getBlocks(page)).map((block) => block.name);

function anonymous(record, ...args) {
	assert.ok(Number.isSafeInteger(record.id));
	return cli(
		'eval',
		`
		$post=get_post(${record.id});
		if(!$post || $post->post_type!=='page')return;
		wp_set_current_user(0);
		echo do_blocks($post->post_content);
	`,
		...args,
	);
}

async function setup(t) {
	const page = await session(t, {
		viewport: { width: 1480, height: 940 },
		reducedMotion: 'reduce',
	});
	await gutenberg(page);
	await page.addLocatorHandler(
		page.locator('.components-modal__screen-overlay .components-guide:visible').first(),
		() => page.keyboard.press('Escape'),
	);
	return { page, fixture: editorRecords(page) };
}

async function inspectOrder(page, index, expected) {
	const headings = (await writing(page))
		.locator('[data-so-editor="block"]')
		.nth(index)
		.frameLocator('iframe.sop-frame')
		.locator('h3');
	// Gutenberg can remount the template frame while it resolves the second
	// reference. Read all headings in the document that supplied the last one.
	const labels = await headings
		.nth(expected.length - 1)
		.evaluate((last) =>
			Array.from(last.ownerDocument.querySelectorAll('h3'), (node) => node.textContent),
		);
	assert.deepEqual(labels, expected);
}

/** WP 5.9 exposes Convert on the toolbar. Newer versions use Options,
 * with a confirmation in recent editors. Wait for the native operation,
 * not just the dismissal of the menu. Hidden blocks can be selected from
 * List View while the canvas is empty, so use the same store selection. */
async function detach(page, index, expected, refused = false, replacement = blockName) {
	await page.waitForFunction(
		({ index, expected }) =>
			wp.data.select('core/block-editor').getBlocks()[index]?.name === expected,
		{ index, expected },
	);
	const { id, old } = await page.evaluate((index) => {
		const store = wp.data.select('core/block-editor');
		const id = store.getBlocks()[index].clientId;
		wp.data.dispatch('core/block-editor').selectBlock(id);
		return { id, old: !store.getBlocksByName };
	}, index);
	await page.waitForFunction(
		(id) => wp.data.select('core/block-editor').getBlocks(id).length > 0,
		id,
	);
	if (old) {
		await control(page, 'Convert to regular blocks').first().click();
	} else {
		const toolbar = page.locator('.block-editor-block-toolbar:visible').first();
		await toolbar
			.getByRole('button', { name: /^(More options|Options)$/ })
			.first()
			.click();
		await page
			.getByRole('menuitem', { name: /^Detach/ })
			.first()
			.click();
		await page.waitForFunction(
			(id) =>
				!wp.data.select('core/block-editor').getBlockName(id) ||
				Array.from(document.querySelectorAll('button')).some(
					(button) =>
						button.textContent === 'Detach' &&
						button.getAttribute('role') !== 'menuitem' &&
						button.offsetWidth,
				),
			id,
		);
		const confirm = control(page, 'Detach').last();
		if (await confirm.isVisible()) await confirm.click();
	}
	await page.waitForFunction((id) => !wp.data.select('core/block-editor').getBlockName(id), id);
	if (refused) {
		await page.waitForFunction(() =>
			wp.data
				.select('core/notices')
				.getNotices()
				.some((notice) => notice.id === 'siteorigin-preserve-reference'),
		);
		await page
			.getByText(/SiteOrigin kept this reference to protect its content/)
			.first()
			.waitFor();
	}
	assert.equal((await getBlocks(page))[index].name, refused ? expected : replacement);
}

async function history(page, index, refName) {
	for (const [label, name] of [
		['Undo', refName],
		['Redo', blockName],
	]) {
		await control(page, label).first().click();
		await page.waitForFunction(
			({ name, index }) =>
				wp.data.select('core/block-editor').getBlocks()[index]?.name === name,
			{ name, index },
		);
	}
}

export async function checkDetachedOrder(t, part) {
	const site = localSite("'parts' => version_compare(get_bloginfo('version'), '6.6', '>='),");
	if (part && (!site.theme || !site.parts))
		return t.skip('Template part Detach requires a recent Site Editor and block theme');
	const { page, fixture } = await setup(t);
	try {
		const shared = await fixture.add(
			part ? 'wp_template_part' : 'wp_block',
			'Tide chart',
			[layout('Bay')],
			part ? { area: 'header' } : {},
		);
		const keys = ['north', '7', '0'];
		const neighbor = ['7', 'north', '0'];
		await reorderFixture(page, shared, keys);
		const original = (await read(page, shared)).content.raw;
		const reference = part
			? ['core/template-part', { theme: shared.theme, slug: shared.slug, area: 'header' }]
			: pattern(shared);
		const host = await fixture.add(part ? 'wp_template' : 'page', 'Crossing times', [
			reference,
			note,
			reference,
			layout('Path'),
		]);
		await reorderFixture(page, host, neighbor);
		const open = async () => (part ? editSite(page, host) : gutenberg(page, host.id));
		const bay = keys.map((key) => 'Bay ' + key);
		const path = neighbor.map((key) => 'Path ' + key);
		async function verify() {
			await inspectOrder(page, 0, bay);
			await inspectOrder(page, 1, bay);
			await inspectOrder(page, 2, path);
		}
		await open();
		await verify();
		await detach(page, 2, reference[0]);
		await verify();
		await history(page, 2, reference[0]);
		await verify();
		const copied = [reference[0], 'core/paragraph', blockName, blockName];
		assert.deepEqual(await names(page), copied);
		if (part) await saveSite(page, host);
		else await saveBlock(page);
		const saved = await read(page, host);
		assert.doesNotMatch(saved.content.raw, /soLayoutOrder/);
		assert.deepEqual(
			saved.siteoriginLayoutOrders.map((entry) => entry?.order.widgets ?? null),
			[null, neighbor],
		);
		await open();
		await verify();
		assert.deepEqual(await names(page), copied);
		const blocks = await getBlocks(page);
		assert.deepEqual(
			blocks[2].attributes.panelsData.widgets.map((widget) => widget.title),
			bay,
		);
		if (part) {
			// The remaining reference still owns its publication state. A
			// draft customization must not replace it in the saved template.
			await page.evaluate((id) => {
				wp.data.dispatch('core').editEntityRecord('postType', 'wp_template_part', id, {
					status: 'draft',
				});
			}, shared.id);
			await detach(page, 0, reference[0], true);
			await verify();
			assert.deepEqual(await names(page), copied);
			assert.equal((await read(page, shared)).status, 'publish');
			assert.equal((await read(page, host)).content.raw, saved.content.raw);
		}
		assert.equal((await read(page, shared)).content.raw, original);
	} finally {
		await fixture.remove();
	}
}

export async function checkDetachedAudience(t) {
	localSite('');
	const { page, fixture } = await setup(t);
	try {
		const gate = { disable_logged_out: true, disable_mobile: true };
		const hidden = { blockVisibility: false };
		const shared = await fixture.add('wp_block', 'Guided crossing', [layout('Crossing map')]);
		const original = (await read(page, shared)).content.raw;
		const host = await fixture.add('page', 'Route guide', [
			note,
			pattern(shared, { metadata: hidden }),
			pattern(shared, { siteoriginPremium: gate }),
		]);
		await gutenberg(page, host.id);
		await detach(page, 1, 'core/block');
		await history(page, 1, 'core/block');
		await detach(page, 2, 'core/block');
		await history(page, 2, 'core/block');
		function check(blocks) {
			assert.deepEqual(
				blocks.map((item) => item.name),
				['core/paragraph', blockName, blockName],
			);
			assert.equal(blocks[1].attributes.metadata.blockVisibility, false);
			assert.deepEqual(blocks[2].attributes.siteoriginPremium, gate);
			for (const item of blocks.slice(1)) {
				assert.equal(item.attributes.panelsData.widgets[0].title, 'Crossing map');
				assert.ok(!item.attributes.soFallback && !item.attributes.contentPreview);
			}
		}
		check(await getBlocks(page));
		await saveBlock(page);
		await gutenberg(page, host.id);
		await page.waitForFunction(
			() => wp.data.select('core/block-editor').getBlocks().length === 3,
		);
		check(await getBlocks(page));
		assert.equal((await read(page, shared)).content.raw, original);
		for (const extra of [[], ['--skip-plugins=siteorigin-premium'], ['--skip-plugins']]) {
			const rendered = anonymous(host, ...extra);
			assert.match(rendered, /Approach on foot/);
			assert.doesNotMatch(rendered, /Crossing map|A field note/);
		}
	} finally {
		await fixture.remove();
	}
}

export async function checkNestedDetach(t) {
	localSite('');
	const { page, fixture } = await setup(t);
	try {
		const child = await fixture.add('wp_block', 'Tide route', [layout('Sea wall')]);
		await reorderFixture(page, child, ['east', '4', '0']);
		const outer = await fixture.add('wp_block', 'Outer notes', [pattern(child)]);
		const outerRaw = (await read(page, outer)).content.raw;
		const titles = ['Sea wall east', 'Sea wall 4', 'Sea wall 0'];
		for (const scenario of ['public', 'outer rule', 'inner rule']) {
			if (scenario === 'inner rule') fixture.restrictPattern(child);
			// Changing the source's own rule can correctly remove its static
			// preview. Compare against the source immediately before Detach.
			const innerRaw = (await read(page, child)).content.raw;
			const settings =
				scenario === 'outer rule'
					? { siteoriginPremium: { disable_logged_out: true } }
					: {};
			const host = await fixture.add('page', 'Wall crossing', [
				note,
				pattern(outer, settings),
			]);
			const guarded = scenario !== 'public';
			const owner = guarded ? outer : child;
			const data = await read(page, outer);
			assert.equal(data.siteoriginCanDetachLayout, scenario !== 'inner rule');
			assert.equal(
				anonymous(host).includes('Sea wall east'),
				!guarded,
				'Initial visibility under ' + scenario,
			);
			await gutenberg(page, host.id);
			await inspectOrder(page, 0, titles);
			await detach(page, 1, 'core/block', guarded, 'core/block');
			await inspectOrder(page, 0, titles);
			const selected = (await getBlocks(page))[1];
			assert.equal(selected.attributes.ref, owner.id);
			if (settings.siteoriginPremium)
				assert.deepEqual(selected.attributes.siteoriginPremium, settings.siteoriginPremium);
			await saveBlock(page);
			await gutenberg(page, host.id);
			await inspectOrder(page, 0, titles);
			assert.equal((await getBlocks(page))[1].attributes.ref, owner.id);
			assert.equal(
				anonymous(host).includes('Sea wall east'),
				!guarded,
				'Saved visibility under ' + scenario,
			);
			assert.equal((await read(page, outer)).content.raw, outerRaw);
			assert.equal((await read(page, child)).content.raw, innerRaw);
		}
	} finally {
		await fixture.remove();
	}
}

export async function checkPendingDetach(t) {
	localSite('');
	const { page, fixture } = await setup(t);
	try {
		const shared = await fixture.add('wp_block', 'Use of tide tables', [layout('Tide table')]);
		const host = await fixture.add('page', 'Landing', [note, pattern(shared)]);
		const original = await read(page, shared);
		for (const change of [{ status: 'draft' }, { password: 'pending' }]) {
			await gutenberg(page, host.id);
			await inspectOrder(page, 0, ['Tide table']);
			await whilePatternIsLoading(page, shared, change, async () => {
				await detach(page, 1, 'core/block', true);
				const selected = (await getBlocks(page))[1];
				assert.equal(selected.attributes.ref, shared.id);
				assert.doesNotMatch(
					await page.evaluate(() => wp.data.select('core/editor').getEditedPostContent()),
					/Tide table/,
				);
			});
			const current = await read(page, shared);
			assert.equal(current.status, 'publish');
			assert.ok(!current.password);
			assert.equal(current.content.raw, original.content.raw);
		}
	} finally {
		await fixture.remove();
	}
}

export async function checkInlineReview(t) {
	localSite('');
	const { page, fixture } = await setup(t);
	try {
		const placeholder = await page.evaluate(() =>
			wp.data.select('core/editor').getCurrentPostId(),
		);
		const shared = await fixture.add('wp_block', 'Tide table', [layout('Shared notice')]);
		const host = await fixture.add('page', 'Timetable', [
			layout('Page notice'),
			pattern(shared),
		]);
		const board = await gutenberg(page, host.id);
		await board.locator('.sop-preview-edit').click();
		const state = await page.evaluate(
			async ({ placeholder, id }) => {
				const other = ['postType', 'page', placeholder];
				const ref = ['postType', 'wp_block', id];
				const draft = await wp.data.resolveSelect('core').getEntityRecord(...other);
				await wp.data.resolveSelect('core').getEntityRecord(...ref);
				// A temporary page title and core's transient pattern selection
				// must not make an ordinary page save depend on a second review.
				wp.data.dispatch('core').editEntityRecord(...other, { title: 'Placeholder' });
				wp.data.dispatch('core').editEntityRecord(...ref, { selection: {} });
				return [draft.status, wp.data.select('core').hasEditsForEntityRecord(...ref)];
			},
			{ placeholder, id: shared.id },
		);
		assert.deepEqual(state, ['auto-draft', false]);
		const change = async (title) => {
			await board.locator('.sop-card-main').first().click();
			await textbox(page, 'Title').fill(title);
			await dialog(page).getByRole('checkbox', { name: 'Save all changes now' }).check();
			await control(dialog(page), 'Apply and save').click();
		};
		const saved = async (title) => {
			await page.waitForFunction((title) => {
				const editor = wp.data.select('core/editor');
				return !editor.isSavingPost() && editor.getCurrentPost()?.content?.includes(title);
			}, title);
			const result = await read(page, host);
			assert.equal(result.status, 'draft');
			assert.ok(result.content.raw.includes(title));
		};
		await change('First edit');
		await saved('First edit');
		const stored = await read(page, host);
		const setStatus = (status) =>
			page.evaluate(
				({ id, status }) => {
					wp.data
						.dispatch('core')
						.editEntityRecord('postType', 'wp_block', id, { status });
				},
				{ id: shared.id, status },
			);
		await setStatus('draft');
		const warning = async (target) => {
			const alert = target
				.getByRole('alert')
				.filter({ hasText: /review and save all changes/ });
			await alert.waitFor();
			assert.equal(await target.getByText('Changes saved.', { exact: true }).count(), 0);
			assert.equal((await read(page, host)).content.raw, stored.content.raw);
			assert.equal((await read(page, shared)).status, 'publish');
			assert.equal(
				(await getBlocks(page))[0].attributes.panelsData.widgets[0].title,
				'Pending edit',
			);
			await control(alert, 'Dismiss').click();
		};
		await change('Pending edit');
		await warning(board);
		await control(board, 'Live editor').click();
		await control(dialog(page), 'Save changes').click();
		await warning(dialog(page));
		await setStatus('publish');
		await control(dialog(page), 'Save changes').click();
		await saved('Pending edit');
		assert.equal((await read(page, shared)).status, 'publish');
	} finally {
		await fixture.remove();
	}
}

// The screen-reader control can open the review without the toolbar's
// publish callback. Both the page and pattern then save as entities.
export async function checkPanelSave(t, keyboard) {
	localSite('');
	const { page, fixture } = await setup(t);
	try {
		const shared = await fixture.add('wp_block', 'Estuary guide', [layout('Shared notice')]);
		const owner = await fixture.add(
			'page',
			'High water',
			[layout('Page notice'), note, pattern(shared)],
			{ status: 'private' },
		);
		const before = await read(page, shared);
		const board = await gutenberg(page, owner.id);
		await board.locator('.sop-preview-edit').click();
		const rename = (title) =>
			page.evaluate(
				async ({ id, title }) => {
					const key = ['postType', 'wp_block', id];
					await wp.data.resolveSelect('core').getEntityRecord(...key);
					wp.data.dispatch('core').editEntityRecord(...key, { title });
				},
				{ id: shared.id, title },
			);
		async function widget(title, instant) {
			const card = board.locator('.sop-card-main').first();
			await card.click();
			await textbox(page, 'Title').fill(title);
			await dialog(page)
				.getByRole('checkbox', { name: 'Save all changes now' })
				.setChecked(instant);
			await apply(page);
			await card.filter({ hasText: title }).waitFor();
		}
		const panel = async () => {
			if (keyboard) {
				const open = control(page, 'Open save panel');
				await open.focus();
				await open.press('Enter');
			} else
				await page
					.locator('button.editor-post-publish-button__button:visible')
					.first()
					.click();
			return page
				.locator(
					'.entities-saved-states__save-button:visible, .editor-entities-saved-states__save-button:visible',
				)
				.first();
		};
		const write = (record) =>
			page.waitForResponse((response) => {
				const url = new URL(response.url());
				return (
					['POST', 'PUT', 'PATCH'].includes(response.request().method()) &&
					(url.searchParams.get('rest_route') ?? url.pathname).endsWith(record.path)
				);
			});
		// The toolbar can also request a post save when the entity panel
		// closes. Include that result before reading either document.
		const settled = (dirty) =>
			page.waitForFunction((dirty) => {
				const editor = wp.data.select('core/editor');
				return (
					!editor.isSavingPost() &&
					!editor.isSavingNonPostEntityChanges?.() &&
					editor.isEditedPostDirty() === dirty &&
					!editor.hasNonPostEntityChanges?.()
				);
			}, dirty);
		await rename('Corrected estuary guide');
		await widget('Estuary after review', false);
		const save = await panel();
		await save.waitFor();
		const [pageWrite, patternWrite] = await Promise.all([
			write(owner),
			write(shared),
			save.press('Enter'),
		]);
		assert.equal(pageWrite.status(), 200);
		assert.equal(patternWrite.status(), 200);
		assert.equal(patternWrite.request().headers()['x-siteorigin-layout-base'], undefined);
		await settled(false);
		const adjusted = await read(page, shared);
		assert.equal(adjusted.title.raw, 'Corrected estuary guide');
		assert.equal(adjusted.content.raw, before.content.raw);
		assert.match((await read(page, owner)).content.raw, /Estuary after review/);
		const [second] = await Promise.all([write(owner), widget('Second edit', true)]);
		assert.equal(
			second.status(),
			200,
			'Same tab can continue editing after WordPress saves both documents',
		);
		await board.getByText('Changes saved.', { exact: true }).waitFor();
		assert.ok(pageWrite.request().headers()['x-siteorigin-layout-base']);
		const saved = await read(page, owner);
		assert.equal(saved.status, 'private');
		assert.match(saved.content.raw, /Approach on foot/);
		assert.match(saved.content.raw, /Second edit/);
		assert.deepEqual(
			(await getBlocks(page)).map((b) => b.name),
			[blockName, 'core/paragraph', 'core/block'],
		);
		assert.equal((await getBlocks(page))[2].attributes.ref, shared.id);
		const other = await page.context().newPage();
		await gutenberg(other, owner.id);
		await other.evaluate(() => {
			const paragraph = wp.data.select('core/block-editor').getBlocks()[1];
			wp.data.dispatch('core/block-editor').updateBlockAttributes(paragraph.clientId, {
				content: 'New note in the other tab.',
			});
			return wp.data.dispatch('core/editor').savePost();
		});
		const latest = await read(other, owner);
		assert.match(latest.content.raw, /New note in the other tab/);
		await other.close();
		await page.bringToFront();
		await rename('Checked estuary guide');
		await widget('Late edit', false);
		const late = await panel();
		await late.waitFor();
		const [rejected, independent] = await Promise.all([
			write(owner),
			write(shared),
			late.press('Enter'),
		]);
		assert.equal(rejected.status(), 409);
		assert.equal((await rejected.json()).code, 'so_layout_changed');
		assert.equal(independent.status(), 200);
		await settled(true);
		await board
			.locator('xpath=ancestor::*[@data-block][1]')
			.getByRole('button', { name: 'Download edited layout' })
			.waitFor();
		assert.equal(
			(await getBlocks(page))[0].attributes.panelsData.widgets[0].title,
			'Late edit',
		);
		assert.equal((await read(page, owner)).content.raw, latest.content.raw);
		const checked = await read(page, shared);
		assert.equal(checked.content.raw, before.content.raw);
		assert.equal(checked.title.raw, 'Checked estuary guide');
	} finally {
		await fixture.remove();
	}
}

export async function checkPatternCopy(t) {
	const site = localSite("'patterns' => version_compare(get_bloginfo('version'), '6.6', '>='),");
	const { page, fixture } = await setup(t);
	try {
		const shared = await fixture.add('wp_block', 'Coastal pass', [layout('Coastal pass')]);
		for (const restricted of [false, true]) {
			if (restricted) fixture.restrictPattern(shared);
			const source = await read(page, shared);
			assert.equal(source.siteoriginPatternPublic, !restricted);
			if (site.theme && site.patterns) await editSite(page, shared);
			else await gutenberg(page, shared.id);
			await inspectOrder(page, 0, ['Coastal pass']);
			const board = (await writing(page)).locator('[data-so-editor="block"]').first();
			await board.locator('.sop-preview-edit').click();
			const clipboard = await isolatedClipboard(page);
			const first = await clipboard();
			await page.evaluate(() => {
				window.SiteOriginPanelsConfig.contextualActions = {
					builder: { review: { title: 'Review pattern visibility', priority: 1 } },
				};
				window.SiteOriginPanels.events.on('contextual_menu_action', (item) => {
					if (item.action === 'review')
						window.losesVisibility = item.losesInheritedVisibility();
				});
			});
			await menu(board, 'More layout actions', 'Review pattern visibility');
			assert.equal(await page.evaluate(() => window.losesVisibility), restricted);
			await menu(board, 'More layout actions', 'Copy layout');
			if (restricted) {
				const modal = dialog(page);
				await control(modal, 'Copy anyway').waitFor();
				assert.deepEqual(await clipboard(), first);
				await page.keyboard.press('Escape');
				await modal.waitFor({ state: 'hidden' });
				assert.deepEqual(await clipboard(), first);
			} else {
				const after = await clipboard();
				assert.equal(after.device.length, 2);
				assert.match(after.device[1], /Coastal pass/);
			}
			assert.equal((await read(page, shared)).content.raw, source.content.raw);
			assert.equal(
				await page.evaluate(() => wp.data.select('core/editor').isEditedPostDirty()),
				false,
			);
		}
	} finally {
		await fixture.remove();
	}
}

export async function checkRetainedReference(t) {
	localSite('');
	const { page, fixture } = await setup(t);
	try {
		const gate = { disable_logged_out: true };
		const siblings = [layout('High tide'), note];
		// When installed, Widgets Bundle also handles Detach. A mixed
		// selection must get exactly one restoration, including its Button.
		const widgetClass = 'SiteOrigin_Widget_Button_Widget';
		const button = await page.evaluate((widgetClass) => {
			const name = window.SiteOriginWidgets?.widgets?.[widgetClass]?.blockName;
			return name && wp.blocks.getBlockType(name)?.attributes?.sowVersion ? name : null;
		}, widgetClass);
		if (button)
			siblings.push([
				button,
				{ widgetClass, widgetData: { text: 'Cross early', url: '/route/' }, sowVersion: 2 },
			]);
		for (const mixed of [true, false]) {
			const shared = await fixture.add(
				'wp_block',
				'Coastal notes',
				mixed ? siblings : [layout('High tide')],
			);
			if (!mixed) fixture.restrictPattern(shared);
			const original = await read(page, shared);
			assert.equal(original.siteoriginCanDetachLayout, mixed);
			const host = await fixture.add('page', 'Low water', [
				note,
				pattern(shared, mixed ? { siteoriginPremium: gate } : {}),
			]);
			await gutenberg(page, host.id);
			await inspectOrder(page, 0, ['High tide']);
			const before = (await getBlocks(page))[1].attributes;
			await detach(page, 1, 'core/block', true);
			await inspectOrder(page, 0, ['High tide']);
			assert.deepEqual((await getBlocks(page))[1].attributes, before);
			// Core versions differ in whether a restored reference with a
			// new client ID creates an Undo level. Neither direction may
			// land on a detached, unprotected set of children.
			if (await page.evaluate(() => wp.data.select('core/editor').hasEditorUndo())) {
				for (const [label, forward] of [
					['Undo', true],
					['Redo', false],
				]) {
					await control(page, label).first().click();
					await page.waitForFunction(
						(forward) => wp.data.select('core/editor').hasEditorRedo() === forward,
						forward,
					);
					assert.deepEqual(await names(page), ['core/paragraph', 'core/block']);
					assert.deepEqual((await getBlocks(page))[1].attributes, before);
				}
				await inspectOrder(page, 0, ['High tide']);
			}
			await page.evaluate(() => {
				const first = wp.data.select('core/block-editor').getBlocks()[0];
				wp.data
					.dispatch('core/block-editor')
					.updateBlockAttributes(first.clientId, { content: 'Arrive before dusk.' });
			});
			await saveBlock(page);
			await gutenberg(page, host.id);
			await inspectOrder(page, 0, ['High tide']);
			assert.deepEqual(await names(page), ['core/paragraph', 'core/block']);
			assert.deepEqual((await getBlocks(page))[1].attributes, before);
			assert.equal((await read(page, shared)).content.raw, original.content.raw);
			const raw = (await read(page, host)).content.raw;
			assert.match(raw, /Arrive before dusk/);
			assert.doesNotMatch(raw, /High tide|siteorigin-panels/);
			const visitor = anonymous(host);
			assert.match(visitor, /Arrive before dusk/);
			assert.doesNotMatch(visitor, /High tide|Approach on foot|A field note|Cross early/);
		}
	} finally {
		await fixture.remove();
	}
}
