import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import { cli, mountFixture } from './editor-cli.mjs';
import { session, url } from './session.mjs';
import {
	classic,
	open,
	layout,
	control,
	textbox,
	dialog,
	apply,
	saveClassic,
	post,
	getBlocks,
	insert,
	gutenberg,
	saveBlock,
} from './editor-page.mjs';

async function media(page, board, upload) {
	const modal = dialog(page);
	await board.locator('.sop-add-widget').first().click();
	await modal.locator('[data-so-widget="WP_Widget_Media_Image"]').click();
	await textbox(page, 'Media URL').waitFor();
	const picker = control(modal, 'Choose media');
	assert.equal(await picker.count(), upload ? 1 : 0);
	if (upload) {
		const query = page.waitForResponse(
			(response) =>
				response.url().includes('admin-ajax.php') &&
				response.request().postData()?.includes('query-attachments'),
		);
		await picker.click();
		const panel = page.locator('.media-modal:visible').last();
		await panel.getByText('Media Library', { exact: true }).first().click();
		assert.equal((await (await query).json()).success, true);
		await panel.locator('.media-modal-close').click();
		await panel.waitFor({ state: 'hidden' });
	} else await modal.getByText(/cannot choose files from the Media Library/).waitFor();
	await textbox(page, 'Media URL').fill(url('wp-includes/images/blank.gif'));
	await textbox(page, 'Alternative text').fill('Birds & water');
	await apply(page);
}

async function existingBackground(page, board) {
	await control(board, 'Styles for Row 1').click();
	const modal = dialog(page);
	await modal.getByRole('searchbox').first().fill('Background image');
	const field = modal.locator('[data-so-style-field=background_image_attachment]');
	await field.getByText('Attachment 990017', { exact: true }).waitFor();
	assert.equal(await control(field, 'Replace image').count(), 0);
	const address = field.getByRole('textbox', { name: 'Fallback image URL' });
	const retained = await address.inputValue();
	await control(field, 'Use fallback image only').press('Enter');
	const input = field.getByRole('textbox', { name: 'Image URL', exact: true });
	assert.equal(await input.inputValue(), retained);
	assert.ok(await input.evaluate((node) => node === document.activeElement));
	await control(modal, 'Cancel').click();
	await control(modal, 'Discard changes').click();
}

async function existingGallery(page, board) {
	const card = board.locator('.sop-card-main').filter({ hasText: 'Coastal walks' });
	const modal = dialog(page);
	const note = modal.getByText(/cannot choose files from the Media Library/);
	const items = modal.locator('.sop-media-selection [role="group"]');
	await card.click();
	await items.last().waitFor();
	assert.equal(await control(modal, 'Select images').count(), 0);
	assert.equal(await items.count(), 2);
	await control(modal, 'Clear').press('Enter');
	assert.equal(await items.count(), 0);
	assert.ok(await note.evaluate((node) => node === document.activeElement));
	await control(modal, 'Cancel').click();
	await control(modal, 'Discard changes').click();
	await card.click();
	await control(items.last(), 'Move up').press('Enter');
	assert.equal(await items.first().getAttribute('aria-label'), 'Attachment 990018');
	await apply(page);
}

async function existingImage(page, board) {
	await board.locator('.sop-card-main').filter({ hasText: 'Harbour map' }).click();
	const modal = dialog(page);
	await control(modal, 'Remove media').press('Enter');
	const input = textbox(page, 'Media URL');
	assert.equal(await input.inputValue(), '');
	assert.ok(await input.evaluate((node) => node === document.activeElement));
	await control(modal, 'Cancel').click();
	await control(modal, 'Discard changes').click();
}

