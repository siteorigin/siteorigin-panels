/** Upgrade Page Builder before the other plugins. Use actual WB 1.77.1
 * forms, including its deferred editors, templates and media picker. */
import assert from 'node:assert/strict';
import { addText, apply, control, getBlocks, gutenberg, post, saveBlock } from './editor-page.mjs';
import { session, url } from './session.mjs';

const entries = (list) =>
	list.locator(
		':scope > .siteorigin-widget-field-repeater-items > .siteorigin-widget-field-repeater-item',
	);
const create = (list) => list.locator(':scope > .siteorigin-widget-field-repeater-add').click();
const visual = (root) => root.frameLocator('iframe[id$="_ifr"]').first().locator('body');

async function open(row, control) {
	await row.waitFor();
	await row.evaluate(
		(element) =>
			new Promise((done) => {
				const host = element.ownerDocument.defaultView.jQuery;
				host(element)
					.promise('fx')
					.done(() => done(true));
			}),
	);
	if (!(await control.isVisible()))
		await row.locator('.siteorigin-widget-field-repeater-item-top').first().click();
	await control.waitFor();
	return control;
}

async function remove(page, row) {
	const id = await row.elementHandle();
	page.once('dialog', (prompt) => prompt.accept());
	await row.locator('.siteorigin-widget-field-remove').first().click();
	await page.waitForFunction((element) => !element.isConnected, id);
	await id.dispose();
}

async function released(page) {
	const active = await page.evaluate(() => {
		const own = (key) => /^widget-sow-(editor|accordion)-/.test(key);
		return {
			active: own(window.wpActiveEditor),
			rich: (window.tinymce?.editors ?? []).map((editor) => editor.id).filter(own),
			text: Object.keys(window.QTags?.instances ?? {}).filter(own),
		};
	});
	assert.deepEqual(active, { active: false, rich: [], text: [] });
}

export async function richEditors({ page, modal, add, submit, read, save, reopen }) {
	await add('SiteOrigin_Widget_Editor_Widget');
	const body = visual(modal);
	await body.fill('Cape Point');
	await body.press('ControlOrMeta+End');
	await body.press('ControlOrMeta+b');
	await page.keyboard.insertText(' peninsula');
	// Activating the button without moving focus exercises the interval
	// between the browser's input event and TinyMCE's delayed change event.
	await modal.locator('.sop-main-actions .sop-primary').evaluate((button) => button.click());
	await modal.waitFor({ state: 'hidden' });
	await released(page);
	assert.match((await read()).text, /Cape Point<strong> peninsula<\/strong>/);
	await save();
	await reopen();
	await body.locator('strong').waitFor();
	assert.equal(await body.innerText(), 'Cape Point peninsula');
	await body.fill('Do not keep');
	await control(modal, 'Cancel').click();
	await control(modal, 'Discard changes').click();
	await modal.waitFor({ state: 'hidden' });
	await released(page);
	await reopen();
	assert.equal(await body.innerText(), 'Cape Point peninsula');
	await modal.locator('.switch-html').first().click();
	const textarea = modal.locator('textarea[name$="[text]"]');
	await textarea.fill('West <em>shore</em> [tide id="0"]');
	await submit();
	await released(page);
	await save();
	assert.match((await read()).text, /West <em>shore<\/em> \[tide id="0"\]/);
}

export async function accordion({ page, modal, add, submit, read, save, reopen }) {
	await add('SiteOrigin_Widget_Accordion_Widget');
	const list = modal
		.locator('.siteorigin-widget-field-repeater[data-repeater-name="panels"]')
		.first();
	const items = entries(list);
	const heading = (row) => open(row, row.locator('input[name$="[title]"]').first());
	for (const [i, label, words] of [
		[0, 'Seals', 'Cliff edge'],
		[1, 'Crabs', 'Tidal pool'],
	]) {
		await create(list);
		const row = items.nth(i);
		await (await heading(row)).fill(label);
		await visual(row).fill(words);
	}
	await submit();
	await released(page);
	assert.deepEqual(
		(await read()).panels.map((row) => row.title),
		['Seals', 'Crabs'],
	);
	await save();
	await reopen();
	assert.equal(await (await heading(items.first())).inputValue(), 'Seals');
	assert.equal(await visual(items.first()).innerText(), 'Cliff edge');
	await remove(page, items.first());
	await released(page);
	assert.equal(await (await heading(items.first())).inputValue(), 'Crabs');
	assert.equal(await visual(items.first()).innerText(), 'Tidal pool');
	await remove(page, items.first());
	await released(page);
	assert.equal(await items.count(), 0);
	await submit();
	assert.deepEqual((await read()).panels, []);
	await save();
	assert.deepEqual((await read()).panels, []);
	await reopen();
	await list.waitFor();
	assert.equal(await items.count(), 0);
}

