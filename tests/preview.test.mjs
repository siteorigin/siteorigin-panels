import { test } from 'node:test';
import assert from 'node:assert/strict';
import { read } from '../editor/layout.ts';
import { plainLayout } from '../editor/preview-document.ts';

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
