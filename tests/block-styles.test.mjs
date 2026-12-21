import assert from 'node:assert/strict';
import { test } from 'node:test';
import { carriesWrapper } from '../editor/block-data.ts';
import {
	alignment,
	inheritedAlignment,
	nativeStyles,
	portableStyle,
	widgetHeading,
} from '../editor/block-styles.ts';

test('Widget titles keep the configured heading levels and simple class names', () => {
	for (const level of [1, 2, 3, 4, 5, 6]) {
		assert.deepEqual(widgetHeading(`<h${level}>{{title}}</h${level}>`), { level });
	}
	assert.deepEqual(widgetHeading(" <h4 class='widget-title   trail'> {{title}} </h4>"), {
		level: 4,
		className: 'widget-title trail',
	});
	for (const absent of ['', undefined, 'A template without a title']) {
		assert.deepEqual(widgetHeading(absent), { level: 3, className: 'widget-title' });
	}
	for (const wrapper of [
		'{{title}}',
		'<p>{{title}}</p>',
		'<h1>{{title}}</h2>',
		'<h7>{{title}}</h7>',
		'<h3>Fixed text {{title}}</h3>',
		'<h3><em>{{title}}</em></h3>',
		'<h3 class="trail" data-id="1">{{title}}</h3>',
		'<h3>{{title}}</h3><h3>{{title}}</h3>',
	])
		assert.equal(widgetHeading(wrapper), undefined);
});

test('Conversion checks both the target schema and the attributes named by bindings', () => {
	const attrs = {
		anchor: 'trailhead',
		className: 'trail-guide',
		lock: { remove: false },
		metadata: {
			name: 'Area',
			bindings: { className: { source: 'core/post-meta', args: { key: 'guide' } } },
		},
	};
	const schema = { anchor: {}, className: {}, metadata: {}, lock: {} };
	assert.ok(carriesWrapper(attrs, schema));
	assert.ok(!carriesWrapper(attrs, { anchor: {}, className: {}, lock: {} }));
	assert.ok(!carriesWrapper({ metadata: attrs.metadata }, { metadata: {} }));
	assert.ok(!carriesWrapper({ metadata: { bindings: { panelsData: {} } } }, schema));
	assert.ok(!carriesWrapper({ siteoriginPremium: { disable_mobile: true } }, schema));
	assert.ok(carriesWrapper({ siteoriginPremium: { disable_mobile: true } }, schema, true));
});

test('Native columns keep the four box sides, explicit zeroes and supported styles', () => {
	const style = {
		id: 'summit',
		class: 'section-alt',
		padding: '8px 1rem 2em',
		margin: '-1em 0 1em 2vw',
		bottom_margin: 0,
		gutter: '4%',
		background: '#3a6b89',
		font_color: '#fff',
		border_color: '#eeccff99',
		border_radius: '4px',
		border_thickness: '1px',
	};
	assert.ok(portableStyle(style, 'row'));
	assert.deepEqual(nativeStyles(style), {
		anchor: 'summit',
		className: 'section-alt',
		style: {
			spacing: {
				padding: { top: '8px', right: '1rem', bottom: '2em', left: '1rem' },
				margin: { top: '-1em', right: '0', bottom: '0', left: '2vw' },
				blockGap: { left: '4%', top: '4%' },
			},
			color: { background: '#3a6b89', text: '#fff' },
			border: { color: '#eeccff99', radius: '4px', width: '1px' },
		},
	});
	for (const position of ['flex-start', 'center', 'flex-end']) {
		assert.equal(inheritedAlignment(alignment(position)), position);
		assert.ok(portableStyle({ vertical_alignment: position }, 'column'));
		assert.ok(portableStyle({ cell_alignment: position }, 'row'));
	}
});

test('A native transform must retain rows and widgets with non-equivalent styling or visibility rules', () => {
	for (const [scope, style] of [
		['row', { row_stretch: 'full' }],
		['row', { collapse_order: 'right-top' }],
		['row', { padding: '1px 2px 3px 4px 5px' }],
		['row', { gutter: 'var(--grid-gap)' }],
		['column', { background: 'var(--wp--preset--color--base)' }],
		['column', { cell_class: 'all-cells' }],
		['column', { mobile_padding: '20px' }],
		['widget', { animation_type: 'pulse' }],
		['widget', { visibility: false }],
		['widget', { audience: 0 }],
		['widget', { background_image_attachment: 543 }],
		['widget', { display_when: { role: 'member' } }],
	])
		assert.equal(portableStyle(style, scope), false, JSON.stringify(style));
	for (const blank of [[], null, undefined, '', {}]) assert.ok(portableStyle(blank, 'widget'));
	assert.ok(
		portableStyle(
			{
				row_stretch: 'full-width-stretch',
				cell_class: 'all-cells',
				collapse_behaviour: 'no_collapse',
			},
			'row',
		),
	);
});
