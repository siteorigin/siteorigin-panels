import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import { cli, localSite } from './editor-cli.mjs';
import { session } from './session.mjs';
import { seedGuide, walkingGuide } from './editor-pace.mjs';
import {
	apply,
	blockName,
	classic,
	control,
	dialog,
	getBlocks,
	gutenberg,
	insert,
	layout,
	open,
	post,
	saveBlock,
	textbox,
} from './editor-page.mjs';

const plugin = 'siteorigin-premium';
const file = plugin + '/siteorigin-premium.php';
const options = { animation_type: 'pulse', animation_hide: false, disable_mobile: true };

export async function checkClassicAccess(t, password = false) {
	localSite('');
	const page = await session(t);
	await page.clock.install();
	const id = await seedGuide(page, false, walkingGuide(2));
	assert.ok(Number.isSafeInteger(id) && id > 0);
	t.after(() => cli('post', 'delete', String(id), '--force'));
	const visit = async (tab) => {
		await open(tab, 'post.php?post=' + id + '&action=edit&siteorigin_panels=1');
		await classic(tab).waitFor();
	};
	const values = [randomUUID(), randomUUID(), ''];
	const send = async (tab, index, label, stale = false) => {
		const result = await tab.evaluate(
			async ({ password, id, secret, index, label }) => {
				const form = document.querySelector('form#post');
				const body = new FormData(form);
				if (Number(body.get('post_ID')) !== id || !body.get('so_panels_document_version'))
					throw Error('Expected the original editor form.');
				body.set('save', 'Save Draft');
				body.set('post_title', label);
				if (password) {
					body.set('visibility', index === 2 ? 'public' : 'password');
					body.set('post_password', secret);
				} else {
					if (!body.has('_siteorigin_premium_metabox_save_nonce'))
						throw Error('Expected the Premium metabox.');
					const toggle_visibility = {
						target: index === 2 ? 'none' : 'content',
						action: index === 1 ? 'disable_logged_in' : 'disable_logged_out',
					};
					body.set('soprem-document', JSON.stringify({ toggle_visibility }));
				}
				const response = await fetch(form.getAttribute('action'), { method: 'POST', body });
				return response.status;
			},
			{ password, id, secret: values[index], index, label },
		);
		assert.equal(result, stale ? 409 : 200);
		const saved = await post(tab, id);
		assert.equal(saved.title.raw, stale ? 'New audience' : label);
		const expected = stale ? 1 : index;
		const chosen = saved.siteorigin_premium_meta?.toggle_visibility;
		assert.ok(
			password
				? saved.password === values[expected]
				: chosen?.target === (expected === 2 ? 'none' : 'content') &&
						chosen.action ===
							(expected === 1 ? 'disable_logged_in' : 'disable_logged_out'),
			'The Classic page has the wrong access setting.',
		);
	};
	const edit = async (tab, value) => {
		const board = classic(tab);
		await board.locator('.sop-card-main').first().click();
		await textbox(tab, 'Title').fill(value);
		await apply(tab);
		await board.locator('.sop-card-main').first().filter({ hasText: value }).waitFor();
	};
	await classic(page).waitFor();
	await edit(page, 'Opening walk');
	await send(page, 0, 'Initial audience');
	await visit(page);
	const before = await layout(page);
	assert.equal(before.widgets[0].title, 'Opening walk');
	const other = await page.context().newPage();
	await visit(other);
	await send(other, 1, 'New audience');
	await visit(other);
	assert.deepEqual(await layout(other), before);
	await page.bringToFront();
	await edit(page, 'Late walk');
	await control(classic(page), 'Live editor').click();
	const live = dialog(page);
	await control(live, 'Toggle editing panel').click();
	await page.clock.fastForward(5300);
	await control(live, 'Download edited layout').waitFor();
	await send(page, 2, 'Late change', true);
	assert.equal((await layout(page)).widgets[0].title, 'Late walk');
	await other.bringToFront();
	await edit(other, 'Current walk');
	await send(other, 2, 'Current change');
	await visit(other);
	assert.equal((await layout(other)).widgets[0].title, 'Current walk');
}

