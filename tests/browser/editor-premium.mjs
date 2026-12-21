import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import { cli, localSite } from './editor-cli.mjs';
import { session } from './session.mjs';
import {
	apply,
	blockName,
	getBlocks,
	gutenberg,
	insert,
	saveBlock,
	textbox,
} from './editor-page.mjs';

const plugin = 'siteorigin-premium';
const file = plugin + '/siteorigin-premium.php';
const options = { animation_type: 'pulse', animation_hide: false, disable_mobile: true };
function active() {
	// WordPress may leave sparse numeric keys after plugin deactivation.
	return Object.values(JSON.parse(cli('option', 'get', 'active_plugins', '--format=json')));
}
function restore() {
	if (!active().includes(file)) cli('plugin', 'activate', plugin);
}

async function trackDraft(t, page, marker) {
	const id = await page.evaluate(() => Number(wp.data.select('core/editor').getCurrentPostId()));
	assert.ok(Number.isSafeInteger(id) && id > 0);
	assert.equal(cli('post', 'get', String(id), '--field=post_status'), 'auto-draft');
	t.after(() => {
		cli(
			'eval',
			`
			$page=get_post(${id});
			if ($page && $page->post_type==='page' && $page->post_status==='draft' && str_contains($page->post_content,'${marker}')) {
				wp_delete_post(${id},true);
			}
		`,
		);
	});
	return id;
}

export async function checkPremium(t) {
	const site = localSite(`
		'plugins'=>get_option('active_plugins'),
		'canManage'=>current_user_can('activate_plugins'),
		'animations'=>class_exists('SiteOrigin_Premium') && SiteOrigin_Premium::single()->is_addon_active('plugin/animations'),
		'visibility'=>class_exists('SiteOrigin_Premium') && SiteOrigin_Premium::single()->is_addon_active('plugin/toggle-visibility'),
		'contacts'=>class_exists('SiteOrigin_Premium') && SiteOrigin_Premium::single()->is_addon_active('plugin/contact-log'),
	`);
	assert.equal(site.canManage, true);
	assert.equal(site.contacts, false, 'Use a site without contact logs');
	assert.equal(
		site.animations && site.visibility,
		true,
		'Enable Premium Animations and Toggle Visibility',
	);
	assert.deepEqual(site.plugins, [
		'siteorigin-panels/siteorigin-panels.php',
		file,
		'so-widgets-bundle/so-widgets-bundle.php',
	]);
	const marker = randomUUID();
	const page = await session(t);
	const board = await gutenberg(page);
	t.after(() => {
		restore();
		assert.deepEqual(active(), site.plugins);
	});
	const id = await trackDraft(t, page, marker);
	const render = () =>
		cli('eval', `global $post; $post=get_post(${id}); echo do_blocks($post->post_content);`);
	const refresh = () =>
		cli('siteorigin-panels', 'convert', String(id), '--to=refresh', '--write', '--in-place');
	const read = async (title) => {
		const current = await gutenberg(page, id);
		await current.waitFor();
		const [block] = await getBlocks(page);
		assert.equal(block.name, blockName);
		assert.equal(block.isValid, true);
		assert.deepEqual(block.attributes.siteoriginPremium, options);
		assert.equal(block.attributes.builder_id, 'premium-draft');
		assert.equal(block.attributes.panelsData.widgets[0].title, title);
		assert.ok(block.attributes.soFallback.includes(marker));
		return current;
	};
	const enabled = () => {
		const html = render();
		assert.match(html, /soprem-hide-mobile/);
		assert.match(html, /data-so-animation=/);
		assert.match(html, /pulse/);
	};
	const group = async () => {
		const result = await page.evaluate(() => {
			const api = window.SiteOriginPanels;
			const [source] = wp.data.select('core/block-editor').getBlocks();
			const group = api.asGroup(api.read(source.attributes.panelsData), source.attributes);
			const [parsed] = wp.blocks.parse(wp.blocks.serialize([group]));
			return {
				valid: parsed.isValid,
				outer: parsed.attributes.siteoriginPremium,
				child: parsed.innerBlocks[0].name,
				restored: api.fromBlocks([parsed]).attributes.siteoriginPremium,
			};
		});
		assert.ok(result.valid);
		assert.equal(result.child, 'core/columns');
		assert.deepEqual(result.outer, options);
		assert.deepEqual(result.restored, options);
	};
	await insert(page, {
		builder_id: 'premium-draft',
		siteoriginPremium: options,
		panelsData: {
			grids: [{ cells: 1 }],
			grid_cells: [{ grid: 0, weight: 1 }],
			widgets: [
				{
					title: 'Previous heading',
					text: marker,
					panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0, id: 0 },
				},
			],
		},
	});
	await board.waitFor();
	assert.equal(await saveBlock(page), id);
	await read('Previous heading');
	enabled();
	await group();
	const nested = await groupedDraft(t, page, marker);
	await page.goto('about:blank');
	try {
		cli('plugin', 'deactivate', plugin);
		assert.ok(!active().includes(file));
		const current = await read('Previous heading');
		await group();
		if (await current.locator('.sop-preview-edit').count())
			await current.locator('.sop-preview-edit').click();
		await current.locator('.sop-card-main').first().click();
		await textbox(page, 'Title').fill('Latest heading');
		await apply(page);
		assert.equal(await saveBlock(page), id);
		await read('Latest heading');
		const html = render();
		assert.match(html, /Latest heading/);
		assert.doesNotMatch(html, /soprem-hide-mobile|data-so-animation=/);
		await page.goto('about:blank');
		refresh();
		await read('Latest heading');
		await page.goto('about:blank');
		await nested.edit();
		await page.goto('about:blank');
	} finally {
		restore();
	}
	await read('Latest heading');
	enabled();
	await page.goto('about:blank');
	refresh();
	await read('Latest heading');
	enabled();
	await nested.verify();
}

