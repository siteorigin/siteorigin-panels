import assert from 'node:assert/strict';
import { readlinkSync, realpathSync, symlinkSync, unlinkSync } from 'node:fs';
import { join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';
import { cli, localSite, mountFixture } from './editor-cli.mjs';
import { session, url } from './session.mjs';
import {
	apply,
	classic,
	classicEditorReady,
	control,
	dialog,
	draft,
	getBlocks,
	gutenberg,
	insert,
	layout,
	open,
	saveBlock,
	saveClassic,
	textbox,
} from './editor-page.mjs';

const name = 'siteorigin\\panels\\tests\\recovery\\Ferry_Guide';
const payload = {
	port: 'La Côte',
	regions: { fr: {}, en: { 0: 'Harbour' }, ar: [] },
	version: 0,
	closed: false,
	panels_info: { class: name, grid: 0, cell: 0, id: 1, widget_id: 'test-ferry' },
};

// Only this test's disposable plugin may be activated or deactivated.
function provider(t) {
	const config =
		"'dir' => WP_PLUGIN_DIR, 'plugins' => array_values(get_option('active_plugins')), 'raw' => wp_json_encode(get_option('active_plugins')), 'recent' => wp_json_encode(get_option('recently_activated', null)),";
	const before = localSite(config);
	const { dir, plugins, raw } = before;
	const slug = 'so-panels-test-ferry';
	assert.ok(!relative(realpathSync(process.env.WP_ROOT), realpathSync(dir)).startsWith('..'));
	assert.ok(!plugins.includes(slug + '.php'));
	const source = fileURLToPath(new URL('./editor-provider.php', import.meta.url));
	const file = join(dir, slug + '.php');
	symlinkSync(source, file);
	function toggle(active) {
		assert.equal(readlinkSync(file), source);
		const change = active
			? "$ok=activate_plugin('" +
				slug +
				".php'); if(is_wp_error($ok))WP_CLI::error($ok->get_error_message());"
			: "deactivate_plugins('" + slug + ".php');";
		cli('eval', "require_once ABSPATH.'wp-admin/includes/plugin.php';" + change);
		assert.equal(localSite(config).plugins.includes(slug + '.php'), active);
	}
	t.after(() => {
		assert.equal(readlinkSync(file), source);
		if (localSite(config).plugins.includes(slug + '.php')) toggle(false);
		unlinkSync(file);
		const current = localSite(config);
		assert.deepEqual([...current.plugins].sort(), [...plugins].sort());
		if (current.raw !== raw) cli('option', 'update', 'active_plugins', raw, '--format=json');
		assert.deepEqual(localSite(config), before);
	});
	return toggle;
}

async function classicImport(page) {
	const content = '<p>Ferries <em>every hour</em></p>';
	await draft(page);
	const id = await page.evaluate(
		async (content) =>
			(
				await wp.apiFetch({
					path: '/wp/v2/pages',
					method: 'POST',
					data: { status: 'draft', title: 'Ferry crossing', content },
				})
			).id,
		content,
	);
	await open(page, 'post.php?post=' + id + '&action=edit&siteorigin_panels=1');
	const board = classic(page);
	await control(page, 'Use existing content').waitFor();
	await classicEditorReady(page);
	await control(page, 'Use existing content').click();
	if (await dialog(page).count()) await control(dialog(page), 'Import content').click();
	await board.locator('.sop-card-main').waitFor();
	const doc = await layout(page);
	const widget = doc.widgets[0];
	assert.equal(widget.panels_info.class, 'wp_widget_custom_html');
	assert.equal(widget.content, content);
	assert.equal(widget.text, undefined);
	return doc;
}

export async function checkRestoredProvider(t) {
	mountFixture(
		t,
		'so-panels-test-guide.php',
		new URL('./editor-provider-guide.php', import.meta.url),
	);
	const toggle = provider(t);
	const page = await session(t);
	const original = await classicImport(page);
	original.widgets.push(payload);
	const modal = dialog(page);
	const posts = new Map();

	async function visit(block, id) {
		const board = block ? await gutenberg(page, id) : classic(page);
		if (!id) {
			if (block) await insert(page, { panelsData: original });
			else await page.evaluate((data) => window.soPanelsBuilderView.setData(data), original);
		} else if (!block)
			await open(page, 'post.php?post=' + id + '&action=edit&siteorigin_panels=1');
		await board.waitFor();
		if (await board.locator('.sop-preview-edit').count())
			await board.locator('.sop-preview-edit').click();
		await board.locator('.sop-card-main').nth(1).waitFor();
		return board;
	}
	async function stored(block, port) {
		const data = block ? (await getBlocks(page))[0].attributes.panelsData : await layout(page);
		const [intro, guide] = data.widgets;
		assert.equal(intro.content, original.widgets[0].content);
		assert.equal(guide.panels_info.class, name);
		assert.equal(guide.port, port);
		assert.deepEqual(guide.regions, payload.regions);
		assert.equal(guide.version, 0);
		assert.equal(guide.closed, false);
	}
	async function unavailable(board, port = payload.port) {
		const card = board.locator('.sop-card--unavailable');
		await card.getByText('Widget unavailable', { exact: true }).waitFor();
		await card.locator('.sop-card-main').click();
		await modal.getByText(/Its saved settings have been kept/).waitFor();
		await modal.getByText(port, { exact: true }).waitFor();
		const link = modal.getByRole('link', { name: 'Review installed plugins' });
		assert.equal(await link.getAttribute('href'), url('wp-admin/plugins.php'));
		assert.equal(await link.getAttribute('target'), '_blank');
		assert.equal(await modal.locator('input[name="port"]').count(), 0);
		assert.ok(await modal.locator('.sop-main-actions .sop-primary').isDisabled());
	}
	for (const block of [false, true]) {
		const board = await visit(block);
		assert.equal(
			await page.evaluate(() => !!window.SiteOriginPanelsConfig.widgetFormAjax),
			block,
		);
		await unavailable(board);
		await control(modal, 'Cancel').click();
		await stored(block, payload.port);
		posts.set(block, block ? await saveBlock(page) : await saveClassic(page));
	}
	for (const [block, id] of posts) {
		const board = await visit(block, id);
		await stored(block, payload.port);
		await unavailable(board);
		await control(modal, 'Retry').focus();
		const again = page.waitForResponse((response) =>
			block
				? response.request().postData()?.includes('so_panels_widget_input')
				: /siteorigin-panels(?:%2f|\/)v3(?:%2f|\/)form\b/i.test(response.url()),
		);
		await page.keyboard.press('Enter');
		assert.equal((await again).status(), 200);
		await page.waitForFunction(() => document.activeElement.matches('[data-so-retry-form]'));
		toggle(true);
		await page.keyboard.press('Enter');
		const port = textbox(page, 'Port of call');
		assert.equal(await port.inputValue(), payload.port);
		assert.equal(
			await port.evaluate((field) => field.ownerDocument.activeElement === field),
			true,
		);
		await port.fill('West quay');
		await apply(page);
		await modal.waitFor({ state: 'hidden' });
		await stored(block, 'West quay');
		assert.equal(await board.locator('.sop-card--unavailable').count(), 0);
		await board
			.locator('.sop-card-main')
			.nth(1)
			.getByText('Ferry Guide', { exact: true })
			.waitFor();
		if (block) await saveBlock(page);
		else await saveClassic(page);
		const ready = await visit(block, id);
		await stored(block, 'West quay');
		assert.equal(
			await page.evaluate(
				() => window.SiteOriginPanelsConfig.widgets.FerryGuideSidebar.registeredClass,
			),
			'SiteOrigin\\Panels\\Tests\\Recovery\\Ferry_Guide',
		);
		await ready
			.locator('.sop-card-main')
			.nth(1)
			.getByText('Ferry Guide', { exact: true })
			.click();
		assert.equal(await port.inputValue(), 'West quay');
		await control(modal, 'Cancel').click();
		toggle(false);
		const disabled = await visit(block, id);
		await stored(block, 'West quay');
		await unavailable(disabled, 'West quay');
		await control(modal, 'Cancel').click();
	}
}

export async function checkProviderFields(t) {
	mountFixture(t, 'so-panels-test-ferry.php', new URL('./editor-provider.php', import.meta.url));
	mountFixture(
		t,
		'so-panels-test-guide.php',
		new URL('./editor-provider-guide.php', import.meta.url),
	);
	const page = await session(t);
	const original = {
		grids: [{ cells: 1 }],
		grid_cells: [{ grid: 0, weight: 1 }],
		widgets: [{ ...payload, sailings: ['1'], retired: { option: 'deleted by filter' } }],
	};
	const modal = dialog(page);
	for (const block of [false, true]) {
		const board = block ? await gutenberg(page) : await draft(page);
		if (block) await insert(page, { panelsData: original });
		else await page.evaluate((data) => window.soPanelsBuilderView.setData(data), original);
		await board.waitFor();
		if (await board.locator('.sop-preview-edit').count())
			await board.locator('.sop-preview-edit').click();
		await board.locator('.sop-card-main').click();
		assert.equal(
			await page.evaluate(() => !!window.SiteOriginPanelsConfig.widgetFormAjax),
			block,
		);
		await modal.getByRole('listbox', { name: 'Sailings' }).selectOption(['0', '2']);
		await modal.getByRole('checkbox', { name: 'Return ticket' }).check();
		assert.equal(await modal.getByRole('checkbox', { name: 'Alerts' }).isChecked(), false);
		await apply(page);
		await modal.waitFor({ state: 'hidden' });
		const verify = async () => {
			const data = block
				? (await getBlocks(page))[0].attributes.panelsData
				: await layout(page);
			const [guide] = data.widgets;
			assert.deepEqual(guide.sailings, ['0', '2']);
			assert.equal(guide.return, true);
			assert.equal(guide.alerts, undefined);
			assert.equal(guide.retired, undefined);
			assert.deepEqual(guide.regions, payload.regions);
		};
		await verify();
		if (block) await gutenberg(page, await saveBlock(page));
		else await saveClassic(page);
		await verify();
	}
}