export async function choices({ page, modal, add, read, submit, save, reopen }) {
	await add('SiteOrigin_Widgets_ContactForm_Widget');
	const group = modal
		.locator('.siteorigin-widget-field-repeater[data-repeater-name="fields"]')
		.first();
	const fields = entries(group);
	const configure = async (index) => {
		const row = fields.nth(index);
		const type = await open(row, row.locator('select[name$="[type]"]').first());
		if ((await type.inputValue()) !== 'select') await type.selectOption('select');
		return row.locator('.siteorigin-widget-field-repeater[data-repeater-name="options"]');
	};
	for (const [index, label] of [
		[1, 'Saturday'],
		[2, 'One person'],
	]) {
		const list = await configure(index);
		await create(list);
		const row = entries(list).first();
		await (await open(row, row.locator('input[name$="[value]"]').first())).fill(label);
	}
	await submit();
	const values = async () =>
		(await read()).fields
			.slice(1, 3)
			.map((field) => field.options.map((choice) => choice.value));
	assert.deepEqual(await values(), [['Saturday'], ['One person']]);
	await reopen();
	const list = await configure(1);
	await remove(page, entries(list).first());
	await submit();
	assert.deepEqual(await values(), [[], ['One person']]);
	await save();
	assert.deepEqual(await values(), [[], ['One person']]);
}

const hasLegacyAnimations = (page) =>
	page.evaluate(() => {
		const fields = SiteOriginPanelsConfig.styles.widget;
		return !!(
			fields.animation_type &&
			fields.animation_event &&
			!fields.animation_event.options?.slide_display &&
			!fields.animation_type_slide_out
		);
	});

async function chooseAnimation(modal, edit = false) {
	const animation = (key) =>
		modal.locator('[data-so-style-field="animation_' + key + '"] select');

	await control(modal, 'Styles').click();
	const group = modal.locator('[data-so-style-group="animations"]');
	if (!(await animation('event').isVisible())) await group.locator('summary').click();
	assert.equal(await animation('event').inputValue(), 'slide_display');
	if (edit) {
		assert.equal(await animation('type').inputValue(), 'fadeIn');
		assert.equal(await animation('type_slide_out').inputValue(), 'fadeOut');
		await animation('event').selectOption('hover');
		await animation('type_slide_out').selectOption('bounce');
	} else {
		await animation('type').selectOption('fadeIn');
		await animation('type_slide_out').selectOption('fadeOut');
	}
}

export async function slider({ page, modal, add, read, submit, save, reopen }) {
	await add('SiteOrigin_Widget_LayoutSlider_Widget');
	const oldAnimations = await hasLegacyAnimations(page);
	const list = modal.locator('.siteorigin-widget-field-repeater').first();
	const frames = entries(list);
	const live = page.locator('.sop-modal--fullscreen').last();
	const editor = async (row) => {
		const field = row.locator('.siteorigin-page-builder-field').first();
		await open(row, field);
		await field.locator('[data-so-editor="field"]').waitFor();
		assert.equal(await field.locator('[data-so-root]').count(), 1);
		assert.equal(
			await modal
				.locator('.siteorigin-widget-field-repeater-item-html [data-so-root]')
				.count(),
			0,
		);
		await field.locator('.siteorigin-panels-display-builder').click();
		await live.waitFor();
	};
	const done = async () => {
		await live
			.locator('button')
			.filter({ hasText: /^Close$/ })
			.last()
			.click();
		await live.waitFor({ state: 'hidden' });
	};
	const animate = async (edit) => {
		await live.locator('.sop-card-main').first().click();
		await chooseAnimation(modal, edit);
		await apply(page);
		await live.waitFor();
	};
	const savedAnimation = async (event, exit) => {
		const style = (await read()).frames.at(-1).content.widgets[0].panels_info.style;
		assert.equal(style.animation_type, 'fadeIn');
		assert.equal(style.animation_type_slide_out, exit);
		assert.equal(style.animation_event, event);
	};
	for (const [i, title, text] of [
		[0, 'Dunes', 'South coast'],
		[1, 'Pier', 'West coast'],
	]) {
		await create(list);
		await editor(frames.nth(i));
		await control(live, 'One column').click();
		await addText(page, live, title, text);
		await live.locator('.sop-card-main').first().waitFor();
		if (oldAnimations && i === 1) await animate(false);
		await done();
	}
	if (oldAnimations) {
		await control(modal, 'Styles').click();
		const event = modal.locator('[data-so-style-field="animation_event"] select');
		assert.equal(await event.inputValue(), 'enter');
		assert.equal(await event.locator('option[value="slide_display"]').count(), 0);
		assert.equal(
			await modal.locator('[data-so-style-field="animation_type_slide_out"]').count(),
			0,
		);
	}
	await submit();
	const values = async () => (await read()).frames.map((frame) => frame.content.widgets[0].text);
	assert.deepEqual(await values(), ['South coast', 'West coast']);
	await save();
	assert.deepEqual(await values(), ['South coast', 'West coast']);
	if (oldAnimations) await savedAnimation('slide_display', 'fadeOut');
	await reopen();
	await editor(frames.nth(1));
	assert.match(await live.locator('.sop-card-main').first().innerText(), /Pier/);
	if (oldAnimations) await animate(true);
	await done();
	await remove(page, frames.first());
	await submit();
	await save();
	assert.deepEqual(await values(), ['West coast']);
	if (oldAnimations) await savedAnimation('hover', 'bounce');
}

