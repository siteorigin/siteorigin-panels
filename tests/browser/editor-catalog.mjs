import assert from 'node:assert/strict';
import { cli, localSite, mountFixture } from './editor-cli.mjs';
import { session, url } from './session.mjs';
import {
	apply,
	classic,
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
} from './editor-page.mjs';

function preserveOptions(t) {
	const options = ['siteorigin_panels_settings', 'siteorigin_installer', 'siteorigin_css_mode'];
	const fields =
		"'settings' => array_map(static function($key) { return wp_json_encode(get_option($key, null)); }, " +
		JSON.stringify(options) +
		"), 'classes' => array_keys(SiteOrigin\\Panels\\Historic::WIDGETS),";
	const before = localSite(fields);
	t.after(() => {
		const current = localSite(fields);
		for (const [index, name] of options.entries()) {
			const value = before.settings[index];
			if (value === current.settings[index]) continue;
			if (value === 'null') cli('option', 'delete', name);
			else cli('option', 'update', name, value, '--format=json');
		}
		assert.deepEqual(localSite(fields).settings, before.settings);
	});
	return before.classes;
}

async function enable(page, enabled) {
	await page.goto(url('wp-admin/options-general.php?page=siteorigin_panels'));
	const panel = page.locator('[data-so-preferences]');
	await panel.locator('a[href="#so-widgets"]').click();
	const checkboxes = [
		panel.locator('#so-pref-bundled-widgets'),
		panel.locator('#so-pref-recommended-widgets'),
	];
	for (const item of checkboxes) await item.setChecked(enabled);
	await panel.locator('#submit').click();
	await panel.locator('.notice-success').waitFor();
	for (const item of checkboxes) assert.equal(await item.isChecked(), enabled);
}

async function checkPicker(page, board, classes, enabled, recommended = false) {
	await board.locator('.sop-add-widget').click();
	const popup = dialog(page);
	const archives = popup.locator('[data-so-widget="WP_Widget_Archives"]');
	await archives.waitFor();
	const offered = await popup
		.locator('[data-so-widget]')
		.evaluateAll((cards) => cards.map((item) => item.dataset.soWidget));
	for (const name of classes) assert.equal(offered.includes(name), enabled, name);
	assert.equal((await archives.innerText()).includes('Harbour archives'), recommended);
	if (recommended) {
		const tab = control(popup, 'Recommended');
		if (await tab.isVisible()) await tab.click();
		else
			await popup
				.getByRole('combobox', { name: 'Widget group' })
				.selectOption({ label: 'Recommended' });
		await archives.waitFor();
		if (offered.includes('WP_Widget_Black_Studio_TinyMCE'))
			await popup.locator('[data-so-widget="WP_Widget_Black_Studio_TinyMCE"]').waitFor();
	}
	await page.keyboard.press('Escape');
	await popup.waitFor({ state: 'hidden' });
}

export async function checkWidgetCatalog(t) {
	const classes = preserveOptions(t);
	assert.equal(classes.length, 10);
	const page = await session(t);
	const src = url('wp-includes/images/w-logo-blue.png');
	const href = url('?trail=west');
	async function inspect(block, id) {
		const board = block ? await gutenberg(page, id) : id ? classic(page) : await draft(page);
		const widget = block
			? 'siteorigin_panels_widgets_image'
			: 'SiteOrigin_Panels_Widgets_Image';
		if (!id) {
			const original = {
				grids: [{ cells: 1 }],
				grid_cells: [{ grid: 0, weight: 1 }],
				widgets: [{ src, href: '', panels_info: { grid: 0, cell: 0, class: widget } }],
			};
			if (block) await insert(page, { panelsData: original });
			else await page.evaluate((data) => window.soPanelsBuilderView.setData(data), original);
		} else if (!block)
			await open(page, 'post.php?post=' + id + '&action=edit&siteorigin_panels=1');
		await board.waitFor();
		const edit = board.locator('.sop-preview-edit');
		if (await edit.count()) await edit.click();
		const card = board.locator('.sop-card-main');
		await card.getByText('Image (PB)', { exact: true }).waitFor();
		assert.equal(await board.locator('.sop-card--unavailable').count(), 0);
		await card.click();
		const modal = dialog(page);
		await modal.getByText('Edit Image (PB)', { exact: true }).waitFor();
		assert.equal(await modal.locator('input[name$="[src]"]').inputValue(), src);
		const link = modal.locator('input[name$="[href]"]');
		assert.equal(await link.inputValue(), id ? href : '');
		if (id) {
			await page.keyboard.press('Escape');
			await modal.waitFor({ state: 'hidden' });
			const data = block
				? (await getBlocks(page))[0].attributes.panelsData
				: await layout(page);
			assert.equal(data.widgets[0].panels_info.class, widget);
			return board;
		}
		await link.fill(href);
		await apply(page);
		await modal.waitFor({ state: 'hidden' });
		const data = block ? (await getBlocks(page))[0].attributes.panelsData : await layout(page);
		assert.equal(data.widgets[0].panels_info.class, widget);
		assert.equal(data.widgets[0].href, href);
		return block ? saveBlock(page) : saveClassic(page);
	}

	await enable(page, false);
	const pages = new Map();
	for (const block of [false, true]) {
		const id = await inspect(block);
		pages.set(block, id);
		await checkPicker(page, await inspect(block, id), classes, false);
	}
	const detach = mountFixture(
		t,
		'so-panels-test-recommendation.php',
		new URL('./editor-recommendation.php', import.meta.url),
	);
	await enable(page, true);
	for (const [block, id] of pages)
		await checkPicker(page, await inspect(block, id), classes, true, true);
	// Removing the theme recommendation alone must refresh the picker.
	detach();
	for (const [block, id] of pages)
		await checkPicker(page, await inspect(block, id), classes, true);
	await enable(page, false);
	for (const [block, id] of pages)
		await checkPicker(page, await inspect(block, id), classes, false);
}
