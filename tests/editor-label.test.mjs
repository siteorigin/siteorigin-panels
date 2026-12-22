import assert from 'node:assert/strict';
import { test } from 'node:test';
import { layoutLabel } from '../editor/block-label.ts';

const title = 'SiteOrigin Layout';
const view = (panelsData, context = 'list-view') => layoutLabel({ panelsData }, context, title);

test('WordPress names take precedence over Layout labels, including on a malformed old block', () => {
	const metadata = { name: 'Ship log' };
	for (const context of ['list-view', 'breadcrumb', 'visual', 'accessibility']) {
		assert.equal(layoutLabel({ metadata, panelsData: '{' }, context, title), metadata.name);
		assert.equal(
			layoutLabel({ metadata, panelsData: { grids: [{ label: 'Tides' }] } }, context, title),
			metadata.name,
		);
	}
	assert.equal(layoutLabel({ metadata }, 'other', title), undefined);
	assert.equal(layoutLabel(undefined, 'list-view', title), undefined);
});

test('List View reads explicit labels in legacy maps and avoids repeating the block title in a screen reader', () => {
	const layout = {
		grids: { top: {}, end: { label: '  <b>Havre</b>    nord  ' } },
		widgets: { main: { panels_info: { label: 'Tides' } } },
	};
	const encoded = JSON.stringify(JSON.stringify(JSON.stringify(layout)));
	for (const data of [layout, encoded]) {
		assert.equal(view(data), title + ' · Havre nord');
		assert.equal(view(data, 'accessibility'), 'Havre nord');
	}
	assert.equal(view({ widgets: layout.widgets }), title + ' · Tides');
	assert.equal(view({ widgets: [{ info: { label: 0 } }] }), title + ' · 0');
	assert.equal(
		view({ grids: [{ label: '🌊'.repeat(72) + '!' }] }),
		title + ' · ' + '🌊'.repeat(72) + '…',
	);
});

test('List View leaves private widget content, unseen nested settings and malformed data alone', () => {
	const instance = {
		title: 'Discuss with the owner',
		text: 'Temporary notes',
		panels_info: { class: 'Absent_Widget', widget_id: 'private-identifier' },
		info: { label: 'Superseded metadata' },
		panels_data: { grids: [{ label: 'Nested' }] },
	};
	for (const data of [null, [], '{', { grids: [{ label: title }] }, { widgets: [instance] }])
		assert.equal(view(data), undefined);
});
