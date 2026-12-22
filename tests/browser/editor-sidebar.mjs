import assert from 'node:assert/strict';
import { classicSite, cli } from './editor-cli.mjs';
import { existsSync, mkdirSync, readlinkSync, rmdirSync, symlinkSync, unlinkSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { session, url } from './session.mjs';
import {
	apply,
	blockName,
	control,
	dialog,
	draft,
	layout,
	open,
	textbox,
	whileValidating,
} from './editor-page.mjs';

const id = 'so-panels-test-sidebar';
const section = 'sidebar-widgets-' + id;
const option = 'so_panels_test_sidebar';

function clearSidebar() {
	const widgets = JSON.parse(cli('widget', 'list', id, '--format=json'));
	for (const widget of widgets) {
		assert.match(widget.id, /^(?:block|siteorigin-panels-builder)-\d+$/);
		cli('widget', 'delete', widget.id);
	}
}

export function installFixture(t, mode = 'classic') {
	const site = classicSite(`
		'dir' => WPMU_PLUGIN_DIR,
		'option' => get_option( 'so_panels_test_sidebar', null ),
		'widgets' => get_option( 'sidebars_widgets' )['so-panels-test-sidebar'] ?? [],
		'registered' => is_registered_sidebar( 'so-panels-test-sidebar' ),
	`);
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
	cli('option', 'add', option, mode);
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

export async function blockBoard(page, create) {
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

async function leave(page, keep) {
	const warning = page.waitForEvent('dialog').then(async (prompt) => {
		if (keep) await prompt.dismiss();
		else await prompt.accept();
		return prompt.type();
	});
	// Dismissing beforeunload cancels navigation. No load event follows.
	if (keep) await page.evaluate(() => window.location.reload());
	else assert.equal((await page.reload({ waitUntil: 'domcontentloaded' })).ok(), true);
	assert.equal(
		await warning,
		'beforeunload',
		'WordPress should warn before discarding the applied widget',
	);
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
	const again = await blockBoard(page, false);
	await again.locator('.sop-card-main').click();
	await textbox(page, 'Route marker').fill('Leave without saving');
	await apply(page);
	await dialog(page).waitFor({ state: 'hidden' });
	assert.equal(
		await page.evaluate(
			() => wp.data.select('core/edit-widgets').getEditedWidgetAreas().length,
		),
		1,
	);
	await leave(page, false);
	await publicMarker(page, marker);
}

export async function openCustomizer(page, mode, path = 'customize.php') {
	await open(page, path);
	await page.waitForFunction(
		(id) =>
			wp.customize?.section?.(id)?.active.get() &&
			wp.customize.state('previewerAlive')?.get(),
		section,
	);
	// Wait for core to finish mounting the parent panel before opening
	// the sidebar. A first-time author can otherwise miss its change event.
	await page.locator('#accordion-panel-widgets > .accordion-section-title').click();
	await page.locator('#accordion-section-' + section + ' > .accordion-section-title').click();
	const target = page.locator('#sub-accordion-section-' + section);
	if (mode === 'classic') await target.locator('.widget-top').first().click();
	const board = target.locator('.sop-builder').first();
	if (mode === 'blocks') {
		// Core replaces the sidebar editor with a welcome guide on the first visit.
		const welcome = control(target, 'Got it');
		await board.or(welcome).first().waitFor();
		if (await welcome.isVisible()) await welcome.click();
	}
	await board.waitFor();
	if (await board.locator('.sop-preview-edit').count())
		await board.locator('.sop-preview-edit').click();
	return { target, board };
}

async function customize(page, mode, marker, edited) {
	const { target, board } = await openCustomizer(page, mode);
	await board.locator('.sop-card-main').click();
	assert.equal(await textbox(page, 'Route marker').inputValue(), marker);
	await textbox(page, 'Route marker').fill(edited);
	// A modal underneath the Customizer preview cannot receive this click.
	await apply(page);
	await dialog(page).waitFor({ state: 'hidden' });
	if (mode === 'blocks') {
		assert.equal(await page.evaluate(() => wp.customize.state('saved').get()), false);
		await leave(page, true);
		await target.locator('.customize-section-back').first().click();
		await page.waitForFunction((id) => !wp.customize.section(id).expanded.get(), section);
		await page.evaluate((id) => wp.customize.section(id).expand(), section);
		await board.waitFor();
	} else {
		await page.waitForFunction(() => !wp.customize.state('saved').get());
	}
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
	if (mode === 'classic') {
		// The PHP filter restricts this specific marker to instance edits.
		assert.equal(await control(reloaded, 'Add row').count(), 0);
		assert.equal(await control(reloaded, 'Live editor').count(), 0);
		assert.equal(await reloaded.locator('.sop-card-main').isEnabled(), true);
	}
	await reloaded.locator('.sop-card-main').click();
	assert.equal(await textbox(page, 'Route marker').inputValue(), edited);
	await control(dialog(page), 'Cancel').click();
}

export async function checkLegacySidebar(t) {
	installFixture(t);
	const page = await session(t);
	await classic(page, 'Coastline');
	const { target, board } = await openCustomizer(page, 'classic');
	assert.equal(await page.locator('#so-widgets-bundle-tpl-preview-dialog').count(), 1);
	await page.evaluate(() => {
		window.providerErrors = [];
		wp.hooks.addAction('siteorigin.panels.extensionError', 'test/sidebar', (error, event) => {
			window.providerErrors.push([event, error.message]);
		});
	});
	await board.locator('.sop-add-widget').first().click();
	const modal = dialog(page);
	await modal.locator('[data-so-widget="SiteOrigin_Widget_Accordion_Widget"]').click();
	const panels = modal
		.locator('.siteorigin-widget-field-repeater[data-repeater-name="panels"]')
		.first();
	await panels
		.locator(':scope > .siteorigin-widget-field-repeater-items.ui-sortable')
		.waitFor({ state: 'attached' });
	await panels.locator(':scope > .siteorigin-widget-field-repeater-add').click();
	const item = panels
		.locator(
			':scope > .siteorigin-widget-field-repeater-items > .siteorigin-widget-field-repeater-item',
		)
		.first();
	const title = item.locator('input[name$="[title]"]').first();
	await title.waitFor({ state: 'attached' });
	if (!(await title.isVisible()))
		await item.locator('.siteorigin-widget-field-repeater-item-top').first().click();
	await title.fill('Mountain trails');
	await item
		.frameLocator('iframe[id$="_ifr"]')
		.first()
		.locator('body')
		.fill('Climb with a guide');
	await modal.locator('.siteorigin-widget-preview-button').first().click();
	const preview = page.locator('body > .so-widgets-dialog');
	await preview
		.frameLocator('iframe')
		.getByText('Mountain trails', { exact: true })
		.first()
		.waitFor();
	// A template behind the Customizer or the Page Builder modal cannot
	// receive this click even when the preview content has rendered.
	await preview.locator('.close').click();
	await preview.waitFor({ state: 'hidden' });
	await apply(page);
	await modal.waitFor({ state: 'hidden' });
	const stored = await target.locator('[data-so-nested] > textarea').inputValue();
	assert.match(stored, /Mountain trails/);
	assert.match(stored, /Climb with a guide/);
	await page.waitForFunction(() =>
		[...document.querySelectorAll('#customize-preview iframe')].some((frame) =>
			frame.contentDocument
				?.querySelector('[data-test-sidebar]')
				?.textContent.includes('Mountain trails'),
		),
	);
	assert.deepEqual(await page.evaluate(() => window.providerErrors), []);
	await leave(page, true);
	const published = await page.context().newPage();
	await publicMarker(published, 'Coastline');
	assert.doesNotMatch(
		await published.locator('[data-test-sidebar]').innerText(),
		/Mountain trails/,
	);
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
	await hiddenSidebarWidget(page);
	clearSidebar();
	cli('option', 'update', option, 'blocks');
	await blocks(page, 'Fog & rock');
	await customize(page, 'blocks', 'Fog & rock', 'Crossing & tide');
	clearSidebar();
	await checkBundleFields(page, t);
	assert.ok(previews.length > 0);
	assert.deepEqual([...new Set(previews)], [0], 'Sidebars must not edit the previewed post');
	await nestedControls(page);
}

async function hiddenSidebarWidget(page) {
	const restored = cli(
		'eval',
		`
			$ids=wp_get_sidebars_widgets()['${id}']??array();
			if(count($ids)!==1 || !preg_match('/^siteorigin-panels-builder-([0-9]+)$/',$ids[0],$match))return;
			$saved=get_option('widget_siteorigin-panels-builder');
			$slot=(int)$match[1];
			if(($saved[$slot]['panels_data']['widgets'][0]['marker']??'')!=='Cliffs & sea')return;
			$saved[$slot]['panels_data']['widgets'][]=array(
				'title'=>'Historic sidebar item','text'=>'Below the dunes',
				'info'=>array('class'=>'WP_Widget_Text','grid'=>0,'cell'=>0,'widget_id'=>'archived'),
			);
			if(update_option('widget_siteorigin-panels-builder',$saved))echo 'inserted';
		`,
	);
	assert.equal(restored, 'inserted');
	const { board, card, field } = await classicBoard(page, false);
	await board.getByText(/structure of this nested layout is locked/).waitFor();
	assert.equal(await board.getByRole('link', { name: /Recover hidden widgets/ }).count(), 0);
	assert.equal(await board.locator('.sop-card-main').count(), 1);
	assert.ok(!(await board.textContent()).includes('Historic sidebar item'));
	await board.locator('.sop-card-main').click();
	await textbox(page, 'Route marker').fill('Outer bay');
	await apply(page);
	await dialog(page).waitFor({ state: 'hidden' });
	const data = JSON.parse(await field.inputValue());
	assert.equal(data.widgets[0].marker, 'Outer bay');
	assert.equal(data.widgets[1].info.widget_id, 'archived');
	assert.equal(data.widgets[1].panels_info, undefined);
	const [saved] = await Promise.all([
		page.waitForResponse(
			(response) =>
				response.url().includes('admin-ajax.php') &&
				response.request().postData()?.includes('action=save-widget'),
		),
		card.locator('.widget-control-save').click(),
	]);
	assert.ok(saved.ok());
	await publicMarker(page, 'Outer bay');
	assert.ok(
		!(await page.locator('[data-test-sidebar]').textContent()).includes('Below the dunes'),
	);
	const reopened = await classicBoard(page, false);
	const sibling = JSON.parse(await reopened.field.inputValue()).widgets[1];
	assert.equal(sibling.info.widget_id, 'archived');
	assert.equal(sibling.panels_info, undefined);
	assert.equal(sibling.text, 'Below the dunes');
}

async function nestedControls(page) {
	const board = await draft(page);
	const widgetClass = 'SiteOrigin_Panels_Widgets_Layout';
	const child = (title) => ({
		grids: [{ cells: 1 }],
		grid_cells: [{ grid: 0, weight: 1 }],
		widgets: [
			{ title, text: 'Notes.', panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0 } },
		],
	});
	const children = [child('Locked route'), child('Open route')];
	const data = {
		grids: [{ cells: 1 }],
		grid_cells: [{ grid: 0, weight: 1 }],
		widgets: children.map((panels_data, id) => ({
			panels_data,
			panels_info: { class: widgetClass, grid: 0, cell: 0, id },
		})),
	};
	await page.evaluate((value) => {
		if (!window.SiteOriginPanelsConfig.layoutBuilderSupports)
			throw Error('The per-layout PHP filter is unavailable.');
		window.soPanelsBuilderView.setData(value);
	}, data);
	const checks = [];
	page.on('request', (request) => {
		if (!/siteorigin-panels(?:%2f|\/)v3(?:%2f|\/)form\b/i.test(request.url())) return;
		const payload = request.postDataJSON();
		if (payload.widgetClass === widgetClass)
			checks.push([payload.extensionsOnly, payload.instance.panels_data.widgets[0].title]);
	});
	const nested = dialog(page).locator('[data-so-editor="field"]').first();
	const cards = board.locator('.sop-card-main');
	await cards.first().click();
	await nested.getByText('Locked route', { exact: true }).waitFor();
	assert.equal(await nested.locator('.sop-card-main').isDisabled(), true);
	assert.equal(await control(nested, 'Add row').count(), 0);
	assert.equal(await control(nested, 'Live editor').count(), 0);
	await control(dialog(page), 'Cancel').click();
	await cards.last().click();
	await nested.getByText('Open route', { exact: true }).waitFor();
	await nested.locator('.sop-card-main').click();
	await textbox(page, 'Title').fill('Updated route');
	await apply(page);
	await nested.getByText('Updated route', { exact: true }).waitFor();
	await apply(page);
	const stored = (await layout(page)).widgets;
	assert.equal(stored[0].panels_data.widgets[0].title, 'Locked route');
	assert.equal(stored[1].panels_data.widgets[0].title, 'Updated route');
	assert.deepEqual(checks, [
		[true, 'Locked route'],
		[true, 'Open route'],
	]);

	// Repeater fields can reuse a component at the same array index. Local
	// editing should keep its history, a different item must get fresh controls.
	await page.evaluate((value) => {
		const host = document.createElement('div');
		host.id = 'so-test-repeater';
		document.getElementById('wpbody-content').prepend(host);
		function Repeater() {
			const [child, change] = wp.element.useState(value);
			window.replaceTestField = change;
			return wp.element.createElement(window.SiteOriginPanels.LayoutField, {
				value: child,
				onChange: change,
			});
		}
		wp.element.createRoot(host).render(wp.element.createElement(Repeater));
	}, children[1]);
	const field = page.locator('#so-test-repeater');
	await field.locator('.sop-card-main').click();
	await textbox(page, 'Title').fill('A local draft');
	await apply(page);
	await field.getByText('A local draft', { exact: true }).waitFor();
	await control(field, 'Undo').click();
	await field.getByText('Open route', { exact: true }).waitFor();
	assert.equal(checks.length, 3);
	await page.evaluate((value) => window.replaceTestField(value), children[0]);
	await field.getByText('Locked route', { exact: true }).waitFor();
	assert.equal(await field.locator('.sop-card-main').isDisabled(), true);
	assert.deepEqual(checks.slice(2), [
		[true, 'Open route'],
		[true, 'Locked route'],
	]);
}

// Small, distinct images let us tell a fallback thumbnail from a post's
// featured image, and a slider background from its foreground on the front end.
async function sidebarRecord(page, t, record) {
	const stored = await page.evaluate(async ({ color, ...post }) => {
		if (!color) return wp.apiFetch({ path: '/wp/v2/posts', method: 'POST', data: post });
		const canvas = document.createElement('canvas');
		canvas.width = 96;
		canvas.height = 72;
		const context = canvas.getContext('2d');
		context.fillStyle = color;
		context.fillRect(0, 0, canvas.width, canvas.height);
		const body = new FormData();
		body.append(
			'file',
			await new Promise((done) => canvas.toBlob(done)),
			'sidebar-' + color + '.png',
		);
		return wp.apiFetch({ path: '/wp/v2/media', method: 'POST', body });
	}, record);
	assert.ok(Number.isInteger(stored.id) && stored.id > 0);
	t.after(() => cli('post', 'delete', String(stored.id), '--force'));
	return { id: stored.id, url: stored.source_url };
}

async function addBundleFields(page, board, t) {
	const independent = ['SiteOrigin_Widget_Button_Widget', 'SiteOrigin_Widgets_ImageGrid_Widget'];
	const active = await page.evaluate(
		(names) => names.every((name) => window.SiteOriginWidgets?.hasWidget?.(name)),
		independent,
	);
	if (!active) return;
	const file = await sidebarRecord(page, t, { color: 'teal' });
	const box = dialog(page);
	const field = (name) => box.locator('[data-field="' + name + '"]');
	const choose = async (widget) => {
		await board.locator('.sop-add-widget').first().click();
		await box.locator('[data-so-widget="' + widget + '"]').click();
	};
	await choose(independent[0]);
	await textbox(page, 'Button Text').fill('Coast guide');
	await textbox(page, 'Destination URL').fill('/trail/');
	await box
		.locator('summary')
		.filter({ hasText: /^Icon$/ })
		.click();
	await control(box, 'Choose icon').click();
	const icons = page.locator('.sowb-icon-modal');
	await icons.getByRole('searchbox', { name: 'Search icons' }).fill('anchor');
	await icons.locator('.sowb-glyphs button').first().click();
	await box
		.locator('summary')
		.filter({ hasText: /Design and Layout/ })
		.click();
	await field('align').locator('select').selectOption('right');
	await field('font').locator('input').fill('Georgia');
	await apply(page);
	await choose(independent[1]);
	await control(box, 'Add Image').click();
	await control(box, 'Media Library').click();
	const media = page.locator('.media-modal').last();
	const library = media.getByRole('tab', { name: 'Media Library' });
	if (await library.isVisible()) await library.click();
	await media
		.locator('[data-id="' + file.id + '"]')
		.first()
		.click();
	await media.locator('.media-button-select').click();
	await media.waitFor({ state: 'hidden' });
	await field('alt').locator('input').fill('The headland');
	await field('title').locator('input').fill('Rock pool');
	await apply(page);
	return file;
}

async function addSidebarSlides(page, board, t, file) {
	const names = ['SiteOrigin_Widget_PostCarousel_Widget', 'SiteOrigin_Widget_Slider_Widget'];
	const active = await page.evaluate(
		(names) => names.every((name) => window.SiteOriginWidgets.hasWidget(name)),
		names,
	);
	if (!active) {
		t.diagnostic(
			'Enable Post Carousel and Slider to check queries and two distinct media layers.',
		);
		return;
	}
	const background = await sidebarRecord(page, t, { color: 'coral' });
	const article = (title, featured_media) =>
		sidebarRecord(page, t, { title, status: 'publish', featured_media });
	const south = await article('Southern shore', 0);
	const north = await article('Northern headland', background.id);
	const query = {
		post_type: 'post',
		post__in: south.id + ',' + north.id,
		orderby: 'title',
		order: 'ASC',
		posts_per_page: '3',
	};
	// Add saved-style widget data to the live Layout. Edit one query setting
	// and open the repeater without changing it, as on an existing sidebar.
	await page.evaluate(
		({ id, names, posts, foreground, background }) => {
			const store = wp.data.select('core/block-editor');
			const area = store.getBlocks().find((b) => b.attributes.id === id);
			const [layout] = store.getBlocks(area.clientId);
			const data = layout.attributes.panelsData;
			const controls = [
				{ posts, default_thumbnail: foreground, title: 'Headland notes' },
				{ frames: [{ foreground_image: foreground, background_image: background }] },
			].map((widget, i) => ({
				...widget,
				panels_info: { class: names[i], id: data.widgets.length + i, grid: 0, cell: 0 },
			}));
			wp.data.dispatch('core/block-editor').updateBlockAttributes(layout.clientId, {
				panelsData: { ...data, widgets: [...data.widgets, ...controls] },
			});
		},
		{
			id,
			names,
			posts: new URLSearchParams(query).toString(),
			foreground: file.id,
			background: background.id,
		},
	);
	const cards = board.locator('.sop-card-main');
	await cards.nth(2).click();
	const box = dialog(page);
	await box.locator('.sowb-query > summary').click();
	const perPage = box.getByLabel('Posts Per Load');
	assert.equal(await perPage.inputValue(), query.posts_per_page);
	query.posts_per_page = '4';
	await perPage.fill(query.posts_per_page);
	await apply(page);
	await box.waitFor({ state: 'hidden' });
	await cards.nth(3).click();
	await box.locator('.sowb-item-title').first().click();
	for (const layer of ['background_image', 'foreground_image'])
		await box.locator('[data-field="' + layer + '"]').waitFor();
	await apply(page);
	await box.waitFor({ state: 'hidden' });
	return { query, background };
}

async function siblingParagraph(page, content) {
	await page.evaluate(
		({ id, content }) => {
			const editor = wp.data.select('core/block-editor');
			const area = editor.getBlocks().find((block) => block.attributes.id === id);
			const next = wp.data.dispatch('core/block-editor');
			const [, sibling] = editor.getBlocks(area.clientId);
			if (sibling) next.updateBlockAttributes(sibling.clientId, { content });
			else
				next.insertBlocks(
					wp.blocks.createBlock('core/paragraph', { content }),
					undefined,
					area.clientId,
				);
		},
		{ id, content },
	);
}

async function checkBundleFields(page, t) {
	const board = await blockBoard(page, true);
	await control(board, 'One column').click();
	const file = await addBundleFields(page, board, t);
	if (!file) {
		t.diagnostic(
			'Enable Widgets Bundle Button and Image Grid to include repeated field saves.',
		);
		return;
	}
	await dialog(page).waitFor({ state: 'hidden' });
	const slides = await addSidebarSlides(page, board, t, file);
	await siblingParagraph(page, 'Day trips');
	const save = async () => {
		await page.waitForFunction(
			() => wp.data.select('core/edit-widgets').getEditedWidgetAreas().length > 0,
		);
		await control(page, 'Update').click();
		await page.waitForFunction(() => {
			const widgets = wp.data.select('core/edit-widgets');
			return !widgets.isSavingWidgetAreas() && !widgets.getEditedWidgetAreas().length;
		});
	};
	const inspect = ({ widgets, paragraph }, expected, text) => {
		const [button, grid, carousel, slider] = widgets;
		assert.equal(paragraph, text);
		assert.equal(button.text, expected);
		assert.equal(button.design.align, 'right');
		assert.equal(button.design.font, 'Georgia');
		assert.match(button.button_icon.icon_selected, /anchor/);
		assert.equal(Number(grid.images[0].image), file.id);
		assert.equal(grid.images[0].alt, 'The headland');
		assert.equal(grid.images[0].title, 'Rock pool');
		if (!slides) return;
		assert.equal(typeof carousel.posts, 'string');
		const params = new URLSearchParams(carousel.posts);
		for (const [key, expected] of Object.entries(slides.query))
			assert.equal(params.get(key), expected, key);
		assert.equal(Number(carousel.default_thumbnail), file.id);
		assert.equal(Number(slider.frames[0].foreground_image), file.id);
		assert.equal(Number(slider.frames[0].background_image), slides.background.id);
	};
	const stored = async (expected, text = 'Day trips') => {
		// Checking the editor store alone can miss data that was dropped on
		// one write, then filled in from memory on an unrelated later change.
		const records = await page.evaluate(async (id) => {
			const editor = wp.data.select('core/block-editor');
			const area = editor.getBlocks().find((block) => block.attributes.id === id);
			const read = ([block, sibling]) => ({
				widgets: block.attributes.panelsData.widgets,
				paragraph: String(sibling.attributes.content),
			});
			const active = read(editor.getBlocks(area.clientId));
			const saved = await wp.apiFetch({
				path: '/wp/v2/widgets?context=edit&sidebar=' + id + '&_fields=instance',
			});
			return [
				active,
				read(saved.flatMap(({ instance }) => wp.blocks.parse(instance.raw.content))),
			];
		}, id);
		for (const record of records) inspect(record, expected, text);
	};
	await save();
	await stored('Coast guide');
	if (await board.locator('.sop-preview-edit').count())
		await board.locator('.sop-preview-edit').click();
	await board.locator('.sop-card-main').first().click();
	await textbox(page, 'Button Text').fill('Map and guide');
	await apply(page);
	await save();
	await stored('Map and guide');
	await siblingParagraph(page, 'Weekend walks');
	await save();
	await stored('Map and guide', 'Weekend walks');
	await page.goto(url(''), { waitUntil: 'domcontentloaded' });
	const root = page.locator('[data-test-sidebar]');
	await root.getByText('Weekend walks', { exact: true }).waitFor();
	const button = root.locator('.ow-button-align-right a');
	assert.equal((await button.innerText()).trim(), 'Map and guide');
	assert.equal(await button.locator('[data-sow-icon]').count(), 1);
	assert.match(await button.evaluate((el) => getComputedStyle(el).fontFamily), /Georgia/);
	const image = root.locator('.sow-image-grid-wrapper img');
	assert.equal(await image.getAttribute('alt'), 'The headland');
	assert.equal(await image.getAttribute('title'), 'Rock pool');
	if (slides) {
		assert.deepEqual(await root.locator('.sow-carousel-item-title a').allTextContents(), [
			'Northern headland',
			'Southern shore',
		]);
		assert.deepEqual(
			await root
				.locator('.sow-carousel-thumbnail img')
				.evaluateAll((images) => images.map((img) => img.src)),
			[slides.background.url, file.url],
		);
		assert.equal(
			await root.locator('.sow-slider-foreground-image').getAttribute('src'),
			file.url,
		);
		assert.equal(
			await root.locator('.sow-slider-background-image').getAttribute('src'),
			slides.background.url,
		);
	}
	await blockBoard(page, false);
	await stored('Map and guide', 'Weekend walks');
}
