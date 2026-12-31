import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import { cli, localSite } from './editor-cli.mjs';
import { gutenberg, open } from './editor-page.mjs';
import { session, skip } from './session.mjs';

const original = '<!-- wp:paragraph --><p>North \\ South &amp; 岬</p><!-- /wp:paragraph -->';
const layout = '<!-- wp:siteorigin-panels/layout-block {"panelsData":null} -->';
const end = '<!-- /wp:siteorigin-panels/layout-block -->';

function importDraft(t, source) {
	const title = 'Import review ' + randomUUID();
	const encoded = Buffer.from(source).toString('base64');
	const id = cli(
		'eval',
		`$fields = array(
			'post_title' => '${title}',
			'post_status' => 'draft',
			'post_type' => 'page',
			'import_id' => 1,
			'post_content' => base64_decode( '${encoded}' ),
		);
		$item = array( 'post_id' => 1, 'post_content' => $fields['post_content'] );
		$fields = wp_slash( apply_filters( 'wp_import_post_data_processed', $fields, $item ) );
		$id = wp_insert_post( $fields, true );
		if ( is_wp_error( $id ) ) WP_CLI::error( $id );
		do_action( 'wp_import_insert_post', $id, 1, $fields, $item );
		echo $id;`,
	);
	assert.match(id, /^[1-9][0-9]*$/);
	t.after(() => {
		assert.equal(cli('post', 'get', id, '--field=post_title'), title);
		cli('post', 'delete', id, '--force');
	});
	return id;
}

test(
	'The import warning recovers the entire source from both editors',
	{ skip, timeout: 90000 },
	async (t) => {
		localSite('');
		const page = await session(t);
		for (const [source, message] of [
			[original + layout + '<p>Walk east.</p>' + end, 'Review the empty Layout blocks'],
			[original + layout + '<p>Walk east.</p>', 'rebuild the draft before publishing'],
		]) {
			const id = importDraft(t, source);
			for (const block of [true, false]) {
				if (block) await gutenberg(page, id);
				else await open(page, 'post.php?post=' + id + '&action=edit&siteorigin_panels=1');
				await page.getByText(message, { exact: false }).first().waitFor({ timeout: 16000 });
				assert.equal(
					await page.evaluate(() =>
						document.body.classList.contains('block-editor-page'),
					),
					block,
				);
				const action = page.locator('a[href*="so_panels_import_download"]:visible').first();
				const [file] = await Promise.all([page.waitForEvent('download'), action.click()]);
				assert.equal(file.suggestedFilename(), 'siteorigin-import-' + id + '.txt');
				assert.equal(await readFile(await file.path(), 'utf8'), source);
				await file.delete();
			}
			assert.equal(cli('post', 'get', id, '--field=post_status'), 'draft');
		}
	},
);
