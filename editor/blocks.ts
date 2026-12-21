import { blockName, className, layoutClass } from './config.ts';
import {
	bool,
	createWidget,
	emptyPage,
	fields,
	newRow,
	read,
	rowInsert,
	string,
	weights,
	widgetInsert,
	write,
	type Data,
	type Page,
	type Row,
	type Widget,
} from './layout.ts';

type Block = { name: string; attributes: Data; innerBlocks: Block[]; isValid?: boolean };
const make = (name: string, attributes: Data = {}, children: Block[] = []): Block =>
	wp.blocks.createBlock(name, attributes, children);

function encoded(text: string) {
	return text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
}
function safeLink(value: unknown) {
	const url = string(value).trim();
	return /^(?:https?:\/\/|mailto:|tel:|\/|#|\?)/i.test(url) ? url : '';
}
function box(value: string) {
	const parts = value.trim().split(/\s+/);
	const [top, right = top, bottom = top, left = right] = parts;
	return { top, right, bottom, left };
}

function nativeStyles(source: Data) {
	const data: Data = {};
	const spacing: Data = {};
	const color: Data = {};
	const border: Data = {};
	const valid = /^-?(?:\d+|\d*\.\d+)(?:px|rem|em|vw|vh|%)?$/;
	for (const type of ['margin', 'padding']) {
		const value = string(source[type]);
		if (value && value.split(/\s+/).every((x) => valid.test(x))) spacing[type] = box(value);
	}
	if (valid.test(string(source.bottom_margin)))
		spacing.margin = { ...fields(spacing.margin), bottom: source.bottom_margin };
	if (valid.test(string(source.gutter)))
		spacing.blockGap = { left: source.gutter, top: source.gutter };
	if (/^#[a-f0-9]{3,8}$/i.test(string(source.background))) color.background = source.background;
	if (/^#[a-f0-9]{3,8}$/i.test(string(source.font_color))) color.text = source.font_color;
	if (/^#[a-f0-9]{3,8}$/i.test(string(source.border_color))) border.color = source.border_color;
	if (valid.test(string(source.border_thickness))) border.width = source.border_thickness;
	if (valid.test(string(source.border_radius))) border.radius = source.border_radius;
	const style: Data = {};
	if (Object.keys(spacing).length) style.spacing = spacing;
	if (Object.keys(color).length) style.color = color;
	if (Object.keys(border).length) style.border = border;
	if (Object.keys(style).length) data.style = style;
	if (source.id) data.anchor = string(source.id);
	if (source.class) data.className = string(source.class);
	return data;
}

// Styles belonging to extensions can determine who sees a widget. Preserve
// the original layout for these rows rather than silently removing the rule.
const portable = new Set([
	'class',
	'cell_class',
	'id',
	'background',
	'bottom_margin',
	'margin',
	'padding',
	'gutter',
	'font_color',
	'border_thickness',
	'border_radius',
	'border_color',
	'cell_alignment',
	'vertical_alignment',
	'row_stretch',
	'collapse_behaviour',
	'collapse_order',
	'background_image_opacity',
	'background_image_size',
]);
function portableStyle(value: unknown) {
	return Object.entries(fields(value)).every(([key, v]) => portable.has(key) || !v);
}
function standalone(widget: Widget): Block {
	const page = widgetInsert(
		rowInsert(emptyPage(), 0, newRow()),
		{ row: 0, column: 0, position: 0 },
		widget,
	);
	return make(blockName, { panelsData: write(page) });
}
function textBlocks(content: string): Block[] {
	if (!content) return [];
	if (!/[<>]/.test(content))
		return content
			.split(/\n\s*\n/)
			.map((text) =>
				make('core/paragraph', { content: encoded(text).replace(/\n/g, '<br>') }),
			);
	if (
		/^\s*(?:<p(?:\s[^>]*)?>[\s\S]*?<\/p>\s*)+$/i.test(content) &&
		!/<(?:script|style|form|iframe|object|embed|svg|audio|video)\b/i.test(content)
	) {
		const blocks = wp.blocks.rawHandler({ HTML: content }) as Block[];
		if (blocks.length && blocks.every((item) => item.name === 'core/paragraph')) return blocks;
	}
	return [make('core/html', { content })];
}

function convertWidget(widget: Widget, depth: number): Block[] {
	const id = className(widget.info.class);
	const data = widget.instance;
	const title = string(data.title);
	const heading = title ? [make('core/heading', { level: 3, content: encoded(title) })] : [];
	if (!portableStyle(widget.info.style) || bool(widget.info.read_only))
		return [standalone(widget)];
	const custom = wp.hooks?.applyFilters(
		'siteorigin.panels.convertWidget',
		null,
		id,
		data,
		widget.info,
	);
	if (Array.isArray(custom) && custom.length) return custom;
	if (id === layoutClass && depth < 10) {
		try {
			return convertRows(read(data.panels_data), depth + 1);
		} catch {
			return [standalone(widget)];
		}
	}
	if (id === 'WP_Widget_Block') {
		const result = wp.blocks.parse(string(data.content)) as Block[];
		if (result.length && result.every((b) => b.isValid !== false)) return result;
	}
	if (
		id === 'WP_Widget_Custom_HTML' ||
		id === 'WP_Widget_Text' ||
		id === 'SiteOrigin_Widget_Editor_Widget'
	) {
		const body = string(id === 'WP_Widget_Custom_HTML' ? data.content : data.text);
		if (/<(?:script|style|form|iframe|object|embed)\b|\[.+?\]/i.test(body))
			return [standalone(widget)];
		return [
			...heading,
			...(id === 'WP_Widget_Custom_HTML'
				? [make('core/html', { content: body })]
				: textBlocks(body)),
		];
	}
	if (id === 'WP_Widget_Media_Image' || id === 'SiteOrigin_Widget_Image_Widget') {
		const core = id === 'WP_Widget_Media_Image';
		const url = safeLink(core ? data.url : data.image_fallback);
		if (url) {
			const attrs: Data = {
				url,
				alt: string(data.alt),
				caption: encoded(string(data.caption)),
			};
			const link = safeLink(core ? data.link_url : data.url);
			if (link) {
				attrs.href = link;
				attrs.linkDestination = 'custom';
			}
			const image = Number(core ? data.attachment_id : data.image);
			if (Number.isInteger(image) && image > 0) attrs.id = image;
			return [...heading, make('core/image', attrs)];
		}
	}
	if (
		id === 'SiteOrigin_Widget_Button_Widget' &&
		(!data.url || safeLink(data.url)) &&
		!data.download
	) {
		const button: Data = { text: encoded(string(data.text)), url: safeLink(data.url) };
		if (bool(data.new_window)) {
			button.linkTarget = '_blank';
			button.rel = 'noopener';
		}
		const design = fields(data.design);
		const color: Data = {};
		if (/^#[a-f0-9]{3,8}$/i.test(string(design.button_color)))
			color.background = design.button_color;
		if (/^#[a-f0-9]{3,8}$/i.test(string(design.text_color))) color.text = design.text_color;
		if (Object.keys(color).length) button.style = { color };
		return [make('core/buttons', {}, [make('core/button', button)])];
	}
	if (id === 'SiteOrigin_Widget_Headline_Widget') {
		const result: Block[] = [];
		for (const key of ['headline', 'sub_headline']) {
			const record = fields(data[key]);
			const content = encoded(string(record.text));
			if (!content) continue;
			const tag = string(record.tag);
			const level = /^h[1-6]$/.test(tag) ? Number(tag.slice(1)) : key === 'headline' ? 2 : 3;
			result.push(make('core/heading', { content, level }));
		}
		if (result.length) return result;
	}
	const registered =
		window.SiteOriginWidgets?.widgets[id]?.blockName || id.toLowerCase().replace(/[_\\]/g, '-');
	const name = registered.startsWith('sowb/') ? registered : 'sowb/' + registered;
	if (wp.blocks.getBlockType(name)) return [make(name, { widgetClass: id, widgetData: data })];
	return [standalone(widget)];
}
function convertRows(page: Page, depth: number): Block[] {
	return page.rows.map((row) => {
		if (
			!row.columns.length ||
			!portableStyle(row.fields.style) ||
			row.columns.some((column) => !portableStyle(column.fields.style))
		)
			return make(blockName, { panelsData: write({ ...page, rows: [row] }) });
		const sizes = weights(row);
		const columns = row.columns.map((column, i) => {
			const children = column.widgets.flatMap((widget) => {
				const inner = convertWidget(widget, depth);
				const attrs = nativeStyles(fields(widget.info.style));
				return Object.keys(attrs).length && inner.length
					? [make('core/group', attrs, inner)]
					: inner;
			});
			const attrs = nativeStyles(fields(column.fields.style));
			if (row.columns.length > 1) attrs.width = Math.round(sizes[i] * 10000) / 100 + '%';
			return make('core/column', attrs, children);
		});
		const style = fields(row.fields.style);
		const attrs = nativeStyles(style);
		if (row.fields.label) attrs.metadata = { name: row.fields.label };
		if (style.row_stretch === 'full-width-stretch') attrs.align = 'full';
		if (style.collapse_behaviour === 'no_collapse') attrs.isStackedOnMobile = false;
		const alignment = ({ 'flex-start': 'top', center: 'center', 'flex-end': 'bottom' } as Data)[
			string(style.cell_alignment)
		];
		if (alignment) attrs.verticalAlignment = alignment;
		return make('core/columns', attrs, columns);
	});
}

export function asGroup(page: Page, attributes: Data = {}): Block {
	const wrapper: Data = {};
	for (const key of ['anchor', 'className', 'align', 'metadata', 'lock'])
		if (attributes[key] !== undefined) wrapper[key] = attributes[key];
	return make('core/group', wrapper, convertRows(page, 0));
}

function fromBlock(block: Block): Widget {
	if (
		block.name.startsWith('sowb/') &&
		block.attributes.widgetClass &&
		block.attributes.widgetData
	)
		return createWidget(
			string(block.attributes.widgetClass),
			fields(block.attributes.widgetData),
		);
	// Preserve all serialized core attributes, including bindings, in the
	// standard block widget instead of guessing how to rebuild them.
	return createWidget('WP_Widget_Block', { content: wp.blocks.serialize([block]) });
}
function fromColumns(block: Block): Row {
	const widths = block.innerBlocks.map((child) => {
		const width = string(child.attributes.width);
		return /^\d+(?:\.\d+)?%$/.test(width) ? Number.parseFloat(width) / 100 : 0;
	});
	const unset = widths.filter((n) => n === 0).length;
	const fallback = Math.max(0.01, 1 - widths.reduce((total, x) => total + x, 0)) / (unset || 1);
	const row = newRow(widths.map((width) => width || fallback));
	return {
		...row,
		columns: row.columns.map((item, i) => ({
			...item,
			widgets: block.innerBlocks[i].innerBlocks.map(fromBlock),
		})),
	};
}
export function fromBlocks(blocks: Block[]): Block {
	const page = emptyPage();
	for (const block of blocks) {
		const simpleColumns =
			block.name === 'core/columns' &&
			block.innerBlocks.length > 0 &&
			block.innerBlocks.length <= 32 &&
			block.innerBlocks.every(
				(c) =>
					c.name === 'core/column' &&
					!c.attributes.style &&
					!c.attributes.className &&
					!c.attributes.anchor,
			) &&
			!block.attributes.style &&
			!block.attributes.className &&
			!block.attributes.anchor;
		if (simpleColumns) page.rows.push(fromColumns(block));
		else {
			const row = newRow();
			row.columns[0].widgets.push(fromBlock(block));
			page.rows.push(row);
		}
	}
	return make(blockName, { panelsData: write(page) });
}

export const transforms = {
	to: [
		{
			type: 'block',
			blocks: ['core/group'],
			isMatch: (attributes: Data) => {
				try {
					return !!read(attributes.panelsData).rows.length;
				} catch {
					return false;
				}
			},
			transform: (attributes: Data) => asGroup(read(attributes.panelsData), attributes),
		},
	],
	from: [
		'core/columns',
		'core/group',
		'core/paragraph',
		'core/heading',
		'core/image',
		'core/html',
		'core/buttons',
		'core/list',
		'core/quote',
		'core/cover',
	].map((name) => ({
		type: 'block',
		blocks: [name],
		transform: (attributes: Data, innerBlocks: Block[] = []) =>
			fromBlocks([make(name, attributes, innerBlocks)]),
	})),
};
