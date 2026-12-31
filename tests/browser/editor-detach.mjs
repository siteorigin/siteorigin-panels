/** Only fresh loopback fixtures, including the WP-CLI checks on inactive plugins. */
import assert from 'node:assert/strict';
import { cli, localSite } from './editor-cli.mjs';
import { blockName, control, getBlocks, gutenberg, saveBlock } from './editor-page.mjs';
import { editSite, editorRecords, layout, reorderFixture, saveSite } from './editor-site.mjs';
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
	await headings.nth(expected.length - 1).waitFor();
	assert.deepEqual(await headings.allTextContents(), expected);
}

/** WP 5.9 exposes Convert on the toolbar. Newer versions use Options,
 * with a confirmation in recent editors. Wait for the native operation,
 * not just the dismissal of the menu. Hidden blocks can be selected from
 * List View while the canvas is empty, so use the same store selection. */
async function detach(page, index, expected, refused = false) {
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
	assert.equal((await getBlocks(page))[index].name, refused ? expected : blockName);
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

export async function checkRetainedReference(t) {
	localSite('');
	const { page, fixture } = await setup(t);
	try {
		const gate = { disable_logged_out: true };
		for (const mixed of [true, false]) {
			const shared = await fixture.add(
				'wp_block',
				'Coastal notes',
				mixed ? [layout('High tide'), note] : [layout('High tide')],
			);
			if (!mixed) {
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
			assert.doesNotMatch(visitor, /High tide|Approach on foot|A field note/);
		}
	} finally {
		await fixture.remove();
	}
}
