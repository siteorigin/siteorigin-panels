import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip, url } from './browser/session.mjs';
import { localSite, mountFixture } from './browser/editor-cli.mjs';

test(
	'Third-party widget control scripts run once after page editor setup',
	{
		skip:
			skip ||
			(!process.env.WP_CLI_PATH || !process.env.WP_ROOT
				? 'Requires a local WordPress fixture.'
				: false),
		timeout: 90000,
	},
	async (t) => {
		const { theme } = localSite('');
		mountFixture(
			t,
			'so-test-sidebar-setup.php',
			new URL('./browser/sidebar-setup.php', import.meta.url),
		);
		const page = await session(t);
		const cases = [
			['index.php', 0],
			['post-new.php?post_type=page&siteorigin_panels=1', 1, 'classic'],
			['post-new.php?post_type=page&block-editor=1', 1, 'block'],
		];
		if (!theme) cases.push(['widgets.php', 1]);
		for (const [route, expected, mode] of cases) {
			await page.goto(url('wp-admin/' + route));
			const item = page.locator('#so-test-widget-setup');
			if (mode) assert.equal(await item.getAttribute('data-editor'), mode, route);
			assert.equal(await item.getAttribute('data-count'), String(expected), route);
			const calls = await page.evaluate(() => window.soFormControl || []);
			assert.equal(calls.length, expected, route);
			if (mode)
				assert.ok(calls[0], 'Widget setup must follow the Page Builder enqueue action');
		}
	},
);

