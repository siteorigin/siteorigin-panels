import assert from 'node:assert/strict';
import { existsSync, mkdirSync, readlinkSync, rmdirSync, symlinkSync, unlinkSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { localSite } from './editor-cli.mjs';
import { session } from './session.mjs';
import {
	addText,
	apply,
	control,
	dialog,
	draft,
	getBlocks,
	gutenberg,
	insert,
	layout,
	menu,
	saveBlock,
	saveClassic,
} from './editor-page.mjs';

function installStyles(t) {
	const { dir } = localSite("'dir' => WPMU_PLUGIN_DIR,");
	const fixture = fileURLToPath(new URL('./editor-style-fixture.php', import.meta.url));
	const path = join(dir, 'so-panels-test-styles.php');
	const existed = existsSync(dir);
	if (!existed) mkdirSync(dir);
	symlinkSync(fixture, path);
	t.after(() => {
		assert.equal(readlinkSync(path), fixture);
		unlinkSync(path);
		if (!existed) rmdirSync(dir);
	});
}

export async function checkStyles(t) {
	installStyles(t);
	const page = await session(t);
	const board = await draft(page);
	const modal = dialog(page);
	const marker = modal.locator('[data-so-custom-style="guide_marker"]');
	const first = marker.getByLabel('Stop');
	const detail = marker.getByLabel('Detail');
	const route = modal.locator('[data-so-custom-style="guide_plan_route"]');
	const search = modal.getByRole('searchbox').first();
	await control(board, 'Two columns').click();
	await addText(page, board, 'Walk', 'Start here');
	await page.evaluate(() => {
		const owner = window.soPanelsBuilderView;
		const data = owner.getData();
		data.grids[0].style = {
			another_field: 'Keep',
			guide_plan_route_detail: 'Unlisted',
			guide_marker_archive: 'Original',
		};
		owner.setData(data);
		window.styleEvents = [];
		jQuery(document).on('setup_style_fields.test', (_, view) => {
			window.styleEvents.push([
				'open',
				view.section,
				view.$('[name="style[guide_marker]"]').length,
			]);
			view.$el.on('input', '[name="style[guide_marker]"]', () => {
				view.$('[name="style[another_field]"]').val('Unrelated');
			});
			window.styleView = view;
		});
		wp.hooks.addAction('siteorigin.panels.setupStyleFields', 'panels-test/styles', (view) => {
			window.styleEvents.push([
				'ready',
				view.type,
				view.cellIndex ?? view.widgetClass ?? null,
			]);
		});
		wp.hooks.addAction(
			'siteorigin.panels.styleFieldsUnmounted',
			'panels-test/styles',
			(view) => {
				window.styleEvents.push(['close', view.type]);
			},
		);
	});
	await page.route(
		/siteorigin-panels\/v3\/style-fields\b/,
		(route) =>
			route.fulfill({
				status: 503,
				json: { code: 'temporarily_unavailable', message: 'Test controls unavailable' },
			}),
		{ times: 1 },
	);
	await control(board, 'Styles for Row 1').click();
	await modal.getByText('Test controls unavailable', { exact: false }).waitFor();
	assert.deepEqual(await page.evaluate(() => window.styleEvents), []);
	await control(modal, 'Retry').click();
	await search.fill('Trail');
	await first.waitFor();
	assert.equal(await first.inputValue(), 'Harbour');
	assert.equal(await first.getAttribute('data-context'), 'row');
	await first.fill('Lookout & pier');
	await detail.evaluate((node) => jQuery(node).val('High tide').trigger('change'));
	await modal.getByRole('checkbox', { name: 'Trail plan' }).check();
	await route.getByLabel('Stop').fill('Cliff');
	await modal.evaluate((node) => {
		const first = node.querySelector('[name="style[guide_marker_detail]"]');
		const next = node.querySelector('[name="style[guide_plan_route]"]');
		first.value = 'High tide at 9';
		first.dispatchEvent(new Event('change'));
		jQuery(next).val('Cliff steps').trigger('change');
	});
	await search.fill('Padding');
	await first.waitFor({ state: 'hidden' });
	await search.fill('Trail');
	assert.equal(await first.inputValue(), 'Lookout & pier');
	assert.equal(await route.getByLabel('Detail').inputValue(), 'Unlisted');
	assert.equal(
		await page.evaluate(() => window.styleView.getValues().guide_marker_detail),
		'High tide at 9',
	);
	await apply(page);
	const afterRow = await layout(page);
	assert.equal(afterRow.grids[0].style.another_field, 'Keep');
	await page.evaluate(() => window.styleView.model.set('style', { guide_marker: 'Late change' }));
	assert.deepEqual(await layout(page), afterRow);

	await menu(board, 'Row 1, Column 2 actions', 'Column styles');
	await search.fill('Trail');
	assert.equal(await first.getAttribute('data-context'), '1');
	await first.fill('East');
	await apply(page);
	await menu(board, 'Text actions', 'Widget styles');
	await search.fill('Trail');
	assert.equal(await first.getAttribute('data-context'), 'WP_Widget_Text');
	await first.fill('Stairs');
	await apply(page);
	await modal.waitFor({ state: 'hidden' });
	assert.deepEqual(await page.evaluate(() => window.styleEvents), [
		['open', 'row', 1],
		['ready', 'row', null],
		['close', 'row'],
		['open', 'cell', 1],
		['ready', 'cell', 1],
		['close', 'cell'],
		['open', 'widget', 1],
		['ready', 'widget', 'WP_Widget_Text'],
		['close', 'widget'],
	]);
	await saveClassic(page);
	await board.locator('.sop-card').waitFor();
	const data = await layout(page);
	assert.equal(data.grids[0].style.guide_marker, 'Lookout & pier');
	assert.equal(data.grids[0].style.guide_marker_detail, 'High tide at 9');
	assert.equal(data.grids[0].style.guide_plan_route, 'Cliff steps');
	assert.equal(data.grids[0].style.guide_plan_route_detail, 'Unlisted');
	assert.equal(data.grids[0].style.another_field, 'Keep');
	assert.equal(data.grid_cells[1].style.guide_marker, 'East');
	assert.equal(data.widgets[0].panels_info.style.guide_marker, 'Stairs');
	await control(board, 'Styles for Row 1').click();
	await search.fill('Trail');
	assert.equal(await first.inputValue(), 'Lookout & pier');
	assert.equal(await detail.inputValue(), 'High tide at 9');
	assert.equal(await route.getByLabel('Stop').inputValue(), 'Cliff steps');
	await control(modal, 'Reset styles').click();
	await control(modal, 'Reset styles').click();
	await first.waitFor();
	assert.equal(await first.inputValue(), 'Harbour');
	assert.equal(await detail.inputValue(), '');
	await apply(page);
	const updated = await layout(page);
	assert.equal(updated.grids[0].style.guide_marker, undefined);
	assert.equal(updated.grids[0].style.guide_marker_detail, undefined);
	assert.equal(updated.grids[0].style.guide_plan_route_detail, undefined);
	assert.equal(updated.grids[0].style.guide_marker_archive, 'Original');
	assert.equal(updated.grids[0].style.another_field, 'Keep');

	const block = await gutenberg(page);
	await insert(page, { panelsData: data });
	await block.waitFor();
	const edit = block.locator('.sop-preview-edit');
	if (await edit.count()) await edit.click();
	await control(block, 'Styles for Row 1').click();
	await search.fill('Trail');
	assert.equal(await first.inputValue(), 'Lookout & pier');
	await first.fill('Evening walk');
	await apply(page);
	const id = await saveBlock(page);
	const restored = await gutenberg(page, id);
	await restored.waitFor();
	const styles = (await getBlocks(page))[0].attributes.panelsData.grids[0].style;
	assert.equal(styles.guide_marker, 'Evening walk');
	assert.equal(styles.guide_marker_detail, 'High tide at 9');
	assert.equal(styles.guide_plan_route, 'Cliff steps');
	assert.equal(styles.another_field, 'Keep');
}

/** Run this with the previous Premium release and an existing local video.
 * Its calendar, time list and media listeners use the document event. */
export async function checkOlderPremium(t) {
	const page = await session(t, { viewport: { width: 1440, height: 960 } });
	const board = await draft(page);
	const media = page.locator('.media-modal').last();
	const movie = await page.evaluate(async () => {
		const videos = await wp.apiFetch({ path: '/wp/v2/media?media_type=video&per_page=1' });
		return videos[0]?.id;
	});
	assert.ok(movie, 'Add a local video to the fixture’s WordPress media library.');
	const bg = new URL('/test-background.jpg', page.url()).href;
	const retina = new URL('/test-background-2x.jpg', page.url()).href;
	const fallback = new URL('/test-movie.mp4', page.url()).href;
	await control(board, 'Two columns').click();
	const modal = dialog(page);
	const field = (key) => modal.locator('[data-so-style-field="' + key + '"]');
	const image = field('background_image_attachment').locator('input[type="url"]');
	const high = field('retina_background_image').locator('input[type="url"]');
	const size = field('retina_background_image_size');
	const video = field('video_background');
	const external = video.getByLabel('External video URL');
	const opacity = field('video_background_opacity');
	const search = modal.getByRole('searchbox').first();
	const calendars = page.locator('.pika-single');
	const persistent = await calendars.count();
	await control(board, 'Styles for Row 1').click();
	await search.fill('Background');
	await image.waitFor();
	assert.equal(await high.isVisible(), false);
	assert.equal(await opacity.isVisible(), false);
	await image.fill(bg);
	await high.fill(retina);
	await size.waitFor();
	await high.fill('');
	await size.waitFor({ state: 'hidden' });
	await high.fill(retina);
	await size.waitFor();
	await external.fill(fallback);
	await opacity.waitFor();
	await control(video, 'Choose video').click();
	await media.waitFor();
	const library = media.getByRole('tab', { name: 'Media Library' });
	if (await library.isVisible()) await library.click();
	await media
		.locator('.attachment[data-id="' + movie + '"]')
		.first()
		.click();
	await control(media, 'Use selection').click();
	await media.waitFor({ state: 'hidden' });
	assert.equal(await external.inputValue(), fallback);
	await control(video, 'Replace video').click();
	await media.waitFor();
	if (await library.isVisible()) await library.click();
	await media
		.locator('.attachment.selected[data-id="' + movie + '"]')
		.first()
		.waitFor();
	await media.locator('.media-modal-close').click();
	await media.waitFor({ state: 'hidden' });

	await search.fill('Scheduling');
	await field('toggle_scheduling').getByRole('checkbox').check();
	const date = field('toggle_scheduling_toggle_date_from').locator('input');
	const time = field('toggle_scheduling_toggle_time_from').locator('input');
	await date.click();
	await page.locator('.pika-single:not(.is-hidden) [data-pika-day="17"]').first().click();
	const picked = await date.inputValue();
	assert.ok(picked);
	await time.click();
	await page
		.locator('.ui-timepicker-wrapper:visible')
		.getByText('08:30', { exact: true })
		.click();
	assert.equal(await time.inputValue(), '08:30');
	await apply(page);
	assert.equal(await calendars.count(), persistent);
	assert.equal(await page.locator('.ui-timepicker-wrapper').count(), 0);
	await saveClassic(page);
	await board.locator('.sop-row').first().waitFor();
	const saved = (await layout(page)).grids[0].style;
	assert.equal(saved.background_image_attachment_fallback, bg);
	assert.equal(saved.retina_background_image_fallback, retina);
	assert.equal(saved.video_background, movie);
	assert.equal(saved.video_background_fallback, fallback);
	assert.equal(saved.toggle_scheduling_toggle_date_from, picked);
	assert.equal(saved.toggle_scheduling_toggle_time_from, '08:30');
	await control(board, 'Styles for Row 1').click();
	await search.fill('Background');
	await control(video, 'Remove selected video').click();
	assert.equal(await external.inputValue(), fallback);
	await opacity.waitFor();
	await external.fill('');
	await opacity.waitFor({ state: 'hidden' });
	await external.fill(fallback);
	await apply(page);
	await saveClassic(page);
	await board.locator('.sop-row').first().waitFor();
	const cleared = (await layout(page)).grids[0].style;
	assert.equal(cleared.video_background, 0);
	assert.equal(cleared.video_background_fallback, fallback);
	assert.equal(cleared.toggle_scheduling_toggle_date_from, picked);
}