export async function picture({ page, modal, add, read, submit, save, reopen }) {
	const id = Number(process.env.WP_TEST_LEGACY_BUNDLE_IMAGE);
	assert.ok(Number.isSafeInteger(id) && id > 0);
	await add('SiteOrigin_Widget_Image_Widget');
	await modal.locator('.media-upload-button').first().click();
	const picker = page.locator('.media-modal:visible').last();
	await picker.waitFor();
	const image = picker.locator('.attachment[data-id="' + id + '"]');
	if (!(await image.isVisible())) {
		const library = picker.getByRole('tab', { name: 'Media Library' });
		if (await library.isVisible()) await library.click();
	}
	await image.click();
	await picker.locator('.media-toolbar-primary .button-primary').last().click();
	await picker.waitFor({ state: 'hidden' });
	await submit();
	assert.equal((await read()).image, id);
	await save();
	assert.equal((await read()).image, id);
	await reopen();
	const media = modal.locator('input[name$="[image]"]').first();
	await media.waitFor({ state: 'attached' });
	assert.equal(await media.inputValue(), String(id));
}

export async function nativeSlider(t) {
	const page = await session(t);
	await gutenberg(page);
	const block = await page.evaluate(() => {
		const name = 'sowb/siteorigin-widget-layoutslider-widget';
		if (!wp.blocks.getBlockType(name)) throw Error('Activate the Layout Slider widget');
		wp.data.dispatch('core/editor').editPost({ title: 'PB3 previous Widgets Bundle form' });
		const block = wp.blocks.createBlock(name, {
			widgetClass: 'SiteOrigin_Widget_LayoutSlider_Widget',
		});
		wp.data.dispatch('core/block-editor').insertBlocks(block);
		return block.clientId;
	});
	const selector = 'iframe[name="editor-canvas"]';
	const frame = (await page.locator(selector).count()) ? page.frameLocator(selector) : page;
	const host = frame.locator('[data-block="' + block + '"]');
	const list = host.locator('.siteorigin-widget-field-repeater').first();
	// An initialized empty repeater has no height until its first item.
	await list
		.locator(':scope > .siteorigin-widget-field-repeater-items.ui-sortable')
		.waitFor({ state: 'attached' });
	await create(list);
	const row = entries(list).first();
	const pane = await open(row, row.locator('.siteorigin-page-builder-field').first());
	await pane.locator('[data-so-editor="field"]').waitFor();
	await pane.locator('.siteorigin-panels-display-builder').click();
	const live = frame.locator('.sop-modal--fullscreen').last();
	await control(live, 'One column').click();
	await live.locator('.sop-add-widget').first().click();
	const modal = frame.locator('.sop-modal').last();
	await modal.locator('[data-so-widget="WP_Widget_Text"]').click();
	// Firefox can report a focused field in the canvas yet send keyboard
	// input to the parent document. Exercise actual typing in both controls.
	const title = modal.getByRole('textbox', { name: 'Title', exact: true });
	const text = modal.getByRole('textbox', { name: 'Text', exact: true });
	await title.click();
	await title.pressSequentially('Tide');
	assert.equal(await title.inputValue(), 'Tide');
	await text.click();
	await text.pressSequentially('At dawn');
	assert.match(await text.innerText(), /At dawn/);
	const oldAnimations = await hasLegacyAnimations(page);
	if (oldAnimations) await chooseAnimation(modal);
	await modal.locator('.sop-main-actions .sop-primary').click();
	await live.locator('.sop-card-main').first().waitFor();
	await live
		.locator('button')
		.filter({ hasText: /^Close$/ })
		.last()
		.click();
	await live.waitFor({ state: 'hidden' });
	await page.waitForFunction(() =>
		wp.data
			.select('core/block-editor')
			.getBlocks()[0]
			?.attributes.widgetData?.frames?.[0]?.content?.includes('At dawn'),
	);
	const id = await saveBlock(page);
	assert.match((await post(page, id)).content.rendered, /At dawn/);
	await page.goto(url('?page_id=' + id + '&preview=true'), { waitUntil: 'domcontentloaded' });
	await page.getByText('At dawn', { exact: true }).first().waitFor({ state: 'attached' });
	if (oldAnimations) {
		const attributes = await page
			.locator('[data-so-animation]')
			.evaluateAll((nodes) => nodes.map((node) => JSON.parse(node.dataset.soAnimation)));
		assert.ok(
			attributes.some(
				(item) =>
					item.animation === 'fadeIn' &&
					item.animation_type_slide_out === 'fadeOut' &&
					item.event === 'slide_display',
			),
		);
	}
	await gutenberg(page, id);
	const [saved] = await getBlocks(page);
	assert.ok(saved.isValid);
	assert.equal(saved.name, 'sowb/siteorigin-widget-layoutslider-widget');
	const content = JSON.parse(saved.attributes.widgetData.frames[0].content);
	assert.equal(content.widgets[0].title, 'Tide');
	assert.equal(content.widgets[0].text, 'At dawn');
	if (oldAnimations)
		assert.equal(content.widgets[0].panels_info.style.animation_event, 'slide_display');
}