/** The parent and child can each supply presentation rules. A change to the
 * parent alone must also refresh its descendants' readable copies. */
async function groupedDraft(t, page, marker) {
	const board = await gutenberg(page);
	const id = await trackDraft(t, page, marker);
	const child = { disable_tablet: true };
	const privateGroup = { ...options, disable_logged_out: true };
	const privateLayout = { ...child, disable_logged_out: true };
	await page.evaluate(
		({ name, options, child, marker }) => {
			const create = wp.blocks.createBlock;
			const layout = create(name, {
				siteoriginPremium: child,
				panelsData: {
					grids: [{ cells: 1 }],
					grid_cells: [{ grid: 0, weight: 1 }],
					widgets: [
						{
							title: 'Old route',
							text: marker,
							panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0, id: 0 },
						},
					],
				},
			});
			wp.data.dispatch('core/editor').editPost({ title: 'Group with a SiteOrigin Layout' });
			wp.data
				.dispatch('core/block-editor')
				.resetBlocks([create('core/group', { siteoriginPremium: options }, [layout])]);
		},
		{ name: blockName, options, child, marker },
	);
	await board.waitFor();
	assert.equal(await saveBlock(page), id);
	async function verify(parent, layout, title, readable) {
		const current = await gutenberg(page, id);
		await current.waitFor();
		const [group] = await getBlocks(page);
		const [nested] = group.innerBlocks;
		assert.ok(group.isValid && nested.isValid);
		assert.equal(group.name, 'core/group');
		assert.equal(nested.name, blockName);
		assert.deepEqual(group.attributes.siteoriginPremium, parent);
		assert.deepEqual(nested.attributes.siteoriginPremium, layout);
		const widget = nested.attributes.panelsData.widgets[0];
		assert.equal(widget.text, marker);
		assert.equal(widget.title, title);
		assert.equal(
			!!nested.attributes.soFallback?.includes(marker),
			readable,
			'Portable HTML follows the active presentation settings',
		);
		if (!readable) assert.ok(!nested.attributes.contentPreview?.includes(marker));
		return current;
	}
	async function set(parent, layout) {
		await page.evaluate(
			({ parent, layout }) => {
				const [group] = wp.data.select('core/block-editor').getBlocks();
				const editor = wp.data.dispatch('core/block-editor');
				if (parent)
					editor.updateBlockAttributes(group.clientId, { siteoriginPremium: parent });
				if (layout)
					editor.updateBlockAttributes(group.innerBlocks[0].clientId, {
						siteoriginPremium: layout,
					});
			},
			{ parent, layout },
		);
		assert.equal(await saveBlock(page), id);
	}
	await verify(options, child, 'Old route', true);
	await set(privateGroup);
	await verify(privateGroup, child, 'Old route', false);
	return {
		async edit() {
			const current = await verify(privateGroup, child, 'Old route', false);
			if (await current.locator('.sop-preview-edit').count())
				await current.locator('.sop-preview-edit').click();
			await current.locator('.sop-card-main').first().click();
			await textbox(page, 'Title').fill('Revised route');
			await apply(page);
			assert.equal(await saveBlock(page), id);
			await verify(privateGroup, child, 'Revised route', false);
			await set(options, privateLayout);
			await verify(options, privateLayout, 'Revised route', false);
		},
		async verify() {
			await verify(options, privateLayout, 'Revised route', false);
			await set(undefined, child);
			await verify(options, child, 'Revised route', true);
		},
	};
}
