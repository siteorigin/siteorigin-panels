import { hex, portableStyle, widgetHeading } from './block-styles.ts';
import { imageSource, type Attachments } from './block-media.ts';
import { make, only, type Block } from './block-data.ts';
import { widgetBlocks } from './block-source.ts';
import { editorFilter } from './hooks.ts';
import { blockName, className, config, layoutClass, display } from './config.ts';
import {
	bool,
	detached,
	emptyPage,
	fields,
	newRow,
	rowInsert,
	string,
	widgetInsert,
	write,
	type Data,
	type Widget,
} from './layout.ts';

// Newer Custom HTML blocks migrate attributes.content on mount. Supplying
// that attribute makes every Undo trigger another migration and new edit.
// Older versions still read the markup from their HTML or raw source.
function htmlBlocks(content: string): Block[] | null {
	// Older core/html parsers mark a literal less-than sign in raw text
	// invalid. Keep the widget if escaping it would change its source.
	if (/<(?![a-z!/?])/i.test(content)) return null;
	const schema = wp.blocks.getBlockType('core/html')?.attributes?.content;
	return [
		schema?.source
			? make('core/html', { content })
			: wp.blocks.createBlock('core/html', {}, [], [content]),
	];
}

function encoded(text: string) {
	return display(text).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
}
function safeLink(value: unknown) {
	const url = string(value).trim();
	if (!/^(?:https?:\/\/|mailto:|tel:|\/|#|\?)/i.test(url)) return '';
	// A widget can resolve a shortcode inside a path or query. Leave
	// bracketed query keys (filters[route]=...) and IPv6 hosts alone.
	for (const [, body] of url.matchAll(/\[([^\[\]]+)\](?!=)/g)) {
		const tag = body.split(/\s/, 1)[0].replace(/\/$/, '');
		if (/^[\p{L}_][\p{L}\p{N}_.-]*$/u.test(tag)) return '';
	}
	return url;
}
export function standalone(widget: Widget): Block {
	const page = widgetInsert(
		rowInsert(emptyPage(), 0, newRow()),
		{ row: 0, column: 0, position: 0 },
		widget,
	);
	return make(blockName, { panelsData: detached(write(page)) });
}
function registeredWidget(widget: Widget): Block[] {
	const id = className(widget.info.class);
	const registered =
		window.SiteOriginWidgets?.widgets[id]?.blockName || id.toLowerCase().replace(/[_\\]/g, '-');
	const name = registered.startsWith('sowb/') ? registered : 'sowb/' + registered;
	const schema = wp.blocks.getBlockType(name)?.attributes;
	if (schema?.widgetData?.type !== 'object' || !schema.widgetClass) return [];
	return [
		make(name, {
			widgetClass: id,
			widgetData: detached(widget.instance),
			...(schema.sowVersion ? { sowVersion: 2 } : {}),
		}),
	];
}
function textBlocks(content: string, automatic: boolean): Block[] | null {
	if (!content) return [];
	if (!/<[a-z!/?]/i.test(content))
		return content
			.replace(/\r\n?/g, '\n')
			.split(/\n\s*\n/)
			.map((text) =>
				make('core/paragraph', { content: encoded(text).replace(/\n/g, '<br>') }),
			);
	// Core's HTML importer treats raw newlines inside markup as spaces.
	// Apply WordPress's own paragraph rules first if this widget uses them.
	const reflow = automatic && /[\r\n]|<br\s*\/?>\s*<br\b/i.test(content);
	// Only lift inline text and simple paragraphs. Custom markup, classes and
	// data attributes need the original HTML to remain editable.
	if (
		!/<(?!\/?(?:p|em|strong|b|i|u|s|sub|sup|code|mark|br|a)(?:\s|\/?>))/i.test(content) &&
		!/<p\s|(?:style|class|title|download|target|rel|id|(?:data|aria)-[\w-]+)\s*=/i.test(content)
	) {
		const source = reflow
			? wp.autop.autop(content)
			: /<p>/i.test(content)
				? content
				: '<p>' + content + '</p>';
		const blocks = wp.blocks.rawHandler({ HTML: source }) as Block[];
		if (
			blocks.length &&
			// Earlier HTML importers silently discarded empty paragraphs.
			blocks.length === source.match(/<p>/gi)?.length &&
			blocks.every((item) => item.name === 'core/paragraph' && item.attributes.content)
		)
			return blocks;
	}
	// An HTML block would lose automatic breaks in richer source markup.
	return reflow ? null : htmlBlocks(content);
}

function rawText(data: Data, body: string) {
	if (bool(data.filter)) return false;
	if ('filter' in data && !bool(data.visual)) return true;
	// A visual editor flag alone does not enable paragraphs on the site.
	// Keep existing paragraph markup editable, but don't split an unfiltered
	// string at its literal newlines, including text from before the flag.
	return ('filter' in data || /[\r\n]/.test(body)) && !/^\s*<p>[\s\S]*<\/p>\s*$/i.test(body);
}

// Only widgets whose data has a native mapping can be unwrapped.
// Site-specific fields on those widgets keep the original Layout instead.
const textFields = ['title', 'text', 'filter', 'visual'];
const knownFields = new Map<string, string[]>([
	['WP_Widget_Text', textFields],
	['AMP_Widget_Text', textFields],
	['WP_Widget_Custom_HTML', ['title', 'content']],
	['WP_Widget_Block', ['content']],
	[layoutClass, ['panels_data', 'builder_id']],
	['SiteOrigin_Widget_Editor_Widget', ['text', 'title', 'autop']],
	[
		'SiteOrigin_Widget_Button_Widget',
		['text', 'url', 'new_window', 'download', 'button_icon', 'attributes', 'design'],
	],
	[
		'SiteOrigin_Widget_Headline_Widget',
		['headline', 'sub_headline', 'order', 'divider', 'fittext', 'fittext_compressor'],
	],
	[
		'WP_Widget_Media_Image',
		[
			'title',
			'url',
			'attachment_id',
			'alt',
			'caption',
			'image_title',
			'width',
			'height',
			'size',
			'image_classes',
			'link_type',
			'link_url',
			'link_classes',
			'link_rel',
			'link_target_blank',
		],
	],
	[
		'SiteOrigin_Widget_Image_Widget',
		[
			'image',
			'image_fallback',
			'alt',
			'caption',
			'title',
			'title_position',
			'title_align',
			'link_title',
			'align',
			'url',
			'new_window',
			'rel',
			'bound',
			'full_width',
			'image_shape',
			'size',
			'size_external',
			'size_width',
			'size_height',
			'size_enforce',
			'size_external_width',
			'size_external_height',
			'size_external_enforce',
		],
	],
]);

function extensionData(id: string, widget: Widget) {
	const data = widget.instance;
	const keys = knownFields.get(id);
	// Sidebar emulation regenerates its ID and option name at render time.
	return (
		!only(
			widget.info,
			'class',
			'grid',
			'cell',
			'id',
			'widget_id',
			'widget_index',
			'cell_index',
			'style',
			'label',
			'raw',
			'read_only',
		) ||
		data.acf !== undefined ||
		data.extended_widget_opts !== undefined ||
		data.languages !== undefined ||
		bool(data.pll_lang) ||
		(keys && !only(data, 'so_sidebar_emulator_id', 'option_name', 'pll_lang', ...keys))
	);
}

// Native HTML, paragraph and shortcode blocks store their live text in the
// public copy. Keep historical forms inside a Layout so its renderer can
// run the provider or omit the settings if the provider is unavailable.
function embeddedForm(value: unknown): boolean {
	if (typeof value !== 'string')
		return !!value && typeof value === 'object' && Object.values(value).some(embeddedForm);
	if (!/siteorigin_widget/i.test(value)) return false;
	const source = value.replace(/&(?:amp;){0,2}(?:#0*91|#x0*5b|lbrack|lsqb);|\\u005b/gi, '[');
	return (
		(/\[siteorigin_widget_vc\s/i.test(source) && /\sso_widget_data\s*=/i.test(source)) ||
		(/\[siteorigin_widget(?=\s|\]|&|\\)/i.test(source) &&
			/input\s+type\s*=/i.test(source) &&
			/hidden/i.test(source))
	);
}

/** An empty result keeps the original widget, including the wrapper. A
 * successful mapping can itself contain a single SiteOrigin Layout block. */
export function convertWidget(
	widget: Widget,
	nested?: (data: unknown) => Block[],
	attachments?: Attachments,
): Block[] {
	const id = className(widget.info.class);
	const data = widget.instance;
	// Nested builders are converted one child at a time.
	if (id !== layoutClass && embeddedForm(data)) return [];
	const style = fields(widget.info.style);
	const color = style.heading_color;
	if (color) {
		// A native heading can carry the widget title's color. Body headings,
		// dynamic titles and other widget types still need the original CSS.
		if (
			!hex(color) ||
			!data.title ||
			!['WP_Widget_Text', 'AMP_Widget_Text', 'SiteOrigin_Widget_Editor_Widget'].includes(
				id,
			) ||
			/<h[1-6]\b/i.test(string(data.text)) ||
			!wp.blocks.getBlockType('core/heading')?.attributes?.style
		)
			return [];
	}
	const portable = color ? { ...style, heading_color: undefined } : widget.info.style;
	if (!portableStyle(portable, 'widget') || bool(widget.info.read_only)) return [];
	const filtered = editorFilter<Block[] | null>(
		'convertWidget',
		null,
		id,
		detached(data),
		detached(widget.info),
	);
	if (!filtered.ok) return [];
	const custom = filtered.value;
	if (Array.isArray(custom) && custom.length)
		return custom.every(
			(item) => item?.name && item.attributes && Array.isArray(item.innerBlocks),
		)
			? custom
			: [];
	if (extensionData(id, widget)) return [];
	if (id === layoutClass && nested) {
		try {
			const rows = nested(data.panels_data);
			// A row needing the original renderer also needs the containing
			// Layout Builder's ID, styles and label across the whole document.
			return rows.some((row) => row.name === blockName) ? [] : rows;
		} catch {
			return [];
		}
	}
	if (id === 'WP_Widget_Block') return widgetBlocks(string(data.content));
	if (
		id === 'WP_Widget_Custom_HTML' ||
		id === 'WP_Widget_Text' ||
		id === 'AMP_Widget_Text' ||
		id === 'SiteOrigin_Widget_Editor_Widget'
	) {
		const body = string(id === 'WP_Widget_Custom_HTML' ? data.content : data.text);
		const heading = nativeTitle(data, color);
		if (
			!heading ||
			/<!--\s*\/?wp:|<(?:script|style|form|iframe|object|embed)\b|\[.+?\]/i.test(body)
		)
			return [];
		const bundle = id === 'SiteOrigin_Widget_Editor_Widget';
		const raw =
			id === 'WP_Widget_Custom_HTML' ||
			(bundle ? 'autop' in data && !bool(data.autop) : rawText(data, body));
		const blocks = raw
			? htmlBlocks(body)
			: textBlocks(body, bool(bundle ? data.autop : data.filter));
		return blocks ? [...heading, ...blocks] : [];
	}
	if (id === 'WP_Widget_Media_Image' || id === 'SiteOrigin_Widget_Image_Widget') {
		const core = id === 'WP_Widget_Media_Image';
		const image = nativeImage(data, core, attachments);
		if (!image) return core ? [] : registeredWidget(widget);
		// A Bundle image title is an image attribute unless the widget
		// explicitly displays it. It must never appear as an extra heading.
		const heading = core ? nativeTitle(data) : [];
		return heading ? [...heading, image] : [];
	}
	if (id === 'SiteOrigin_Widget_Button_Widget') {
		const button = nativeButton(data);
		return button ? [button] : registeredWidget(widget);
	}
	if (id === 'SiteOrigin_Widget_Headline_Widget')
		return nativeHeadline(data) ?? registeredWidget(widget);
	return registeredWidget(widget);
}

function nativeTitle(data: Data, color?: unknown) {
	const title = string(data.title);
	if (!title) return [];
	if (title === '0' || /<[^>]+>|\[.+?\]/.test(title)) return;
	const wrapper = widgetHeading(config.settings['title-html']);
	if (!wrapper) return;
	const heading = make('core/heading', {
		...wrapper,
		content: encoded(title),
		...(color ? { style: { color: { text: color } } } : {}),
	});
	if (
		heading.attributes.level !== wrapper.level ||
		(wrapper.className && heading.attributes.className !== wrapper.className) ||
		(color && fields(fields(heading.attributes.style).color).text !== color)
	)
		return;
	return [heading];
}

function nativeButton(data: Data) {
	const design = fields(data.design);
	const attributes = fields(data.attributes);
	const url = safeLink(data.url);
	const text = string(data.text);
	// Icon, script, download and dynamic destination settings need the
	// original renderer, even if the visible button also has plain text.
	if (
		!text ||
		/<[^>]+>|\[.+?\]/.test(text) ||
		!url ||
		bool(data.download) ||
		!only(fields(data.button_icon)) ||
		!only(design, 'button_color', 'text_color') ||
		!only(attributes, 'title', 'rel')
	)
		return;
	const button: Data = { text: encoded(text), url };
	if (attributes.title) button.title = string(attributes.title);
	linkAttributes(button, attributes.rel, data.new_window);
	const color: Data = {};
	if (design.button_color) {
		if (!hex(design.button_color)) return;
		color.background = design.button_color;
	}
	if (design.text_color) {
		if (!hex(design.text_color)) return;
		color.text = design.text_color;
	}
	if (Object.keys(color).length) button.style = { color };
	return make('core/buttons', {}, [make('core/button', button)]);
}
function nativeHeadline(data: Data) {
	const ordinary = ['headline', 'divider', 'sub_headline'];
	if (
		bool(data.fittext) ||
		!only(fields(data.divider)) ||
		(data.order && JSON.stringify(data.order) !== JSON.stringify(ordinary))
	)
		return;
	const result: Block[] = [];
	for (const key of ['headline', 'sub_headline']) {
		const item = fields(data[key]);
		const text = string(item.text);
		if (!text) continue;
		const tag = string(item.tag);
		if (
			!only(item, 'text', 'tag') ||
			/<[^>]+>|\[.+?\]/.test(text) ||
			(tag && !/^h[1-6]$/.test(tag))
		)
			return;
		const level = tag ? Number(tag.slice(1)) : key === 'headline' ? 2 : 3;
		result.push(make('core/heading', { content: encoded(text), level }));
	}
	if (result.length) return result;
}

function linkAttributes(attrs: Data, value: unknown, newTab: unknown) {
	const rel = new Set(string(value).trim().split(/\s+/).filter(Boolean));
	if (bool(newTab)) {
		attrs.linkTarget = '_blank';
		rel.add('noopener');
	}
	if (rel.size) attrs.rel = [...rel].join(' ');
}
function nativeImage(data: Data, core: boolean, attachments?: Attachments) {
	if (!wp.blocks.getBlockType('core/image')) return;
	// A Bundle image uses its attachment first and its external URL only
	// when the attachment is unavailable. Preserve both choices together.
	if (!core && (bool(data.image) || string(data.caption))) return;
	const attached = core && Number(data.attachment_id) > 0;
	const source = attached ? imageSource(data, attachments) : undefined;
	if (attached && !source) return;
	if (core && !attached && (Number(data.width) > 0 || Number(data.height) > 0)) return;
	const url = safeLink(source?.url ?? (core ? data.url : data.image_fallback));
	const title = string(core ? data.image_title : data.title);
	const caption = string(data.caption);
	const size = source?.size ?? string(data.size);
	if (
		!url ||
		/<[^>]+>|\[.+?\]/.test(title + caption) ||
		data.image_classes ||
		(data.size && (!size || size === 'custom_size' || size === 'custom')) ||
		(data.title_position && data.title_position !== 'hidden') ||
		(data.size_external && data.size_external !== 'full') ||
		bool(fields(data.image_shape).enable) ||
		bool(data.full_width) ||
		('bound' in data && !bool(data.bound))
	)
		return;
	const attrs: Data = { url, alt: source?.alt ?? string(data.alt), caption: encoded(caption) };
	if (title) attrs.title = title;
	if (size) attrs.sizeSlug = size;
	if (data.align && data.align !== 'default') {
		if (!['left', 'right', 'center'].includes(string(data.align))) return;
		attrs.align = data.align;
	}
	const image = Number(core ? data.attachment_id : data.image);
	if (Number.isSafeInteger(image) && image > 0) attrs.id = image;
	const mode = core ? string(data.link_type) : '';
	if (!['', 'none', 'file', 'custom'].includes(mode)) return;
	const destination =
		mode === 'file'
			? (source?.full ?? url)
			: mode === 'none'
				? ''
				: core
					? data.link_url
					: data.url;
	if (destination) {
		const link = safeLink(destination);
		if (!link) return;
		attrs.href = link;
		attrs.linkDestination = mode === 'file' ? 'media' : 'custom';
		if (data.link_classes) attrs.linkClass = string(data.link_classes);
		linkAttributes(
			attrs,
			core ? data.link_rel : data.rel,
			core ? data.link_target_blank : data.new_window,
		);
	}
	if (mode === 'none') attrs.linkDestination = 'none';
	const block = make('core/image', attrs);
	if (Object.keys(attrs).some((key) => attrs[key] && block.attributes[key] === undefined)) return;
	return block;
}
