import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import { fileURLToPath } from 'node:url';
import { cli } from './editor-cli.mjs';
import { blockBoard, installFixture, openCustomizer } from './editor-sidebar.mjs';
import { apply, control, dialog, textbox } from './editor-page.mjs';
import { session, url } from './session.mjs';

const fixture = fileURLToPath(new URL('./editor-changeset.php', import.meta.url));
const title = 'Harbour & tide';
const paragraph = '<p>Seagrass meadows</p>';
// An inert data element is meaningful for a Custom HTML widget, but the
// restricted author's content must still pass WordPress's HTML allowlist.
const content = paragraph + '<script type="application/json">{"route":"estuary"}</script>';

async function originalWidget(page) {
	const board = await blockBoard(page, true);
	await control(board, 'One column').click();
	await board.locator('.sop-add-widget').first().click();
	await dialog(page).locator('[data-so-widget="WP_Widget_Custom_HTML"]').click();
	await textbox(page, 'Content').fill('<p>Original route</p>');
	await apply(page);
	await dialog(page).waitFor({ state: 'hidden' });
	await control(page, 'Update').click();
	await page.waitForFunction(() => {
		const widgets = wp.data.select('core/edit-widgets');
		return !widgets.isSavingWidgetAreas() && !widgets.getEditedWidgetAreas().length;
	});
}

async function inspectResponse(page, context, path, changed) {
	const response = await context.request.get(url(path), { maxRedirects: 0 });
	assert.equal(response.status(), 200);
	const state = await page.evaluate(
		(html) => {
			const document = new DOMParser().parseFromString(html, 'text/html');
			const sidebar = document.querySelector('[data-test-sidebar]');
			return {
				scripts: sidebar?.querySelectorAll('script').length,
				text: sidebar?.textContent,
			};
		},
		await response.text(),
	);
	assert.equal(state.scripts, 0);
	if (changed) {
		assert.ok(state.text.includes(title), state.text);
		assert.ok(state.text.includes('Seagrass meadows'));
		assert.ok(!state.text.includes('Original route'));
	} else {
		assert.ok(state.text.includes('Original route'));
		assert.ok(!state.text.includes('Seagrass meadows'));
	}
}

async function saveChangeset(page, status, uuid) {
	await page.evaluate((status) => {
		const api = wp.customize;
		if (status === 'future') {
			const later = new Date(Date.now() + 48 * 3600000);
			api.state('selectedChangesetDate').set(
				later.toISOString().slice(0, 19).replace('T', ' '),
			);
		}
		api.state('selectedChangesetStatus').set(status);
	}, status);
	await page.locator('#save').click();
	await page.waitForFunction((status) => {
		const state = wp.customize.state;
		return (
			state('saved').get() &&
			!state('saving').get() &&
			state('changesetStatus').get() === status
		);
	}, status);
	assert.equal(await page.evaluate(() => wp.customize.settings.changeset.uuid), uuid);
}

export async function checkCustomizer(t) {
	installFixture(t, 'blocks');
	const admin = await session(t);
	await originalWidget(admin);
	await inspectResponse(admin, admin.context(), '', false);
	const uuid = randomUUID();
	const use = (action) => JSON.parse(cli('eval-file', fixture, action, uuid));
	const account = use('create');
	t.after(() => assert.equal(use('cleanup'), true));
	assert.equal(account.user, 'sop-customizer-' + uuid);
	assert.ok(typeof account.password === 'string' && account.password.length >= 32);
	assert.equal(account.customize, true);
	assert.equal(account.html, false);
	const writer = await session(t, {}, account);
	// WordPress redirects subscribers to their profile. Its navigation guard
	// needs the form snapshot captured in core's jQuery ready callback.
	if (new URL(writer.url()).pathname.endsWith('/profile.php'))
		await writer.evaluate(() => new Promise((done) => window.jQuery(() => done())));
	const { board } = await openCustomizer(
		writer,
		'blocks',
		'customize.php?changeset_uuid=' + uuid,
	);
	await board.locator('.sop-card-main').click();
	assert.equal(await textbox(writer, 'Content').inputValue(), '<p>Original route</p>');
	await textbox(writer, 'Title').fill(title);
	await textbox(writer, 'Content').fill(content);
	await apply(writer);
	await dialog(writer).waitFor({ state: 'hidden' });
	assert.equal(await writer.evaluate(() => wp.customize.state('saved').get()), false);
	const preview = writer
		.frameLocator('#customize-preview iframe')
		.last()
		.locator('[data-test-sidebar]');
	await preview.getByText('Seagrass meadows', { exact: true }).waitFor();
	assert.ok((await preview.textContent()).includes(title));
	assert.equal(await preview.locator('script').count(), 0);
	await saveChangeset(writer, 'draft', uuid);
	assert.deepEqual(use('inspect'), { status: 'draft', title, content });

	// Both reviewers see the same filtered preview. The publicly displayed
	// widget remains the original until WordPress publishes the changeset.
	const visitor = await admin.context().browser().newContext();
	t.after(() => visitor.close());
	const shared = '?customize_changeset_uuid=' + uuid;
	await inspectResponse(admin, visitor, shared, true);
	await inspectResponse(admin, admin.context(), shared, true);
	await inspectResponse(admin, visitor, '', false);

	await saveChangeset(writer, 'future', uuid);
	assert.deepEqual(use('inspect'), { status: 'future', title, content });
	await writer.close();
	await inspectResponse(admin, visitor, '', false);
	const published = use('publish');
	assert.ok(['publish', 'trash'].includes(published.status));
	assert.equal(published.title, title);
	assert.ok(published.content.includes(paragraph));
	assert.doesNotMatch(published.content, /<script/i);
	await inspectResponse(admin, visitor, '', true);
	const reopened = await blockBoard(admin, false);
	await reopened.locator('.sop-card-main').click();
	assert.equal(await textbox(admin, 'Title').inputValue(), title);
	assert.equal(await textbox(admin, 'Content').inputValue(), published.content);
}
