/**
 * WPML reads a static file at the plugin root. Keep repeaters and nested
 * Page Builder field paths in one schema instead of hand-editing XML.
 */
import { readFileSync, writeFileSync } from 'node:fs';
const config = new URL('../wpml-config.xml', import.meta.url);
const text = (value) =>
	String(value).replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('"', '&quot;');
const lines = ['<?xml version="1.0" encoding="UTF-8"?>', '<wpml-config>'];
const output = (depth, tag) => lines.push('  '.repeat(depth) + tag);
const leafNames = {
	'': 'title subtitle sub_title text alt url caption content description link_url button_url button_text destination_url name location information more_url more_text image_title image_alt',
	attributes: 'title',
	button: 'text url destination_url attributes.title',
	settings: 'default_subject subject_prefix success_message submit_text',
	'fields.*': 'label description required.missing_message placeholder',
	'panels.*': 'title content_text content_layout',
	'items.*': 'title content_text content_layout url',
	'tabs.*': 'title content_text content_layout url',
	'features.*': 'title text icon_title more_text more_url',
	'frames.*': 'content url background.alt background.title button.text button.url',
	'images.*': 'title alt url caption',
	'columns.*': 'title subtitle image_title image_alt per button_text url features.*.text',
	'networks.*': 'url icon_title',
	'testimonials.*': 'title text url name location',
	headline: 'text destination_url',
	sub_headline: 'text destination_url',
	'cta.*':
		'title sub_title button>text button>destination_url attributes>title button.text button.destination_url attributes.title',
	'taxonomy.*': 'label',
	'buttons.*': 'widget.text widget.url widget.attributes.title',
};
const attributes = new Map();
function addPath(path) {
	let fields = attributes;
	for (const segment of path.filter(Boolean)) {
		if (!fields.has(segment)) fields.set(segment, new Map());
		fields = fields.get(segment);
	}
}
for (const [prefix, leaves] of Object.entries(leafNames)) {
	for (const name of leaves.split(' ')) {
		const tail = [...prefix.split('.'), ...name.split('.')];
		addPath(['panelsData', 'widgets', '*', ...tail]);
		if (!prefix || ['attributes', 'button', 'headline', 'sub_headline'].includes(prefix)) {
			for (const sub of ['panels_data', 'frames.*.content_layout.panels_data']) {
				addPath(['panelsData', 'widgets', '*', ...sub.split('.'), 'widgets', '*', ...tail]);
			}
		}
	}
}
function keys(map, level) {
	for (const [name, children] of map) {
		const start = '<key name="' + text(name) + '"';
		if (!children.size) output(level, start + ' />');
		else {
			output(level, start + '>');
			keys(children, level + 1);
			output(level, '</key>');
		}
	}
}
output(1, '<built-with-page-builder>/\\[siteorigin_widget\\b[^\\]]*\\]/</built-with-page-builder>');
output(1, '<gutenberg-blocks>');
output(
	2,
	'<gutenberg-block type="siteorigin-panels/layout-block" translate="1" label="SiteOrigin Layout">',
);
keys(attributes, 3);
output(2, '</gutenberg-block>');
output(1, '</gutenberg-blocks>');

const simple =
	'Archives Calendar Categories Media_Gallery Meta Pages Recent_Comments Recent_Posts Search Tag_Cloud'.split(
		' ',
	);
const fields = new Map(simple.map((id) => ['WP_Widget_' + id, 'title']));
for (const [id, names] of Object.entries({
	WP_Nav_Menu_Widget: 'title',
	WP_Widget_Media_Image: 'title caption alt link_url',
	WP_Widget_Media_Audio: 'title url',
	WP_Widget_Media_Video: 'title url',
	WP_Widget_RSS: 'title url',
	WP_Widget_Block: 'content',
	WP_Widget_Text: 'title text',
	WP_Widget_Custom_HTML: 'title content',
	SiteOrigin_Panels_Widgets_PostLoop: 'title',
	SiteOrigin_Panels_Widgets_Image: 'title alt url',
	SiteOrigin_Panels_Widgets_Gallery: 'title',
	SiteOrigin_Panels_Widgets_Video: 'title url',
	SiteOrigin_Panels_Widgets_EmbeddedVideo: 'title url',
	SiteOrigin_Panels_Widget_Animated_Image: 'image',
	SiteOrigin_Panels_Widget_Button: 'text url',
	SiteOrigin_Panels_Widget_Call_To_Action: 'title subtitle button_text button_url',
	SiteOrigin_Panels_Widget_List: 'title text',
	SiteOrigin_Panels_Widget_Price_Box:
		'title price per information features button_text button_url',
	SiteOrigin_Panels_Widget_Testimonial: 'name location text url',
	SiteOrigin_Widget_Button_Grid_Widget: 'widget>text widget>url widget>attributes>title',
}))
	fields.set(id, names);
function title(id) {
	return id
		.replace(/^(?:WP_(?:Widget_)?|SiteOrigin_(?:Panels_)?Widgets?_)/, '')
		.replace(/_Widget$/, '')
		.replaceAll('_', ' ')
		.replace(/(^| )[a-z]/g, (match) => match.toUpperCase());
}
output(1, '<siteorigin-widgets>');
for (const [id, names] of [...fields].sort(([a], [b]) => (a < b ? -1 : a > b ? 1 : 0))) {
	output(2, '<widget name="' + text(id) + '">');
	const repeated = id === 'SiteOrigin_Widget_Button_Grid_Widget';
	output(3, repeated ? '<fields-in-item items_of="buttons">' : '<fields>');
	for (const name of names.split(' ')) {
		const key = name.split('>').at(-1);
		const mode = /(?:url|^image)$/.test(key)
			? 'LINK'
			: ['content', 'features', 'text'].includes(key) && !id.includes('Button')
				? 'AREA'
				: '';
		const label = title(id) + ' / ' + title(key);
		output(
			4,
			'<field type="' +
				text(label) +
				'"' +
				(mode ? ' editor_type="' + mode + '"' : '') +
				'>' +
				text(name) +
				'</field>',
		);
	}
	output(3, repeated ? '</fields-in-item>' : '</fields>');
	output(2, '</widget>');
}
output(1, '</siteorigin-widgets>');
output(1, '<custom-fields>');
for (const name of [
	'panels_data',
	'_so_panels_maps',
	'_so_layout_revision',
	'_so_before_conversion',
	'_so_before_rollback',
	'_so_panels_import_source',
	'_so_archived_layout',
]) {
	output(2, '<custom-field action="ignore">' + name + '</custom-field>');
}
output(1, '</custom-fields>');
output(0, '</wpml-config>');
const expected = lines.join('\n') + '\n';
if (process.argv.includes('--check')) {
	if (readFileSync(config, 'utf8') !== expected)
		throw Error('Run npm run translations to refresh the WPML configuration.');
} else writeFileSync(config, expected);
