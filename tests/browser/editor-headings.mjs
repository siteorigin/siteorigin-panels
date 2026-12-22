import assert from 'node:assert/strict';
import { cli, mountFixture } from './editor-cli.mjs';
import { session, url } from './session.mjs';
import {
	apply,
	control,
	dialog,
	draft,
	layout,
	menu,
	saveClassic,
	textbox,
} from './editor-page.mjs';

const column = '#1d6b54';
const closer = '#b54229';
const chosen = '#365ab6';
const destination = '#7b3d85';
const modes = ['legacy', 'modern', 'legacy-float', 'modern-float'];

function headings(bundle, article) {
	const widgets = [];
	const probes = {};
	const add = (name, fields, token, style = {}, cell = 1) => {
		const id = widgets.length;
		widgets.push({
			...fields,
			panels_info: {
				class: name,
				grid: 0,
				cell,
				id,
				widget_id: token,
				label: token,
				style: { ...style, class: token },
			},
		});
	};
	const linked = (selector, color) => {
		probes[selector] = color;
		probes[selector + ' a'] = color;
	};
	// The first column introduces the same color we later set on a widget in
	// the second column. Combining repeated declarations must not swap priority.
	const html = 'WP_Widget_Custom_HTML';
	add(html, { content: '<h2>Harbour</h2>' }, 'pier', {}, 0);
	probes['.pier h2'] = closer;
	add(html, { title: 'Path', content: '<h4><a href="/route">North path</a></h4>' }, 'jetty');
	const titles = Array.from({ length: 6 }, (_, i) => {
		const tag = 'h' + (i + 1);
		linked('.cliffs .levels ' + tag, column);
		return '<' + tag + '><a href="/point">Point ' + (i + 1) + '</a></' + tag + '>';
	});
	add(
		html,
		{ title: 'Cliffs', content: '<div class="levels">' + titles.join('') + '</div>' },
		'cliffs',
	);
	probes['.cliffs .widget-title'] = column;
	add(html, { content: '<h3><a href="/stream">Crossing</a></h3>' }, 'stream', {
		link_color: destination,
	});
	probes['.stream h3'] = column;
	probes['.stream h3 a'] = destination;
	add(
		'WP_Widget_Block',
		{
			content:
				'<!-- wp:group {"style":{"elements":{"heading":{"color":{"text":"#765d4d"}}}}} -->' +
				'<div class="wp-block-group"><!-- wp:heading {"style":{"elements":{"link":{"color":{"text":"#c04754"}}}}} -->' +
				'<h2 class="wp-block-heading"><a href="/bay">Tidal pool</a></h2>' +
				'<!-- /wp:heading --></div><!-- /wp:group -->',
		},
		'tidal',
	);
	linked('.tidal h2', column);
	add(
		html,
		{
			content:
				'<section class="route"><div class="slope"><h4 class="gentle">Low</h4><h4 class="steep">High</h4></div></section>',
		},
		'incline',
	);
	probes['.route .gentle'] = column;
	probes['.route .slope .steep'] = chosen;
	if (bundle) {
		for (const own of [false, true]) {
			const prefix = own ? 'own-' : 'plain-';
			const color = own ? chosen : '';
			add(
				'SiteOrigin_Widget_Headline_Widget',
				{
					headline: { text: 'Lookout', destination_url: '/lookout', tag: 'h2', color },
				},
				prefix + 'lookout',
			);
			linked('.' + prefix + 'lookout .sow-headline', color || column);
			add(
				'SiteOrigin_Widget_Cta_Widget',
				{
					title: 'Try a walk',
					design: { colors: { title_color: color }, fonts: { title_tag: 'h4' } },
				},
				prefix + 'walk',
			);
			probes['.' + prefix + 'walk .sow-cta-title'] = color || column;
			add(
				'SiteOrigin_Widget_Features_Widget',
				{
					features: [{ title: 'River', more_url: '/river' }],
					title_link: true,
					fonts: { title_options: { tag: 'h5', color } },
				},
				prefix + 'river',
			);
			linked('.' + prefix + 'river .sow-features-feature-title', color || column);
			add(
				'SiteOrigin_Widget_Hero_Widget',
				{
					frames: [{ content: '<h2><a href="/ridge">Ridge</a></h2>' }],
					design: own ? { heading_color: color } : {},
				},
				prefix + 'ridge',
			);
			linked('.' + prefix + 'ridge .sow-slider-image h2', color || '#ffffff');
		}
	}
	if (article) {
		for (const variant of ['inherited', 'custom', 'widget']) {
			const explicit = variant === 'custom' ? { color: chosen } : {};
			const priority = variant === 'widget' ? { heading_color: closer } : {};
			add(
				'SiteOrigin_Widget_Author_Box_Widget',
				{
					settings: { link_name: true, avatar: false },
					design: { name: explicit },
				},
				variant + '-author',
				priority,
			);
			add(
				'SiteOrigin_Widget_Recent_Posts_Widget',
				{
					recent_settings: { post_title: true },
					recent_design: { title: explicit },
					recent_query: 'post_type=post&posts_per_page=1&post__in=' + article,
				},
				variant + '-news',
				priority,
			);
			probes['.' + variant + '-news .sow-recent-posts-title a'] = explicit.color || '#2d2d2d';
			probes['.' + variant + '-author .sow-author-box-title a'] = explicit.color || '#2d2d2d';
		}
	}
	return {
		probes,
		data: {
			grids: [{ cells: 2 }],
			grid_cells: [
				{ grid: 0, index: 0, weight: 0.5, style: { heading_color: closer } },
				{ grid: 0, index: 1, weight: 0.5, style: {} },
			],
			widgets,
		},
	};
}

