import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFile, readdir } from 'node:fs/promises';
import { cloneRow, read, targets, write } from '../editor/layout.ts';

const folder = new URL('../editor/patterns/', import.meta.url);
const files = (await readdir(folder)).filter((name) => name.endsWith('.json'));

test('The starter library contains local, self-contained layouts', async () => {
	assert.ok(files.length > 0);
	for (const file of files) {
		const source = await readFile(new URL(file, folder), 'utf8');
		const { name, description, panels_data: data } = JSON.parse(source);
		assert.ok(name?.trim() && description?.trim(), file);
		const page = read(data, false);
		assert.ok(page.rows.length && targets(page).length, file);
		assert.deepEqual(write(page), data, file);
		for (const row of page.rows) {
			assert.equal(row.fields.style?.heading_color, undefined, file);
			const sum = row.columns.reduce((total, cell) => total + Number(cell.fields.weight), 0);
			assert.ok(Math.abs(sum - 1) < 1e-6, file);
		}
		for (const widget of data.widgets) {
			assert.equal(widget.panels_info.class, 'WP_Widget_Text', file);
			assert.ok(widget.text.trim(), file);
			assert.doesNotMatch(widget.text, /<(?:script|iframe|img|video)\b|https?:\/\//i, file);
		}
		const copy = write({ ...page, rows: page.rows.map(cloneRow) });
		assert.deepEqual(
			copy.widgets.map((w) => w.text),
			data.widgets.map((w) => w.text),
			file,
		);
		assert.equal(
			new Set(copy.widgets.map((w) => w.panels_info.widget_id)).size,
			data.widgets.length,
			file,
		);
	}
});