test(
	'Legacy forms, JSON, block and theme previews present the submitted document without saving it',
	{ skip, timeout: 75000 },
	async (t) => {
		const page = await session(t);
		await page.goto(url('wp-admin/post-new.php?post_type=page&siteorigin_panels=1'), {
			waitUntil: 'domcontentloaded',
		});
		await page.waitForFunction(
			() => window.wp?.apiFetch && window.SiteOriginPanelsConfig?.legacyOptions,
		);
		const id = await page.evaluate(async () => {
			const page = await wp.apiFetch({
				path: '/wp/v2/pages',
				method: 'POST',
				data: {
					status: 'draft',
					title: 'Editor extension requests',
					content: 'Unchanged copy',
				},
			});
			return page.id;
		});
		assert.ok(id > 0);
		try {
			await page.goto(
				url('wp-admin/post.php?post=' + id + '&action=edit&siteorigin_panels=1'),
				{ waitUntil: 'domcontentloaded' },
			);
			await page.waitForFunction(
				() => window.SiteOriginPanelsConfig?.legacyOptions?.liveEditor,
			);
			const result = await page.evaluate(async (id) => {
				const options = window.SiteOriginPanelsConfig.legacyOptions;
				const ajax = new URL(options.ajaxurl);
				const live = new URL(options.liveEditor);
				const block = new URL(options.previewUrl);
				const source = {
					grids: [{ cells: 1 }],
					grid_cells: [{ grid: 0, weight: 1 }],
					widgets: [
						{
							title: 'Lookout',
							content: '<p>View of the harbour</p>',
							panels_info: { grid: 0, cell: 0, class: 'WP_Widget_Custom_HTML' },
						},
					],
				};
				const payload = JSON.stringify(source);
				async function request(target, values) {
					const response = await fetch(target, {
						method: 'POST',
						mode: 'same-origin',
						body: new URLSearchParams(values),
					});
					const body = await response.text();
					return {
						ok: response.ok,
						status: response.status,
						html: body,
						isolation: response.headers.get('document-isolation-policy'),
					};
				}
				const form = await request(ajax, {
					action: 'so_panels_widget_form',
					post_id: id,
					widget: 'WP_Widget_Archives',
					instance: JSON.stringify({ title: 'Cliffs and coast' }),
					raw: 'true',
				});
				const text = await request(ajax, {
					action: 'so_panels_builder_content',
					post_id: id,
					panels_data: payload,
				});
				const data = await request(ajax, {
					action: 'so_panels_builder_content_json',
					post_id: id,
					panels_data: payload,
				});
				const doc = JSON.parse(data.html);
				const preview = await request(block, {
					action: 'so_panels_layout_block_preview',
					post_id: id,
					panelsData: payload,
				});
				const values = { live_editor_post_ID: id, live_editor_panels_data: payload };
				const theme = await request(live, values);
				const dialog = new URL(window.SiteOriginPanelsConfig.ajaxUrl);
				dialog.searchParams.set('action', 'so_panels_live_editor_preview');
				dialog.searchParams.set('_panelsnonce', live.searchParams.get('_panelsnonce'));
				dialog.searchParams.set('siteorigin_panels_live_editor_isolated', '1');
				const embedded = await request(dialog, values);
				live.searchParams.set('siteorigin_panels_live_editor_isolated', '1');
				const isolated = await request(live, values);
				const reread = await wp.apiFetch({ path: '/wp/v2/pages/' + id + '?context=edit' });
				return {
					status: [form, text, data, preview, theme, embedded, isolated].map(
						(item) => item.status,
					),
					fields:
						form.html.includes('name="widgets[{$id}][title]"') &&
						form.html.includes('Cliffs and coast'),
					portable:
						text.html.includes('View of the harbour') && text.html === doc.post_content,
					data:
						doc.preview.includes('panel-layout') &&
						doc.sanitized_panels_data.widgets[0].title === 'Lookout',
					preview:
						preview.html.includes('panel-layout') &&
						preview.html.includes('<style>') &&
						preview.html.includes('View of the harbour'),
					frames: [theme, embedded, isolated].map(
						(item) =>
							item.html.includes('View of the harbour') &&
							item.html.includes('panel-layout'),
					),
					policies: [theme, embedded, isolated].map((item) => item.isolation),
					content: reread.content.raw,
					statusAfter: reread.status,
				};
			}, id);
			assert.deepEqual(result.status, [200, 200, 200, 200, 200, 200, 200]);
			assert.equal(result.fields, true);
			assert.equal(result.portable, true);
			assert.equal(result.data, true);
			assert.equal(result.preview, true);
			assert.deepEqual(result.frames, [true, true, true]);
			assert.deepEqual(result.policies, [
				null,
				'isolate-and-credentialless',
				'isolate-and-credentialless',
			]);
			assert.equal(result.statusAfter, 'draft');
			assert.equal(result.content, 'Unchanged copy');
		} finally {
			await page.evaluate(
				(id) =>
					wp.apiFetch({ path: '/wp/v2/pages/' + id + '?force=true', method: 'DELETE' }),
				id,
			);
		}
	},
);
test(
	'The WordPress heartbeat endpoint saves an explicit classic edit without publishing',
	{ skip, timeout: 60000 },
	async (t) => {
		const page = await session(t);
		await page.goto(url('wp-admin/post-new.php?post_type=page&siteorigin_panels=1'));
		const id = await page.evaluate(
			async () =>
				(
					await wp.apiFetch({
						path: '/wp/v2/pages',
						method: 'POST',
						data: { title: 'Classic heartbeat test', status: 'draft' },
					})
				).id,
		);
		try {
			await page.goto(
				url('wp-admin/post.php?post=' + id + '&action=edit&siteorigin_panels=1'),
			);
			const result = await page.evaluate(async (id) => {
				const data = {
					grids: [{ cells: 1 }],
					grid_cells: [{ grid: 0, weight: 1 }],
					widgets: [
						{
							panels_info: { grid: 0, cell: 0, class: 'WP_Widget_Text' },
							text: 'Dawn • 海岸',
							visual: true,
						},
					],
				};
				const nonce = document.getElementById('_sopanels_nonce').value;
				const version = document.querySelector('[name="so_panels_document_version"]').value;
				const form = new URLSearchParams({
					action: 'heartbeat',
					screen_id: 'page',
					_nonce: heartbeatSettings.nonce,
					'data[panels]': JSON.stringify({ data, id, nonce, version }),
				});
				const response = await fetch(ajaxurl, { method: 'POST', body: form });
				const reply = await response.json();
				const post = await wp.apiFetch({ path: '/wp/v2/pages/' + id + '?context=edit' });
				return {
					allowed:
						!!reply.panels?.version && !reply.error && reply.panels.version !== version,
					status: post.status,
				};
			}, id);
			assert.deepEqual(result, { allowed: true, status: 'draft' });
			await page.reload();
			const data = JSON.parse(
				await page.locator('[data-so-post] textarea[name="panels_data"]').inputValue(),
			);
			assert.equal(data.widgets[0].text, 'Dawn • 海岸');
		} finally {
			await page.evaluate(
				(id) =>
					wp.apiFetch({ path: '/wp/v2/pages/' + id + '?force=true', method: 'DELETE' }),
				id,
			);
		}
	},
);
