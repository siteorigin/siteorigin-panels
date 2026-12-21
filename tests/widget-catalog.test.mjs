import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
	available,
	caption,
	groupWidgets,
	names,
	plainLabel,
	searchWords,
} from '../editor/widget-catalog.ts';

const catalog = [
	['Text', { title: 'Text', groups: 'wordpress' }],
	['SiteOrigin_Panels_Widgets_Layout', { name: 'Layout Builder', groups: ['siteorigin'] }],
	['Button', { name: 'Button', groups: ['siteorigin', 'so-widgets-bundle'] }],
	['Trail', { name: 'Trail marker', groups: { 0: 'trails', 2: 'wordpress' } }],
	['Unregistered', { name: 'Unregistered', installed: false }],
	['Bad', null],
];
const labels = {
	all: 'All',
	recent: 'Recent',
	wordpress: 'WordPress',
	siteorigin: 'SiteOrigin',
	'so-widgets-bundle': 'Widgets Bundle',
};

test('Widget groups accept numeric entries, named tabs and old string group assignments', () => {
	const registered = {
		0: { title: 'Everything', filter: { installed: true, groups: '' } },
		trails: {
			title: 'Trail notices',
			filter: { groups: ['trails'] },
			message: '<strong>View notices</strong>',
		},
		core: { title: 'Core', filter: { groups: 'wordpress' } },
		builtin: { title: 'Page Builder', filter: { groups: ['panels'] } },
		mixed: { title: 'Common', filter: { groups: ['trails', 'so-widgets-bundle'] } },
		empty: { title: 'Unavailable', filter: { installed: false } },
	};
	const choices = groupWidgets(catalog, registered, ['Trail', 'Text', 'Unregistered'], labels);
	assert.deepEqual(
		choices.map((item) => item.label),
		[
			'Everything',
			'Recent',
			'Trail notices',
			'Core',
			'Page Builder',
			'Common',
			'SiteOrigin',
			'Widgets Bundle',
		],
	);
	const members = (id) => [...choices.find((item) => item.id === id).members];
	assert.deepEqual(members('recent'), ['Trail', 'Text']);
	assert.deepEqual(members('tab:core'), ['Text', 'Trail']);
	assert.deepEqual(members('tab:builtin'), ['SiteOrigin_Panels_Widgets_Layout']);
	assert.deepEqual(members('tab:mixed'), ['Trail', 'Button']);
	assert.equal(plainLabel(choices[2].message), 'View notices');
});
test('Widget lists deduplicate names and ignore absent settings without assuming a label is HTML', () => {
	assert.deepEqual(names([' Trail ', 'Trail', false, {}, null, 'Text', 7]), ['Trail', 'Text']);
	assert.deepEqual(names({ 0: 'Button', 1: 'Text' }), ['Button', 'Text']);
	for (const item of [
		null,
		[],
		{},
		{ name: 'A', installed: false },
		{ name: 'A', installed: '0' },
	])
		assert.equal(available(item), false);
	assert.equal(available({ title: 'Installed' }), true);
	assert.equal(plainLabel(42), '42');
	assert.deepEqual(searchWords('  Café_perché — 山, أخبار '), [
		'cafe',
		'perche',
		'—',
		'山,',
		'اخبار',
	]);
});

test('Widget subtitles respect a chosen field, optional nested lookups and explicit hiding', () => {
	const data = {
		title: '<em>First</em> caption',
		text: 'Body',
		acf: { guide: 'Private' },
		_sow_form: { guide: 'Internal' },
		style: { guide: 'Style' },
		panels_data: { guide: 'Other builder' },
		items: [{ guide: '<b>Trail</b> one' }, { guide: 'Trail two' }],
	};
	assert.equal(caption(data), 'First caption');
	assert.equal(caption(data, { panels_title: false }), '');
	assert.equal(caption(data, { panels_title: 'text' }), 'Body');
	assert.equal(caption(data, { panels_title: 'guide' }), '');
	assert.equal(
		caption(data, { panels_title: 'guide', panels_title_check_sub_fields: true }),
		'Trail one',
	);
	assert.equal(caption({ title: '<!--empty-->', headline: { text: 'Coast' } }), 'Coast');
	assert.equal(caption({ title: '', content: '<p>Walk <i>together</i></p>' }), 'Walk together');
});
