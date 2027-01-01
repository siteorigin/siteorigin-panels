import { test } from 'node:test';
import assert from 'node:assert/strict';
import { read } from '../editor/layout.ts';
import {
	viewport,
	fittedHeight,
	plainLayout,
	previewExtent,
	shell,
} from '../editor/preview-document.ts';

test('Preview shells carry the resolved document language and the WordPress RTL body class', () => {
	const arabic = shell([], true, 'rtl', 'ar_EG');
	assert.match(arabic, /<html lang="ar-EG" dir="rtl">/);
	assert.match(arabic, /<body class="rtl">/);
	const english = shell([], false, 'ltr', 'en-US');
	assert.match(english, /<html lang="en-US" dir="ltr">/);
	assert.match(english, /<body>/);
	assert.match(shell([], false, 'auto', ''), /<html lang="en" dir="ltr">/);
});

test('Live preview applies the theme constraint outside the editable layout only when requested', () => {
	const preview = (mode) => shell([], true, 'ltr', 'en', mode);
	assert.match(
		preview('padded'),
		/class="wp-block-post-content is-layout-constrained has-global-padding"><main data-so-preview>/,
	);
	assert.match(
		preview('constrained'),
		/class="wp-block-post-content is-layout-constrained"><main data-so-preview>/,
	);
	for (const mode of [undefined, '', 'other']) {
		assert.doesNotMatch(preview(mode), /is-layout-constrained|has-global-padding/);
	}
});

test('Fitting a passive preview keeps viewport heights stable and limits very tall documents', () => {
	const style = { height: '147px' };
	const frame = {
		style,
		ownerDocument: { defaultView: { innerHeight: 920 } },
		contentWindow: {
			get innerHeight() {
				return parseInt(style.height, 10);
			},
		},
	};
	function fit(height, inline = true) {
		const prior = style.height;
		const root = {
			getBoundingClientRect: () => ({ height: height(frame.contentWindow.innerHeight) }),
		};
		const result = previewExtent(frame, root, inline);
		assert.equal(style.height, prior, 'A probe must restore the current frame style');
		return result;
	}
	assert.deepEqual(
		fit((h) => h + 120),
		{ frame: 920, visible: 920 },
	);
	assert.deepEqual(
		fit((h) => h / 2),
		{ frame: 920, visible: 464 },
	);
	style.height = '920px';
	assert.deepEqual(
		fit((h) => h / 2),
		{ frame: 920, visible: 464 },
	);
	assert.deepEqual(
		fit(() => 2000.2),
		{ frame: 2005, visible: 2005 },
	);
	assert.deepEqual(
		fit(() => 2000.2, false),
		{ frame: 1600, visible: 1600 },
	);
	assert.deepEqual(
		fit(() => 18000),
		{ frame: 12000, visible: 12000 },
	);
	assert.deepEqual(
		fit(() => 10),
		{ frame: 92, visible: 92 },
	);
});

function layout(widgetClass, text) {
	return read({
		grids: [{ cells: 1 }],
		grid_cells: [{ grid: 0, weight: 1 }],
		widgets: [{ text, panels_info: { class: widgetClass, grid: 0, cell: 0 } }],
	});
}

test('Only plain layouts without active resources reuse a preview document', () => {
	const basic = layout('WP_Widget_Text', 'Some text');
	assert.ok(plainLayout(basic, '<p>Some text</p>'));
	assert.ok(plainLayout(layout('WP_Widget_Custom_HTML', ''), ''));
	for (const name of [
		'SiteOrigin_Panels_Widgets_Layout',
		'Unknown_Widget',
		'SiteOrigin_Widget_Slider_Widget',
		'WP_Widget_Block',
	]) {
		assert.equal(plainLayout(layout(name, ''), '<p>A</p>'), false);
	}
	for (const markup of [
		'<iframe></iframe>',
		'<form>',
		'<script>',
		'<video></video>',
		'<style>',
		'<link rel="stylesheet">',
		'<div data-wp-interactive="widget">',
	]) {
		assert.equal(plainLayout(basic, markup), false, markup);
	}
	for (const shortcode of ['[gallery]', '[custom item="3"]', '[audio/]']) {
		assert.equal(plainLayout(layout('WP_Widget_Text', shortcode), '<p>Results</p>'), false);
	}
});

test('The configured static list covers all instance values without overriding dynamic markup', () => {
	const plain = layout('Plain_Widget', 'Location and hours');
	const markup = '<p>Location and hours</p>';
	const allow = ['Plain_Widget'];
	const child = '&#92;SiteOrigin_Panels_Widgets_Layout';
	assert.equal(plainLayout(layout(child, ''), markup, [child]), false);
	assert.equal(plainLayout(plain, markup), false);
	assert.equal(plainLayout(plain, markup, allow), true);
	assert.equal(plainLayout(plain, '<iframe></iframe>', allow), false);
	assert.equal(plainLayout(layout('WP_Widget_Text', 'Hello'), markup, []), false);
	assert.equal(plainLayout(layout('WP_Widget_Text', 'Hello'), markup, {}), false);
	const nested = plain.rows[0].columns[0].widgets[0].instance;
	for (const item of [
		'[artist:title]',
		'First line\nhttps://example.com/watch?id=1\nLast line',
		'[',
	]) {
		nested.settings = [{ caption: item }];
		assert.equal(plainLayout(plain, markup, allow), false);
	}
	nested.settings = { caption: 'Visit https://example.com/ for the schedule.' };
	assert.equal(plainLayout(plain, markup, allow), true);
});

test('Preview viewports honor site breakpoints before fitting a narrow editing panel', () => {
	for (const [device, pixels] of [
		['desktop', 1280],
		['tablet', 820],
		['mobile', 390],
	]) {
		assert.deepEqual(viewport(device, 312, true, {}), { pixels, scale: 312 / pixels });
		assert.deepEqual(viewport(device, 312, false, {}), { pixels, scale: 1 });
	}
	const wide = { 'mobile-width': '1000px', 'tablet-width': 1500 };
	assert.equal(viewport('desktop', 500, true, wide).pixels, 1501);
	assert.equal(viewport('tablet', 500, true, wide).pixels, 1001);
	assert.equal(viewport('mobile', 500, true, { 'mobile-width': 320 }).pixels, 320);
	assert.equal(viewport('desktop', 1700, true, {}).pixels, 1700);
	assert.equal(
		viewport('tablet', 880, true, { 'mobile-width': null, 'tablet-width': -50 }).pixels,
		820,
	);
});

test('Wide breakpoints retain a real desktop viewport without unbounded frame dimensions', () => {
	const settings = { 'mobile-width': 4500, 'tablet-width': 5120 };
	assert.equal(viewport('tablet', 320, true, settings).pixels, 4501);
	assert.equal(viewport('desktop', 320, true, settings).pixels, 5121);
	assert.equal(viewport('desktop', 320, false, settings).scale, 1);
	for (const width of [10000, 1000000]) {
		const { pixels, scale } = viewport('desktop', 320, true, { 'tablet-width': width });
		assert.equal(pixels, 10001);
		assert.equal(scale, 320 / pixels);
		const height = fittedHeight(920, pixels, scale);
		assert.ok(height > 0);
		assert.ok(height * pixels <= 4096 * 4096);
	}
	assert.equal(fittedHeight(760, 1280, 0.5), 1520);
	assert.equal(fittedHeight(900, 1280, 0.01), 12000);
});
