import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip, url } from './browser/session.mjs';
import {
	addText,
	apply,
	classic,
	control,
	draft,
	layout,
	saveClassic,
	textbox,
} from './browser/editor-page.mjs';

const revisions = (page, postId) =>
	page.evaluate(async (id) => {
		const items = await wp.apiFetch({
			path: '/wp/v2/pages/' + id + '/revisions?context=edit&per_page=50',
		});
		return items.filter((item) => !item.slug.includes('autosave')).sort((a, b) => b.id - a.id);
	}, postId);

test(
	'WordPress can compare and restore row labels when the page content has not changed',
	{ skip, timeout: 75000 },
	async (t) => {
		const page = await session(t);
		const board = await draft(page);
		await control(board, 'Two columns').click();
		await addText(page, board, 'The tide pools', 'Watch the waves.');
		await control(board, 'Edit Row 1').click();
		await textbox(page, 'Row label').fill('East coast');
		await apply(page);
		const id = await saveClassic(page);
		await classic(page).waitFor();
		const first = (await revisions(page, id))[0];
		assert.ok(first?.id);
		await control(classic(page), 'Edit East coast').click();
		await textbox(page, 'Row label').fill('West coast');
		await apply(page);
		await saveClassic(page);
		await classic(page).waitFor();
		const second = (await revisions(page, id))[0];
		assert.ok(second.id > first.id);
		assert.equal(second.content.raw, first.content.raw);
		const compare = first.id + ':' + second.id;
		await page.goto(url('wp-admin/revision.php?from=' + first.id + '&revision=' + second.id), {
			waitUntil: 'load',
		});
		await page.getByText('Page Builder layout', { exact: true }).first().waitFor();
		const diff = await page.locator('.revisions-diff-frame').innerText();
		assert.match(diff, /East/);
		assert.match(diff, /West/);

		// WordPress preloads one comparison and fetches the others as the slider moves.
		const response = await page.request.post(url('wp-admin/admin-ajax.php'), {
			form: { action: 'get-revision-diffs', post_id: id, 'compare[]': compare },
		});
		assert.ok(response.ok());
		const body = await response.json();
		assert.ok(body.success);
		const field = body.data[0].fields.find((item) => item.id === 'panels_data_field');
		assert.match(field?.diff || '', /East/);
		assert.match(field.diff, /West/);
		await page.goto(url('wp-admin/revision.php?revision=' + first.id), { waitUntil: 'load' });
		await Promise.all([
			page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
			page.locator('.restore-revision:enabled').click(),
		]);
		await classic(page).waitFor();
		const restored = await layout(page);
		assert.equal(restored.grids[0].label, 'East coast');
		assert.equal(restored.widgets[0].text, 'Watch the waves.');
		assert.equal(Number(await page.locator('#post_ID').inputValue()), id);
	},
);