async function change(page, board, widget, before, next) {
	const modal = dialog(page);
	await menu(
		board,
		widget ? 'jetty actions' : 'Row 1, Column 2 actions',
		widget ? 'Widget styles' : 'Column styles',
	);
	const design = modal.locator('[data-so-style-group="design"]');
	const fields = await design
		.locator('[data-so-style-field]')
		.evaluateAll((items) => items.map((item) => item.dataset.soStyleField));
	assert.equal(fields[fields.indexOf('link_color_hover') + 1], 'heading_color');
	await modal.getByRole('searchbox').first().fill('Heading');
	const input = textbox(page, 'Heading Color');
	assert.equal(await input.inputValue(), before);
	if (next) await input.fill(next);
	else await control(modal, 'Clear Heading Color').click();
	await apply(page);
	await modal.waitFor({ state: 'hidden' });
}

async function compare(root, probes, nearest, mode) {
	const result = await root.locator('.pier h2').evaluate(
		(start, expected) => {
			const area = start.closest('.panel-layout');
			const doc = area.ownerDocument;
			const css = doc.createElement('style');
			css.textContent = '.route .gentle {color:#763531} .route .slope .steep {color:#365ab6}';
			doc.head.append(css);
			const mismatches = [];
			for (const [selector, hex] of Object.entries(expected)) {
				const matches = area.querySelectorAll(selector);
				const color =
					matches.length === 1
						? doc.defaultView.getComputedStyle(matches[0]).color
						: matches.length + ' entries';
				const wanted =
					'rgb(' +
					hex
						.slice(1)
						.match(/../g)
						.map((x) => parseInt(x, 16))
						.join(', ') +
					')';
				if (color !== wanted) mismatches.push({ selector, color, wanted });
			}
			return {
				css: area.dataset.soLayout || 'modern',
				float: !!area.querySelector('.panel-legacy-grid'),
				mismatches,
			};
		},
		{
			...probes,
			'.jetty .widget-title': nearest,
			'.jetty h4': nearest,
			'.jetty h4 a': nearest,
		},
	);
	assert.equal(result.float, mode.endsWith('-float'), mode);
	assert.equal(
		result.css,
		mode.startsWith('modern') ? 'modern' : mode.replace('legacy', 'classic'),
		mode,
	);
	return result.mismatches.map((item) => ({ mode, ...item }));
}

export async function checkHeadings(t) {
	mountFixture(
		t,
		'so-panels-heading-modes.php',
		new URL('./editor-heading-modes.php', import.meta.url),
	);
	const page = await session(t);
	const select = (page, mode) => page.setExtraHTTPHeaders({ 'X-SO-Heading-Test': mode });
	await select(page, modes[0]);
	const board = await draft(page);
	const created = Number(await page.locator('#post_ID').inputValue());
	assert.ok(Number.isInteger(created) && created > 0);
	t.after(() => cli('post', 'delete', String(created), '--force'));
	const [bundle, article] = await page.evaluate(async () => {
		const installed = (widget) =>
			window.SiteOriginPanelsConfig.widgets['SiteOrigin_Widget_' + widget + '_Widget'];
		const news = ['Recent_Posts', 'Author_Box'].every(installed)
			? await wp.apiFetch({ path: '/wp/v2/posts?status=publish&per_page=1&_fields=id' })
			: [];
		return [['Headline', 'Cta', 'Features', 'Hero'].every(installed), news[0]?.id];
	});
	if (!bundle)
		t.diagnostic(
			'Enable Headline, Call to Action, Features and Hero for extra heading checks.',
		);
	if (!article)
		t.diagnostic(
			'Enable Author Box and Recent Posts with a published post to check title links.',
		);
	const { data, probes } = headings(bundle, article);
	await page.evaluate((data) => window.soPanelsBuilderView.setData(data), data);
	await control(board, 'Styles for Row 1').click();
	assert.equal(await dialog(page).locator('[data-so-style-field="heading_color"]').count(), 0);
	await control(dialog(page), 'Cancel').click();
	await change(page, board, false, '', column);
	const viewer = await page.context().newPage();
	const failures = [];
	for (const [before, value] of [
		['', ''],
		['', closer],
		[closer, ''],
	]) {
		if (before || value) await change(page, board, true, before, value);
		const id = await saveClassic(page);
		assert.equal(id, created);
		await board.waitFor();
		const saved = await layout(page);
		assert.equal(saved.grid_cells[1].style.heading_color, column);
		assert.equal(saved.widgets[1].panels_info.style.heading_color || '', value);
		for (const mode of value ? modes : [modes[0]]) {
			await select(viewer, mode);
			await viewer.goto(url('?page_id=' + id + '&preview=true'), { waitUntil: 'load' });
			failures.push(...(await compare(viewer, probes, value || column, mode)));
		}
		if (!value) continue;
		await control(board, 'Live editor').click();
		const frame = page.frameLocator('iframe.sop-frame');
		await page.locator('iframe.sop-frame[aria-busy="false"]').waitFor();
		failures.push(...(await compare(frame, probes, value, modes[0])));
		await control(dialog(page), 'Close').last().click();
	}
	assert.deepEqual(failures, []);
}