/** The two tabs can share both post content and signed-in user, yet
 * disagree about who can read it. Test real entity-only writes. */
export async function checkAccessChange(t, password = false) {
	const page = await session(t);
	const id = await seedGuide(page, true, walkingGuide(2));
	assert.ok(Number.isSafeInteger(id) && id > 0);
	t.after(() => cli('post', 'delete', String(id), '--force'));
	const board = await gutenberg(page, id);
	await board.waitFor();
	const values = [randomUUID(), randomUUID(), ''];
	const fields = (index) =>
		password
			? { password: values[index] }
			: {
					siteorigin_premium_meta: {
						toggle_visibility: {
							target: index === 2 ? 'none' : 'content',
							action: index === 1 ? 'disable_logged_in' : 'disable_logged_out',
						},
					},
				};
	const save = async (tab, index, stale = false) => {
		const error = await tab.evaluate(
			async ({ id, edits }) => {
				const key = ['postType', 'page', id];
				wp.data.dispatch('core/editor').editPost(edits);
				await wp.data.dispatch('core').saveEditedEntityRecord(...key);
				return wp.data.select('core').getLastEntitySaveError(...key)?.code;
			},
			{ id, edits: fields(index) },
		);
		assert.equal(error, stale ? 'so_layout_changed' : undefined);
		const saved = await post(tab, id);
		const expected = fields(stale ? 1 : index);
		// Report only whether the author-selected protection survived.
		const matches = password
			? saved.password === expected.password
			: ['target', 'action'].every(
					(key) =>
						saved.siteorigin_premium_meta?.toggle_visibility?.[key] ===
						expected.siteorigin_premium_meta.toggle_visibility[key],
				);
		assert.ok(matches, 'The saved document has the wrong access setting.');
		return saved.content.raw;
	};
	await save(page, 0);
	await save(page, 2);
	const initial = await save(page, 0);
	const other = await page.context().newPage();
	await (await gutenberg(other, id)).waitFor();
	const changed = await save(other, 1);
	assert.ok(initial === changed, 'The second restriction changed the underlying Layout.');
	await page.bringToFront();
	assert.ok((await save(page, 2, true)) === changed, 'A stale clear changed the page.');
	await board
		.locator('xpath=ancestor::*[@data-block][1]')
		.getByRole('button', { name: 'Download edited layout' })
		.waitFor();
	await other.bringToFront();
	await save(other, 2);
}

/** The entity editor may save only the changed fields. A document rule
 * still changes the HTML kept with each Layout for use without plugins. */