export async function checkRole(t, role) {
	const key = randomUUID();
	const unmount = mountFixture(
		t,
		'so-panels-test-role-' + key + '.php',
		new URL('./editor-roles.php', import.meta.url),
	);
	const run = (action) => cli('so-panels-test-role', action, role, key);
	const who = JSON.parse(run('create'));
	try {
		const custom = role === 'custom';
		const type = custom ? 'sop_ferry_note' : 'post';
		const rest = custom ? type : 'posts';
		assert.equal(who.upload, role === 'author');
		assert.equal(who.notes, custom);
		assert.equal(who.posts, !custom);
		const page = await session(t, {}, who);
		// Accounts with only note access land on their profile. Core captures
		// the initial form in the jQuery ready callback before leaving that screen.
		if (new URL(page.url()).pathname.endsWith('/profile.php')) {
			await page.waitForLoadState('load');
			await page.evaluate(() => new Promise((done) => jQuery(() => done(true))));
		}
		const denied = [];
		const pickerRequests = [];
		page.on('request', (request) => {
			if (
				!who.upload &&
				request.url().includes('admin-ajax.php') &&
				/action=(get-attachment|query-attachments)\b/.test(request.postData() || '')
			)
				pickerRequests.push('media');
		});
		page.on('response', (response) => {
			if (
				response.status() >= 400 &&
				decodeURIComponent(response.url()).includes('/siteorigin-panels/v3/')
			)
				denied.push(response.status());
		});
		const fallback = url('wp-includes/images/blank.gif');
		const style = who.upload
			? {}
			: {
					background_image_attachment: '990017',
					background_image_attachment_fallback: fallback,
				};
		const query = 'post_type=post&order=ASC&tag=bay%20walk';
		const source = {
			grids: [{ cells: 1, style }],
			grid_cells: [{ grid: 0, weight: 1 }],
			widgets: [
				{
					title: 'Sea & sand',
					text: 'North &amp; south',
					panels_info: { class: 'WP_Widget_Text', grid: 0, cell: 0 },
				},
				{
					title: 'Recently added',
					posts: query,
					panels_info: { class: 'SiteOrigin_Panels_Widgets_PostLoop', grid: 0, cell: 0 },
				},
			],
		};
		if (!who.upload) {
			source.widgets.push({
				title: 'Coastal walks',
				ids: [990017, 990018],
				panels_info: { class: 'WP_Widget_Media_Gallery', grid: 0, cell: 0 },
			});
			source.widgets.push({
				title: 'Harbour map',
				attachment_id: 990019,
				url: fallback,
				panels_info: { class: 'WP_Widget_Media_Image', grid: 0, cell: 0 },
			});
		}
		for (const block of [false, true]) {
			let board;
			if (block) {
				board = await gutenberg(page, null, null, type);
				await insert(page, { panelsData: source });
			} else {
				await open(page, 'post-new.php?post_type=' + type + '&siteorigin_panels=1');
				board = classic(page);
				await board.waitFor();
				await page.locator('#title').fill('Ferry timetable');
				await page.evaluate((data) => window.soPanelsBuilderView.setData(data), source);
			}
			await board.waitFor();
			const edit = board.locator('.sop-preview-edit');
			if (await edit.count()) await edit.click();
			assert.equal(
				await page.evaluate(() => window.SiteOriginPanelsConfig.canUpload),
				who.upload,
			);
			if (!who.upload) {
				await existingBackground(page, board);
				await existingImage(page, board);
				await existingGallery(page, board);
			}
			await media(page, board, who.upload);
			await control(board, 'Live editor').click();
			await page.frameLocator('iframe.sop-frame').getByText('Sea & sand').first().waitFor();
			await dialog(page).getByText('Close', { exact: true }).click();
			const id = block ? await saveBlock(page, rest) : await saveClassic(page);
			if (block) await gutenberg(page, id);
			else await board.waitFor();
			const saved = await post(page, id, rest);
			assert.equal(saved.author, who.id);
			assert.equal(saved.status, 'draft');
			const doc = block
				? (await getBlocks(page))[0].attributes.panelsData
				: await layout(page);
			assert.equal(doc.widgets[0].title, 'Sea & sand');
			assert.equal(doc.widgets[0].text, 'North &amp; south');
			assert.equal(doc.widgets[1].posts, query);
			assert.equal(doc.widgets.at(-1).alt, 'Birds & water');
			assert.equal(doc.widgets.at(-1).url, fallback);
			if (!who.upload) {
				assert.deepEqual(doc.widgets[2].ids, [990018, 990017]);
				assert.equal(doc.widgets[3].attachment_id, 990019);
				assert.equal(doc.widgets[3].url, fallback);
				const background = doc.grids[0].style;
				assert.equal(String(background.background_image_attachment), '990017');
				assert.equal(background.background_image_attachment_fallback, fallback);
			}
		}
		assert.deepEqual(denied, []);
		assert.deepEqual(
			pickerRequests,
			[],
			'A restricted account should not request the WordPress media picker',
		);
	} finally {
		assert.equal(run('cleanup'), 'removed');
		unmount();
	}
}
