import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import { cli, localSite } from './editor-cli.mjs';
import { session } from './session.mjs';
import {
	addText,
	apply,
	control,
	dialog,
	draft,
	getBlocks,
	gutenberg,
	layout,
	menu,
	post,
	saveClassic,
	saveBlock,
	textbox,
} from './editor-page.mjs';

const state = `
	'languages' => get_available_languages(),
	'exists' => metadata_exists( 'user', get_current_user_id(), 'locale' ),
	'value' => get_user_meta( get_current_user_id(), 'locale', true ),
	'site' => get_option( 'WPLANG', null ),
`;

async function fits(board) {
	const overflow = await board.evaluate((root) =>
		[
			root,
			...root.querySelectorAll(
				'.sop-row, .sop-grid, .sop-column, .sop-card, .sop-dialog__body',
			),
		]
			.filter((el) => el.scrollWidth > el.clientWidth + 2)
			.map((el) => [el.className, el.scrollWidth, el.clientWidth]),
	);
	assert.deepEqual(overflow, []);
}

/** Use the real Arabic WordPress catalogs for this account only. The public
 * site's language and content direction are independent of the user's locale. */
export async function checkRtl(t) {
	const original = localSite(state);
	assert.ok(
		original.languages.includes('ar'),
		'Install the Arabic core translation package first',
	);
	const encoded = Buffer.from(JSON.stringify(original.value)).toString('base64');
	const marker = randomUUID();
	let id = 0;
	t.after(() => {
		cli(
			'eval',
			original.exists
				? `update_user_meta( get_current_user_id(), 'locale', json_decode( base64_decode( '${encoded}' ), true ) );`
				: "delete_user_meta( get_current_user_id(), 'locale' );",
		);
		assert.deepEqual(localSite(state), original);
		if (Number.isSafeInteger(id) && id > 0)
			cli(
				'eval',
				`$p = get_post( ${id} ); if ( $p && 'draft' === $p->post_status && str_contains( $p->post_title, '${marker}' ) ) wp_delete_post( $p->ID, true );`,
			);
	});
	cli('eval', "update_user_meta( get_current_user_id(), 'locale', 'ar' );");
	const page = await session(t, { viewport: { width: 1366, height: 900 } });
	await page.goto(original.url, { waitUntil: 'domcontentloaded' });
	const lang = await page.locator('html').getAttribute('lang');
	assert.match(lang, /^en(?:-|$)/, 'Use an English public site with an Arabic user');
	assert.equal(
		await page.locator('html').evaluate((el) => getComputedStyle(el).direction),
		'ltr',
	);
	const began = await page.evaluate(() => Date.now());
	const board = await draft(page);
	id = Number(await page.locator('#post_ID').inputValue());
	assert.equal(await page.locator('html').getAttribute('dir'), 'rtl');
	assert.match(await page.locator('html').getAttribute('lang'), /^ar(?:-|$)/);
	assert.equal(await board.evaluate((el) => getComputedStyle(el).direction), 'rtl');
	const heading = 'دليل الساحل';
	const updated = 'دليل الساحل والميناء';
	const inland = 'طريق الجبل';
	const body = 'المسار رقم ١٢، عبر نقطة Cape Point إلى الميناء.';
	await page.locator('#title').fill(heading + ' ' + marker);
	await control(board, 'Two columns').click();
	const divider = board.getByRole('separator');
	await divider.press('Shift+ArrowLeft');
	await divider.press('ArrowRight');
	assert.ok(Math.abs((await layout(page)).grid_cells[0].weight - 0.54) < 1e-7);
	await addText(page, board, heading, body);
	await addText(page, board, inland, 'الصعود من البحيرة إلى القمة.', 1);
	await control(board, 'History').press('Enter');
	const times = dialog(page).locator('.sop-history__list small');
	await times.nth(1).waitFor();
	const possible = await page.evaluate((start) => {
		const minute = 60_000;
		const format = new Intl.DateTimeFormat(document.documentElement.lang, {
			hour: '2-digit',
			minute: '2-digit',
		});
		const result = [];
		for (let t = start; t < Date.now() + minute; t += minute) result.push(format.format(t));
		return result;
	}, began);
	for (const time of (await times.allTextContents()).slice(1))
		assert.ok(possible.includes(time), 'Use the Arabic account’s time format in history');
	await page.keyboard.press('Escape');
	await dialog(page).waitFor({ state: 'hidden' });
	await fits(board);
	const card = board.locator('.sop-card-main').first();
	assert.ok(
		(await card.boundingBox()).x >
			(await board.locator('.sop-card-main').last().boundingBox()).x,
	);
	for (const width of [390, 320]) {
		await page.setViewportSize({ width, height: 800 });
		await card.scrollIntoViewIfNeeded();
		await fits(board);
		await card.press('Shift+F10');
		const popup = page.locator('.sop-menu-host [role="menu"]');
		await popup.waitFor();
		const bounds = await popup.boundingBox();
		assert.ok(bounds.x >= 0 && bounds.x + bounds.width <= width + 1);
		await page.keyboard.press('End');
		await popup.locator('[role="menuitem"]:focus').last().waitFor();
		await page.keyboard.press('Escape');
		await popup.waitFor({ state: 'hidden' });
		assert.equal(await board.locator('.sop-card :focus').count(), 1);
	}
	await page.setViewportSize({ width: 1366, height: 900 });
	await control(board, 'Live editor').click();
	const frame = dialog(page).frameLocator('iframe.sop-frame');
	await frame.getByText(body).waitFor();
	assert.equal(await frame.locator('html').getAttribute('dir'), 'ltr');
	assert.equal(await frame.locator('html').getAttribute('lang'), lang);
	const columns = frame.locator('.panel-grid-cell');
	assert.ok((await columns.first().boundingBox()).x < (await columns.last().boundingBox()).x);
	await frame.locator('[data-so-edit="0"]').press('Enter');
	await textbox(page, 'Title').fill(updated);
	await apply(page);
	await frame.getByText(updated).waitFor();
	await control(dialog(page), 'Close').last().click();
	assert.equal(await saveClassic(page), id);
	await board.waitFor();
	assert.deepEqual(
		(await layout(page)).widgets.map((entry) => entry.title),
		[updated, inland],
	);
	assert.ok((await post(page, id)).content.raw.includes(body));
	await menu(board, 'More layout actions', 'Convert to Layout block');
	await apply(page);
	assert.equal(await saveClassic(page), id);
	const block = await gutenberg(page, id);
	await block.waitFor();
	const inline = block.frameLocator('iframe.sop-frame');
	await inline.getByText(updated).waitFor();
	assert.equal(await page.locator('html').getAttribute('dir'), 'rtl');
	assert.equal(await inline.locator('html').getAttribute('dir'), 'ltr');
	assert.equal(await inline.locator('html').getAttribute('lang'), lang);
	await inline.locator('[data-so-edit="1"]').press('Enter');
	const revised = 'طريق الجبل — Route ٢';
	await textbox(page, 'Title').fill(revised);
	await apply(page);
	await inline.getByText(revised).waitFor();
	assert.equal(await saveBlock(page), id);
	await gutenberg(page, id);
	await inline.getByText(revised).waitFor();
	const content = (await getBlocks(page))[0].attributes.panelsData;
	assert.ok(Math.abs(content.grid_cells[0].weight - 0.54) < 1e-7);
	assert.deepEqual(
		content.widgets.map((entry) => entry.title),
		[updated, revised],
	);
	assert.ok(content.widgets[0].text.includes(body));
}
