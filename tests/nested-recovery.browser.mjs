import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import { test } from 'node:test';
import { cli, localSite } from './browser/editor-cli.mjs';
import { session, skip, url } from './browser/session.mjs';

const placement = (key, name = 'WP_Widget_Text') => ({
	class: name,
	grid: 0,
	cell: 0,
	widget_id: key,
});
const row = (...widgets) => ({
	grids: [{ cells: 1 }],
	grid_cells: [{ grid: 0, weight: 1 }],
	widgets,
});

const reviews = {
	nested: ['hidden widgets', 'Restore hidden widgets in a new draft'],
	unplaced: ['unplaced widgets', 'Review unplaced widgets in a new draft'],
	references: ['reconnected columns', 'Reconnect columns in a new draft'],
};
for (const [kind, [description, action]] of Object.entries(reviews)) {
	const missing = kind === 'unplaced';
	const reconnect = kind === 'references';
	for (const classic of [true, false])
		test(
			'Review ' +
				description +
				' from a published ' +
				(classic ? 'classic' : 'mixed block') +
				' page in a separate draft',
			{
				skip:
					skip ||
					(!process.env.WP_CLI_PATH || !process.env.WP_ROOT
						? 'Set WP_CLI_PATH and WP_ROOT for the local site.'
						: false),
				timeout: 90000,
			},
			async (t) => {
				localSite('');
				const token = randomUUID();
				const visible = 'Waves breaking along the beach';
				const dormant = 'Archived tide chart';
				const data = reconnect
					? {
							...row(
								{ panels_info: { ...placement('old'), grid: '岬' }, text: dormant },
								{
									panels_info: { ...placement('current'), grid: '岬' },
									text: visible,
								},
							),
							grid_cells: [{ grid: '岬', index: 0, weight: 1 }],
						}
					: missing
						? row(
								{
									panels_info: { ...placement('old'), grid: 'unknown' },
									text: dormant,
								},
								{ panels_info: placement('current'), text: visible },
							)
						: row({
								panels_info: placement('bay', 'SiteOrigin_Panels_Widgets_Layout'),
								builder_id: 'bay',
								panels_data: row(
									{ info: placement('old'), text: dormant },
									{ panels_info: placement('current'), text: visible },
								),
							});
				const saved =
					'<!-- wp:paragraph --><p>Beach report</p><!-- /wp:paragraph -->\n\n<!-- wp:siteorigin-panels/layout-block ' +
					JSON.stringify({ panelsData: data }) +
					' /-->';
				const encoded = Buffer.from(
					JSON.stringify({ layout: data, body: classic ? visible : saved }),
				).toString('base64');
				const id = Number(
					cli(
						'eval',
						`
      $fixture=json_decode(base64_decode('${encoded}'),true);
      $id=wp_insert_post(wp_slash(array('post_type'=>'page','post_status'=>'publish','post_title'=>'Tide report ${token}','post_content'=>$fixture['body'])));
      if($id){
        update_post_meta($id,'_so_hidden_review','${token}');
        if(${classic ? 'true' : 'false'}) update_post_meta($id,'panels_data',wp_slash($fixture['layout']));
      }
      echo $id;
    `,
						'--skip-plugins',
					),
				);
				assert.ok(Number.isSafeInteger(id) && id > 0);
				t.after(() => {
					assert.equal(
						cli(
							'eval',
							`
        if(get_post_meta(${id},'_so_hidden_review',true)==='${token}'){
          $drafts=get_posts(array('post_type'=>'page','post_status'=>'draft','meta_key'=>'_so_converted_from','meta_value'=>${id},'numberposts'=>-1));
          foreach($drafts as $draft){
            if(strpos($draft->post_title,'${token}')!==false)wp_delete_post($draft->ID,true);
          }
          if(wp_delete_post(${id},true)) echo 'removed';
        }
      `,
						),
						'removed',
					);
				});
				const snapshot = () =>
					cli(
						'eval',
						`
      $page=get_post(${id});echo wp_json_encode(array($page->post_content,$page->post_modified_gmt,$page->post_status,get_post_meta(${id},'panels_data',true),get_post_meta(${id},'_so_before_conversion',true)));
    `,
					);
				const before = snapshot();
				const page = await session(t);
				const reader = await page.context().browser().newContext();
				t.after(() => reader.close());
				const visit = async () => {
					const response = await reader.request.get(url('?page_id=' + id));
					assert.ok(response.ok());
					const body = await response.text();
					assert.ok(body.includes(visible));
					assert.equal(body.includes(dormant), reconnect);
				};
				await visit();
				await page.goto(
					url('wp-admin/tools.php?page=siteorigin-panels-convert&post=' + id),
				);
				const review = page.locator('#so-recover-' + kind);
				await review.waitFor();
				assert.equal(await review.locator('[name="in_place"]').count(), 0);
				assert.equal(
					await page
						.locator(
							'#so-convert option[value="' +
								kind +
								'"],#so-convert option[value="portable"]',
						)
						.count(),
					0,
				);
				await Promise.all([
					page.waitForURL(/post\.php\?.*so_converted=1/, {
						waitUntil: 'domcontentloaded',
					}),
					review
						.getByRole('button', {
							name: action,
						})
						.click(),
				]);
				const draft = Number(new URL(page.url()).searchParams.get('post'));
				assert.ok(Number.isSafeInteger(draft) && draft > 0 && draft !== id);
				const post = JSON.parse(
					cli(
						'post',
						'get',
						String(draft),
						'--fields=post_status,post_content',
						'--format=json',
					),
				);
				assert.equal(post.post_status, 'draft');
				assert.ok(post.post_content.includes(dormant));
				assert.equal(before, snapshot());
				// Preview in a second tab as WordPress does. Navigating away during
				// editor startup cancels WordPress 5.9's pending data requests.
				if (!classic) {
					await page.waitForFunction(
						(id) =>
							Number(window.wp?.data?.select('core/editor')?.getCurrentPostId?.()) ===
							id,
						draft,
					);
				}
				const preview = await page.context().newPage();
				const errors = [];
				preview.on('pageerror', (error) => errors.push(error.message));
				await preview.goto(url('?page_id=' + draft + '&preview=true'), {
					waitUntil: 'domcontentloaded',
				});
				const content = await preview.locator('.panel-layout').first().innerText();
				assert.ok(content.includes(visible) && content.includes(dormant));
				if (reconnect) {
					assert.equal(
						await preview
							.locator('.panel-layout')
							.first()
							.locator(':scope > .panel-grid')
							.count(),
						1,
					);
					assert.ok(content.indexOf(dormant) < content.indexOf(visible));
				}
				if (missing) {
					const rows = preview
						.locator('.panel-layout')
						.first()
						.locator(':scope > .panel-grid');
					assert.equal(await rows.count(), 2);
					assert.equal((await rows.first().innerText()).trim(), visible);
					assert.equal((await rows.last().innerText()).trim(), dormant);
				}
				if (!classic)
					assert.match(await preview.locator('body').innerText(), /Beach report/);
				assert.deepEqual(errors, []);
				await visit();
				const privateCopy = await reader.request.get(url('?page_id=' + draft));
				assert.ok(!(await privateCopy.text()).includes(dormant));
				assert.equal(snapshot(), before);
			},
		);
}
