import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { existsSync, mkdirSync, readlinkSync, rmdirSync, symlinkSync, unlinkSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { session, url } from './session.mjs';
import {
	apply,
	blockName,
	control,
	dialog,
	open,
	textbox,
	whileValidating,
} from './editor-page.mjs';

const id = 'so-panels-test-sidebar';
const section = 'sidebar-widgets-' + id;
const option = 'so_panels_test_sidebar';
const { WP_CLI_PATH, WP_ROOT, WP_BASE_URL, WP_USER } = process.env;

function cli(...args) {
	return execFileSync(
		'php',
		['-d', 'memory_limit=512M', WP_CLI_PATH, '--path=' + WP_ROOT, '--user=' + WP_USER, ...args],
		{ encoding: 'utf8' },
	).trim();
}

function clearSidebar() {
	const widgets = JSON.parse(cli('widget', 'list', id, '--format=json'));
	for (const widget of widgets) {
		assert.match(widget.id, /^(?:block|siteorigin-panels-builder)-\d+$/);
		cli('widget', 'delete', widget.id);
	}
}

function installFixture(t) {
	assert.ok(WP_CLI_PATH && WP_ROOT, 'Set WP_CLI_PATH and WP_ROOT on a disposable Vantage site');
	assert.ok(['localhost', '127.0.0.1', '[::1]'].includes(new URL(WP_BASE_URL).hostname));
	const site = JSON.parse(
		cli(
			'eval',
			`echo wp_json_encode( [
			'url' => untrailingslashit( site_url() ),
			'environment' => wp_get_environment_type(),
			'multisite' => is_multisite(),
			'theme' => wp_is_block_theme(),
			'admin' => current_user_can( 'manage_options' ),
			'dir' => WPMU_PLUGIN_DIR,
			'option' => get_option( 'so_panels_test_sidebar', null ),
			'widgets' => get_option( 'sidebars_widgets' )['so-panels-test-sidebar'] ?? [],
			'registered' => is_registered_sidebar( 'so-panels-test-sidebar' ),
		] );`,
		),
	);
	assert.equal(site.url, WP_BASE_URL.replace(/\/$/, ''));
	assert.equal(site.environment, 'local');
	assert.equal(site.multisite, false);
	assert.equal(site.theme, false, 'Use a classic theme with widget support');
	assert.equal(site.admin, true);
	assert.equal(site.option, null, 'This site already has a sidebar fixture');
	assert.equal(site.registered, false);
	assert.deepEqual(site.widgets, [], 'The test sidebar must be empty');
	const directoryExists = existsSync(site.dir);
	if (!directoryExists) mkdirSync(site.dir);
	const fixture = fileURLToPath(new URL('./editor-sidebar.php', import.meta.url));
	const path = join(site.dir, 'so-panels-test-sidebar.php');
	// Symlink creation refuses to overwrite another fixture. Remove only
	// records created in the new, initially empty sidebar on this test site.
	symlinkSync(fixture, path);
	let installed = false;
	t.after(() => {
		assert.equal(readlinkSync(path), fixture);
		try {
			if (installed) clearSidebar();
		} finally {
			try {
				if (installed) cli('option', 'delete', option);
			} finally {
				unlinkSync(path);
				if (!directoryExists) rmdirSync(site.dir);
			}
		}
	});
	cli('option', 'add', option, 'classic');
	installed = true;
}

async function newCompass(page, board, marker) {
	await control(board, 'One column').click();
	await board.locator('.sop-add-widget').first().click();
	const pick = dialog(page).locator('[data-so-widget="SiteOrigin_Panels_Test_Compass"]');
	assert.match(await pick.innerText(), /Trail guide & route marker/);
	await pick.click();
	await textbox(page, 'Route marker').fill(marker);
	assert.equal(
		await dialog(page).getByRole('checkbox', { name: 'Save all changes now' }).count(),
		0,
	);
}

async function classicBoard(page, create) {
	await open(page, 'widgets.php');
	const side = page.locator('#' + id);
	const card = side.locator('.widget').first();
	if (create) {
		await page
			.locator('#widget-list .widget[id*="siteorigin-panels-builder"] .widget-top')
			.click();
		const chooser = page.locator('.widgets-chooser:visible');
		await chooser.getByText('Page Builder test sidebar', { exact: true }).click();
		await control(chooser, 'Add Widget').click();
	} else {
		if (!(await card.isVisible())) await side.locator('.sidebar-name').click();
		await card.locator('.widget-top').click();
	}
	const board = card.locator('.sop-builder').first();
	await board.waitFor();
	const field = card.locator('[data-so-nested] > textarea');
	assert.match(
		await field.getAttribute('name'),
		/^widget-siteorigin-panels-builder\[\d+\]\[panels_data\]$/,
	);
	assert.equal(await field.isDisabled(), true);
	return { board, card, field };
}

async function publicMarker(page, marker) {
	await page.goto(url(''), { waitUntil: 'domcontentloaded' });
	const compass = page.locator('[data-test-sidebar] [data-test-compass]');
	assert.equal(await compass.count(), 1);
	assert.equal(await compass.innerText(), marker);
}

async function classic(page, marker) {
	const { board, card, field } = await classicBoard(page, true);
	await newCompass(page, board, marker);
	await apply(page);
	await dialog(page).waitFor({ state: 'hidden' });
	assert.equal(await field.isDisabled(), false);
	assert.equal(JSON.parse(await field.inputValue()).widgets[0].marker, marker);
	const [saved] = await Promise.all([
		page.waitForResponse(
			(r) =>
				r.url().includes('admin-ajax.php') &&
				r.request().postData()?.includes('action=save-widget'),
		),
		card.locator('.widget-control-save').click(),
	]);
	assert.equal(saved.ok(), true);
	await board.locator('.sop-card-main').waitFor();
	await publicMarker(page, marker);
}

async function blockBoard(page, create) {
	await open(page, 'widgets.php');
	await page.waitForFunction(
		(id) =>
			wp.data
				.select('core/block-editor')
				?.getBlocks()
				.some((b) => b.attributes.id === id),
		id,
	);
	const close = page
		.locator('.components-modal__screen-overlay .components-modal__header button')
		.first();
	if (await close.isVisible()) await close.click();
	await page.evaluate(
		({ id, name, create }) => {
			const store = wp.data.select('core/block-editor');
			const area = store.getBlocks().find((b) => b.attributes.id === id);
			wp.data.dispatch('core/edit-widgets').setIsWidgetAreaOpen(area.clientId, true);
			if (create)
				wp.data
					.dispatch('core/block-editor')
					.insertBlocks(wp.blocks.createBlock(name), undefined, area.clientId);
		},
		{ id, name: blockName, create },
	);
	const board = page.locator('[data-widget-area-id="' + id + '"] [data-so-editor="block"]');
	await board.waitFor();
	if (await board.locator('.sop-preview-edit').count())
		await board.locator('.sop-preview-edit').click();
	return board;
}

async function blocks(page, marker) {
	const board = await blockBoard(page, true);
	await newCompass(page, board, marker);
	await whileValidating(page, async () => {
		const status = await page.evaluate(() => {
			const widgets = wp.data.select('core/edit-widgets');
			return [widgets.isWidgetSavingLocked(), widgets.isSavingWidgetAreas()];
		});
		assert.deepEqual(status, [true, false]);
		const update = page
			.locator('button')
			.filter({ hasText: /^Update$/ })
			.first();
		assert.equal(await update.getAttribute('aria-disabled'), 'true');
	});
	await page.waitForFunction(() => {
		const widgets = wp.data.select('core/edit-widgets');
		return (
			!widgets.isWidgetSavingLocked() &&
			!widgets.isSavingWidgetAreas() &&
			!widgets.getEditedWidgetAreas().length
		);
	});
	await publicMarker(page, marker);
}

async function customize(page, mode, marker, edited) {
	await open(page, 'customize.php');
	await page.waitForFunction((id) => wp.customize?.section?.(id)?.active.get(), section);
	await page.evaluate((id) => wp.customize.section(id).expand(), section);
	const target = page.locator('#sub-accordion-section-' + section);
	if (mode === 'classic') await target.locator('.widget-top').first().click();
	const board = target.locator('.sop-builder').first();
	await board.waitFor();
	if (await control(page, 'Got it').isVisible()) await control(page, 'Got it').click();
	if (await board.locator('.sop-preview-edit').count())
		await board.locator('.sop-preview-edit').click();
	await board.locator('.sop-card-main').click();
	assert.equal(await textbox(page, 'Route marker').inputValue(), marker);
	await textbox(page, 'Route marker').fill(edited);
	// A modal underneath the Customizer preview cannot receive this click.
	await apply(page);
	await dialog(page).waitFor({ state: 'hidden' });
	await page.waitForFunction(() => !wp.customize.state('saved').get());
	const keys = await page.evaluate(() => Object.keys(wp.customize.dirtyValues()));
	const name =
		mode === 'classic' ? /^widget_siteorigin-panels-builder\[\d+\]$/ : /^widget_block\[\d+\]$/;
	assert.ok(keys.some((key) => name.test(key)));
	await page.waitForFunction(
		(marker) =>
			[...document.querySelectorAll('#customize-preview iframe')].some(
				(iframe) =>
					iframe.contentDocument?.querySelector('[data-test-sidebar] [data-test-compass]')
						?.textContent === marker,
			),
		edited,
	);
	assert.equal(
		await page.evaluate(() => wp.customize.state('selectedChangesetStatus').get()),
		'publish',
	);
	await page.locator('#save').click();
	await page.waitForFunction(
		() => wp.customize.state('saved').get() && !wp.customize.state('saving').get(),
	);
	await publicMarker(page, edited);
	const reloaded =
		mode === 'classic'
			? (await classicBoard(page, false)).board
			: await blockBoard(page, false);
	await reloaded.locator('.sop-card-main').click();
	assert.equal(await textbox(page, 'Route marker').inputValue(), edited);
	await control(dialog(page), 'Cancel').click();
}

export async function checkSidebars(t) {
	installFixture(t);
	const page = await session(t);
	const previews = [];
	page.on('request', (request) => {
		if (/siteorigin-panels(?:%2f|\/)v3(?:%2f|\/)preview\b/i.test(request.url()))
			previews.push(request.postDataJSON().postId);
	});
	await classic(page, 'Headland & reef');
	await customize(page, 'classic', 'Headland & reef', 'Cliffs & sea');
	clearSidebar();
	cli('option', 'update', option, 'blocks');
	await blocks(page, 'Fog & rock');
	await customize(page, 'blocks', 'Fog & rock', 'Crossing & tide');
	assert.ok(previews.length > 0);
	assert.deepEqual([...new Set(previews)], [0], 'Sidebars must not edit the previewed post');
}
