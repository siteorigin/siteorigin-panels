import assert from 'node:assert/strict';
import { session, url } from './session.mjs';
import {
	apply,
	control,
	dialog,
	draft,
	getBlocks,
	gutenberg,
	insert,
	layout,
	open,
	post,
	saveBlock,
	saveClassic,
	textbox,
} from './editor-page.mjs';

/** This check uses the real media modal, local attachments and WordPress
 * rendering. Leave the fixture files untouched, including their metadata. */
export async function checkMediaWidgets(t, block) {
	const page = await session(t);
	let board = block ? await gutenberg(page) : await draft(page);
	if (block) await insert(page);
	const files = await page.evaluate(async () => {
		const result = {};
		for (const type of ['image', 'video', 'audio']) {
			const items = await wp.apiFetch({
				path: '/wp/v2/media?media_type=' + type + '&parent=0&per_page=2',
			});
			result[type] = items.map(({ id, source_url: url }) => ({ id, url }));
		}
		return result;
	});
	assert.ok(
		files.image.length === 2 && files.video.length && files.audio.length,
		'Use a local library with two unattached images, a video and an audio file.',
	);
	await control(board, 'One column').click();
	const read = async () =>
		(block ? (await getBlocks(page))[0].attributes.panelsData : await layout(page)).widgets;
	const modal = dialog(page);
	const text = (name) => textbox(page, name);
	const select = (name) => modal.getByRole('combobox', { name, exact: true });
	const checkbox = (name) => modal.getByRole('checkbox', { name, exact: true });
	const number = (name) => modal.getByRole('spinbutton', { name, exact: true });
	const type = (name) => 'WP_Widget_Media_' + name;
	const add = async (name) => {
		await board.locator('.sop-add-widget').first().click();
		await modal.locator('[data-so-widget="' + type(name) + '"]').click();
		await text('Title').fill('Coast ' + name);
	};
	const accept = async () => {
		await apply(page);
		await modal.waitFor({ state: 'hidden' });
	};
	const media = page.locator('.media-modal').last();
	const attachment = (file) => media.locator('.attachment[data-id="' + file.id + '"]').first();
	const choose = async (name, files, selected = []) => {
		await control(modal, name).click();
		await media.waitFor();
		const library = media.getByRole('tab', { name: 'Media Library' });
		if (await library.count()) await library.click();
		for (const file of selected)
			await media
				.locator('.attachment.selected[data-id="' + file.id + '"]')
				.first()
				.waitFor();
		for (const file of files) await attachment(file).click();
		await control(media, 'Use selection').click();
		await media.waitFor({ state: 'hidden' });
	};
	const [first, second] = files.image;
	const target = url('?coast=1');
	await add('Image');
	await choose('Choose media', [first]);
	await text('Alternative text').fill('A coastal path');
	await text('Caption').fill('Near the point');
	await select('Image size').selectOption('custom');
	await number('Width').fill('108');
	await number('Height').fill('72');
	await select('Link to').selectOption('custom');
	await text('Link URL').fill(target);
	await checkbox('Open link in a new tab').check();
	await modal.getByText('Advanced image settings', { exact: true }).click();
	await text('Image title attribute').fill('Cape walk');
	await text('Image CSS classes').fill('shore-image');
	await text('Link CSS classes').fill('coast-link');
	await text('Link relationship').fill('nofollow');
	await choose('Choose media', [], [first]);
	assert.equal(await text('Alternative text').inputValue(), 'A coastal path');
	assert.equal(await number('Width').inputValue(), '108');
	await accept();
	const group = (file) =>
		modal.getByRole('group', { name: 'Attachment ' + file.id, exact: true });
	await add('Gallery');
	await choose('Select images', [first, second]);
	await group(first).locator('img').waitFor();
	await control(group(first), 'Move down').press('Enter');
	assert.ok(
		await control(group(first), 'Move up').evaluate(
			(button) => button === button.ownerDocument.activeElement,
		),
	);
	await control(group(first), 'Remove image').click();
	await choose('Select images', [first], [second]);
	await select('Columns').selectOption('2');
	await select('Image size').selectOption('thumbnail');
	await select('Link to').selectOption('file');
	await accept();
	const order = [second.id, first.id];
	assert.deepEqual((await read())[1].ids, order);
	for (const kind of ['Audio', 'Video']) {
		await add(kind);
		assert.equal(await checkbox('Autoplay').count(), 0);
		assert.equal(await select('Preload').inputValue(), kind === 'Audio' ? 'none' : 'metadata');
		await choose('Choose media', [files[kind.toLowerCase()][0]]);
		await checkbox('Loop').check();
		if (kind === 'Audio') await select('Preload').selectOption('auto');
		await modal.getByText('Alternative sources', { exact: true }).click();
		if (kind === 'Video') {
			await text('WEBM').waitFor();
			await text('Video tracks (HTML)').waitFor();
		} else await text('MP3').waitFor();
		await accept();
	}
	const id = block ? await saveBlock(page) : await saveClassic(page);
	const saved = await post(page, id);
	assert.equal(saved.status, 'draft');
	// Static post content is what remains when the builder is deactivated.
	const portable = await page.evaluate((html) => {
		const template = document.createElement('template');
		template.innerHTML = html;
		const fragment = template.content;
		return {
			alt: fragment.querySelector('a.coast-link img')?.getAttribute('alt'),
			gallery: Array.from(fragment.querySelectorAll('.so-content-gallery a'), (link) =>
				link.getAttribute('href'),
			),
			audio: fragment.querySelector('audio[controls]')?.getAttribute('src'),
			video: fragment.querySelector('video[controls]')?.getAttribute('src'),
		};
	}, saved.content.raw);
	assert.deepEqual(portable, {
		alt: 'A coastal path',
		gallery: [second.url, first.url],
		audio: files.audio[0].url,
		video: files.video[0].url,
	});
	if (block) board = await gutenberg(page, id);
	else await open(page, 'post.php?post=' + id + '&action=edit&siteorigin_panels=1');
	await board.waitFor();
	if (await board.locator('.sop-preview-edit').count())
		await board.locator('.sop-preview-edit').click();
	const cards = board.locator('.sop-card-main');
	await cards.nth(3).waitFor();
	const [image, gallery, audio, video] = await read();
	assert.equal(image.attachment_id, first.id);
	assert.equal(image.size, 'custom');
	assert.equal(Number(image.width), 108);
	assert.equal(Number(image.height), 72);
	assert.equal(image.link_type, 'custom');
	assert.equal(image.link_url, target);
	assert.equal(image.image_title, 'Cape walk');
	assert.equal(image.caption, 'Near the point');
	assert.deepEqual(gallery.ids, order);
	assert.equal(gallery.link_type, 'file');
	assert.equal(Number(gallery.columns), 2);
	assert.equal(audio.attachment_id, files.audio[0].id);
	assert.equal(audio.preload, 'auto');
	assert.equal(video.attachment_id, files.video[0].id);
	for (const widget of [audio, video]) {
		assert.ok(widget.loop);
		assert.equal(widget.autoplay, undefined);
	}
	await cards.nth(1).click();
	assert.equal(await select('Link to').inputValue(), 'file');
	await control(group(first), 'Move up').click();
	await control(group(first), 'Move down').click();
	await control(modal, 'Cancel').click();
	await control(modal, 'Discard changes').click();
	await modal.waitFor({ state: 'hidden' });
	assert.deepEqual((await read())[1].ids, order);
	await page.goto(url('?page_id=' + id + '&preview=true'), { waitUntil: 'domcontentloaded' });
	const view = page.locator('.panel-layout').first();
	await view.waitFor();
	const link = view.locator('a.coast-link').first();
	const picture = link.locator('img.shore-image');
	assert.equal(await link.getAttribute('href'), target);
	assert.equal(await link.getAttribute('target'), '_blank');
	assert.match(await link.getAttribute('rel'), /nofollow/);
	assert.equal(await picture.getAttribute('alt'), 'A coastal path');
	assert.equal(await picture.getAttribute('title'), 'Cape walk');
	assert.match(await view.innerText(), /Near the point/);
	const urls = await view
		.locator('.gallery a')
		.evaluateAll((links) => links.map((item) => item.href));
	assert.deepEqual(urls, [second.url, first.url]);
	for (const kind of ['audio', 'video']) {
		const player = view.locator(kind).first();
		assert.equal(await player.getAttribute('preload'), kind === 'audio' ? 'auto' : 'metadata');
		assert.ok(await player.evaluate((node) => node.loop));
	}
}
