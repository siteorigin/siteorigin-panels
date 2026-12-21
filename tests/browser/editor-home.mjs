import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import { classicSite, cli } from './editor-cli.mjs';
import { addText, apply, control, dialog, open, stayOnPage, textbox } from './editor-page.mjs';
import { session, url } from './session.mjs';

const path = 'themes.php?page=so_panels_home_page';
const home = 'siteorigin_panels_home_page_id';
const prior = '_so_previous_home';

function options() {
	return classicSite(`
		'enabled' => (bool) siteorigin_panels_setting( 'home-page' ),
		'template' => siteorigin_panels_setting( 'home-template' ),
		'vantage' => get_template() === 'vantage',
		'front' => (int) get_option( 'page_on_front' ),
		'display' => get_option( 'show_on_front' ),
		'home' => get_option( '${home}', null ),
		'prior' => get_option( '${prior}', null ),
	`);
}

/** A dedicated Vantage site starts with no configured home page. First
 * publish a temporary ordinary page so we can verify restoration on disable. */
function previousHome(t, marker) {
	const site = options();
	assert.equal(site.enabled, true);
	assert.equal(site.vantage, true);
	assert.equal(site.template, 'home-panels.php');
	assert.equal(site.home, null);
	assert.equal(site.prior, null);
	assert.equal(site.front, 0);
	assert.equal(site.display, 'posts');
	const previous = Number(
		cli(
			'post',
			'create',
			'--post_type=page',
			'--post_status=publish',
			'--post_title=Previous home ' + marker,
			'--post_content=Previous front page ' + marker,
			'--porcelain',
		),
	);
	assert.ok(Number.isSafeInteger(previous) && previous > 0);
	t.after(() => {
		// Only delete new pages with this run's unique marker. Never delete
		// arbitrary content based on the Home option or a shared page title.
		cli(
			'eval',
			`
			$id = (int) get_option( '${home}' );
			$owned = $id > ${previous} && get_post_type( $id ) === 'page' &&
				str_contains( wp_json_encode( get_post_meta( $id, 'panels_data', true ) ), '${marker}' );
			update_option( 'show_on_front', 'posts' );
			update_option( 'page_on_front', 0 );
			delete_option( '${home}' );
			delete_option( '${prior}' );
			if ( $owned ) {
				wp_delete_post( $id, true );
			}
			wp_delete_post( ${previous}, true );
			if ( $id && ! $owned ) {
				throw new RuntimeException( 'Unrecognized home page left in place. Check fixture records.' );
			}
		`,
		);
		assert.deepEqual(options(), site);
	});
	cli(
		'eval',
		`update_option( 'page_on_front', ${previous} ); update_option( 'show_on_front', 'page' );`,
	);
	return previous;
}

export async function checkHome(t) {
	const marker = randomUUID();
	const previous = previousHome(t, marker);
	const page = await session(t);
	const board = page.locator('[data-so-home] .sop-builder').first();
	const source = page.locator('[data-so-home] > textarea[name="panels_data"]');
	const data = async () => JSON.parse(await source.inputValue());
	const toggle = page.locator('#so-home-page [name="siteorigin_panels_home_enabled"]');
	const id = async () =>
		Number(await page.locator('#so-home-page [name="so_home_id"]').inputValue());
	const pageStatus = (id) => cli('post', 'get', String(id), '--field=post_status');
	const pageTemplate = (id) => cli('post', 'meta', 'get', String(id), '_wp_page_template');
	const alerts = [];
	const accept = async (prompt) => {
		alerts.push(prompt.type());
		await prompt.accept();
	};
	async function save(button = page.locator('#save-post')) {
		page.on('dialog', accept);
		await Promise.all([
			page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
			button.click(),
		]);
		page.off('dialog', accept);
		await board.waitFor();
		await page.getByText('Home page saved.', { exact: true }).waitFor();
		assert.equal(await source.isDisabled(), true);
		assert.deepEqual(alerts, []);
	}
	const front = async () => {
		const result = await page.request.get(url(''), { maxRedirects: 0 });
		assert.equal(result.status(), 200);
		return result.text();
	};
	await open(page, path);
	await board.waitFor();
	assert.equal(await id(), 0, 'An unrelated published front page is never opened for editing');
	assert.equal(await source.isDisabled(), true);
	assert.equal(await toggle.isChecked(), false);
	const starter = await data();
	assert.ok(starter.widgets.length > 0, 'The Vantage default layout is editable on first load');
	await toggle.check();
	await stayOnPage(page);
	await toggle.uncheck();
	page.on('dialog', accept);
	await page.reload({ waitUntil: 'domcontentloaded' });
	page.off('dialog', accept);
	await board.waitFor();
	assert.deepEqual(alerts, []);
	await addText(page, board, 'Home notice', 'First home page ' + marker);
	await stayOnPage(page);
	assert.equal(await source.isEnabled(), true);
	await save();
	const created = await id();
	assert.ok(created > previous);
	assert.equal(pageStatus(created), 'draft');
	assert.equal(pageTemplate(created), 'home-panels.php');
	assert.equal((await data()).widgets.length, starter.widgets.length + 1);
	const draft = options();
	assert.equal(Number(draft.home), created);
	assert.equal(draft.front, previous);
	assert.ok((await front()).includes('Previous front page ' + marker));
	await toggle.check();
	await save();
	assert.equal(await id(), created);
	assert.equal(pageStatus(created), 'publish');
	const active = options();
	assert.equal(active.front, created);
	assert.deepEqual(active.prior, { show: 'page', page: previous });
	assert.ok((await front()).includes('First home page ' + marker));
	cli(
		'post',
		'meta',
		'update',
		String(created),
		'_wp_page_template',
		'templates/template-full.php',
	);
	await control(board, 'Live editor').click();
	await dialog(page).locator('.sop-card-main').filter({ hasText: 'Home notice' }).click();
	await textbox(page, 'Title').fill('Updated home notice');
	await apply(page);
	await save(control(dialog(page), 'Save changes'));
	assert.equal(await id(), created);
	assert.equal(pageTemplate(created), 'templates/template-full.php');
	assert.ok((await front()).includes('Updated home notice'));
	await toggle.uncheck();
	await save();
	assert.equal(pageStatus(created), 'draft');
	const disabled = options();
	assert.equal(disabled.front, previous);
	assert.equal(disabled.display, 'page');
	assert.equal(disabled.prior, null);
	assert.equal(pageStatus(previous), 'publish');
	const restored = await front();
	assert.ok(restored.includes('Previous front page ' + marker));
	assert.ok(!restored.includes('Updated home notice'));
	await open(page, path);
	await board.waitFor();
	assert.equal(await id(), created);
	assert.equal(await toggle.isChecked(), false);
	assert.equal(pageTemplate(created), 'templates/template-full.php');
	assert.equal(
		(await data()).widgets.find((widget) => widget.text?.includes(marker))?.title,
		'Updated home notice',
	);
}
