import { test } from 'node:test';
import assert from 'node:assert/strict';
import { classicPage, encode, unpack } from '../editor/transfer.ts';
import {
	write,
	read,
	createWidget,
	widgetAt,
	widgetInsert,
	newRow,
	rowInsert,
	emptyPage,
} from '../editor/layout.ts';

const first = { row: 0, column: 0, position: 0 };
test('Classic source is passed unchanged to the configured text, editor or HTML widget', () => {
	const content = ' \n<p>Île et côte</p>\n[old_gallery] ';
	for (const name of [
		'WP_Widget_Text',
		'Custom_Text_Widget',
		'SiteOrigin_Widget_Editor_Widget',
		'WP_Widget_Custom_HTML',
	]) {
		const widget = write(classicPage(content, name)).widgets[0];
		assert.equal(widget.panels_info.class, name);
		assert.equal(widget.text ?? widget.content, content);
	}
});
const page = widgetInsert(
	rowInsert(emptyPage(), 0, newRow([1, 2])),
	first,
	createWidget('WP_Widget_Text', { text: 'Ordinary text', repeat: [{ opaque: 'stored' }] }),
);
test('widget, row and layout clipboard keep exactly one compatible payload', () => {
	for (const [kind, raw] of [
		['widget', widgetAt(page, first)],
		['row', page.rows[0]],
		['layout', page],
	]) {
		const restored = unpack(encode(raw));
		assert.equal(restored.kind, kind);
		assert.equal(widgetAt(restored.page, first).instance.repeat[0].opaque, 'stored');
		assert.equal(restored.page.rows[0].columns.length, kind === 'widget' ? 1 : 2);
	}
});
test('export reader accepts classic JSON and refuses unsupported clipboard documents', () => {
	assert.deepEqual(write(unpack(JSON.stringify(write(page))).page), write(page));
	for (const value of [
		'{}',
		'[]',
		'""',
		'false',
		'{"widgets":[]}',
		{ siteorigin: 'widget', version: 1, content: write(page) },
		{ siteorigin: 'row', version: 3, content: write(page) },
	])
		assert.throws(() => unpack(value));
});
