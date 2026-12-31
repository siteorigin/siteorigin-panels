import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import test from 'node:test';
import { session, skip, url } from './browser/session.mjs';

const { WP_CLI_PATH, WP_ROOT, WP_USER } = process.env;
const requires =
	skip || (!WP_CLI_PATH || !WP_ROOT ? 'Requires a local WordPress CLI fixture.' : false);

test(
	'A single author can dismiss the classic preference hint and still choose Gutenberg',
	{
		skip: requires,
		timeout: 60000,
	},
	async (t) => {
		const run = (command) =>
			execFileSync(
				'php',
				[
					'-d',
					'memory_limit=512M',
					WP_CLI_PATH,
					'--path=' + WP_ROOT,
					'--user=' + WP_USER,
					'eval',
					command,
				],
				{ encoding: 'utf8' },
			).trim();
		const [environment, home, classic, seen] = JSON.parse(
			run(
				'echo wp_json_encode(array(wp_get_environment_type(),home_url("/"),(bool)siteorigin_panels_setting("use-classic"),metadata_exists("user",get_current_user_id(),"so_panels_hide_post_notice")));',
			),
		);
		assert.equal(environment, 'local');
		assert.equal(home, url(''));
		if (!classic || seen) {
			t.skip(
				'Requires a classic-first installation and an author without a stored preference.',
			);
			return;
		}
		t.after(() =>
			run('delete_user_meta(get_current_user_id(),"so_panels_hide_post_notice",1);'),
		);
		const page = await session(t);
		const create = url('wp-admin/post-new.php?post_type=page');
		const notice = page.locator('[data-so-classic-notice]');
		await page.goto(create);
		await notice.waitFor();
		const link = await notice.getByRole('link').getAttribute('href');
		assert.equal(new URL(link).searchParams.get('block-editor'), '1');
		const result = page.waitForResponse(
			async (response) =>
				response.url().endsWith('/admin-ajax.php') &&
				response.request().postData()?.includes('so_panels_dismiss_post_notice'),
		);
		await notice.getByRole('button').click();
		assert.equal((await result).status(), 200);
		await notice.waitFor({ state: 'detached' });
		await page.goto(create);
		await page
			.locator('[data-so-post] .sop-builder, [data-so-post] .sop-start')
			.first()
			.waitFor();
		const auto = await page.evaluate(() => !!SiteOriginPanelsConfig.settings['load-on-attach']);
		assert.equal(await page.locator('#postdivrich').isVisible(), !auto);
		if (!auto)
			await page.getByRole('button', { name: 'Open Page Builder', exact: true }).waitFor();
		assert.equal(await notice.count(), 0);
		await page.goto(link);
		await page.waitForFunction(
			() => window.wp?.data?.select('core/editor')?.getCurrentPostType() === 'page',
		);
		assert.equal(await notice.count(), 0);
		assert.equal(
			run(
				'echo (int)get_user_meta(get_current_user_id(),"so_panels_hide_post_notice",true);',
			),
			'1',
		);
	},
);