export async function checkDocumentVisibility(t) {
	const site = localSite(
		"'visibility' => class_exists('SiteOrigin_Premium') && SiteOrigin_Premium::single()->is_addon_active('plugin/toggle-visibility'),",
	);
	assert.equal(site.visibility, true, 'Enable the Premium Toggle Visibility add-on');
	const page = await session(t);
	const id = await seedGuide(page, true, walkingGuide(2));
	assert.ok(Number.isSafeInteger(id) && id > 0);
	t.after(() => cli('post', 'delete', String(id), '--force'));
	const board = await gutenberg(page, id);
	await board.waitFor();
	const path = '/wp/v2/pages/' + id;
	const requests = [];
	page.on('request', (request) => {
		const url = new URL(request.url());
		if (
			(url.searchParams.get('rest_route') ?? url.pathname).endsWith(path) &&
			['PUT', 'POST', 'PATCH'].includes(request.method())
		)
			requests.push({
				header: request.headers()['x-siteorigin-layout-base'],
				data: request.postDataJSON(),
			});
	});
	const metadata = (target) => ({
		siteorigin_premium_meta: {
			toggle_visibility: { target, action: 'disable_logged_out' },
		},
	});
	const entity = async (fields, conflict = false) => {
		const previous = requests.length;
		const error = await page.evaluate(
			async ({ id, fields }) => {
				const key = ['postType', 'page', id];
				wp.data.dispatch('core/editor').editPost(fields);
				await wp.data.dispatch('core').saveEditedEntityRecord(...key);
				return wp.data.select('core').getLastEntitySaveError(...key)?.code;
			},
			{ id, fields },
		);
		assert.equal(error, conflict ? 'so_layout_changed' : undefined);
		assert.equal(requests.length, previous + 1);
		const last = requests.at(-1);
		assert.equal(last.data.content, undefined);
		if (fields.siteorigin_premium_meta) assert.match(last.header, /^\d+:\d+:[a-f0-9]{64}$/);
		else assert.equal(last.header, undefined);
		return last;
	};
	const read = async () => {
		const saved = await post(page, id);
		const layouts = await page.evaluate(
			({ raw, name }) =>
				wp.blockSerializationDefaultParser
					.parse(raw)
					.filter((block) => block.blockName === name),
			{ raw: saved.content.raw, name: blockName },
		);
		assert.equal(layouts.length, 2);
		return { saved, layouts };
	};
	const initial = await read();
	assert.ok(initial.layouts.every((layout) => layout.innerHTML.trim()));
	// Standalone API clients and unrelated entity fields are left alone.
	await page.evaluate(
		({ id, path, meta }) => wp.apiFetch({ path, method: 'POST', data: { id, ...meta } }),
		{ id, path, meta: metadata('none') },
	);
	assert.equal(requests.length, 1);
	assert.equal(requests[0].header, undefined);
	await entity({ excerpt: 'Morning walks' });
	const covered = await entity({ ...metadata('content'), excerpt: 'Harbour guide' });
	assert.equal(covered.data.excerpt, 'Harbour guide');
	const hidden = await read();
	assert.ok(
		hidden.layouts.every((layout) => !layout.innerHTML.trim() && !layout.attrs.contentPreview),
	);
	assert.deepEqual(
		hidden.layouts.map((x) => x.attrs.panelsData),
		initial.layouts.map((x) => x.attrs.panelsData),
	);
	assert.equal(hidden.saved.excerpt.raw, 'Harbour guide');

	if (await board.locator('.sop-preview-edit').count())
		await board.locator('.sop-preview-edit').press('Enter');
	await board.locator('.sop-card-main').first().click();
	await textbox(page, 'Title').fill('Under the bridge');
	await dialog(page).getByRole('checkbox', { name: 'Save all changes now' }).check();
	await apply(page);
	await board.getByText('Changes saved.', { exact: true }).waitFor();
	const edited = await read();
	assert.equal(edited.layouts[0].attrs.panelsData.widgets[0].title, 'Under the bridge');
	assert.ok(edited.layouts.every((layout) => !layout.innerHTML.trim()));
	await entity(metadata('none'));
	const shown = await read();
	assert.ok(shown.layouts.every((layout) => layout.innerHTML.trim()));
	assert.equal(shown.saved.excerpt.raw, 'Harbour guide');
	assert.deepEqual(shown.layouts[1].attrs.panelsData, initial.layouts[1].attrs.panelsData);

	const other = await page.context().newPage();
	await gutenberg(other, id);
	await other.evaluate(() => {
		const first = wp.data.select('core/block-editor').getBlocks()[0];
		wp.data.dispatch('core/block-editor').updateBlockAttributes(first.clientId, {
			content: 'A different editor changed this paragraph.',
		});
	});
	await saveBlock(other);
	const latest = (await post(other, id)).content.raw;
	assert.match(latest, /different editor/);
	await page.bringToFront();
	await entity(metadata('content'), true);
	const unchanged = await post(page, id);
	assert.equal(unchanged.content.raw, latest);
	assert.equal(unchanged.siteorigin_premium_meta.toggle_visibility.target, 'none');
	await board
		.locator('xpath=ancestor::*[@data-block][1]')
		.getByRole('button', { name: 'Download edited layout' })
		.waitFor();
}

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
