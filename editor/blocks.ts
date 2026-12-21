import { permissions } from './supports.ts';
import { blockName, className, layoutClass, config } from './config.ts';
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

type Block = {
	name: string;
	attributes: Data;
	innerBlocks: Block[];
	innerContent?: Array<string | null>;
	isValid?: boolean;
};
const make = (name: string, attributes: Data = {}, children: Block[] = []): Block =>
	wp.blocks.createBlock(name, attributes, children);

// Newer WordPress versions hold Custom HTML in innerContent. Older ones use
// attributes.content and ignore the fourth argument. Supply the same source
// to both to avoid a valid but empty block after serialization.
function htmlBlock(content: string): Block {
	return wp.blocks.createBlock('core/html', { content }, [], [content]);
}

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
	const style = fields(value);
	if (style.collapse_order === 'right-top' || style.row_stretch === 'full') return false;
	return Object.entries(style).every(([key, v]) => portable.has(key) || !v);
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
	// Only lift inline text and simple paragraphs. Custom markup, classes and
	// data attributes need the original HTML to remain editable.
	if (
		!/<(?!\/?(?:p|em|strong|b|i|u|s|sub|sup|code|mark|br|a)(?:\s|\/?>))/i.test(content) &&
		!/<p\s|(?:style|class|data-[\w-]+)\s*=/i.test(content)
	) {
		const source = /<p>/i.test(content) ? content : '<p>' + content + '</p>';
		const blocks = wp.blocks.rawHandler({ HTML: source }) as Block[];
		if (
			blocks.length &&
			blocks.every((item) => item.name === 'core/paragraph' && item.attributes.content)
		)
			return blocks;
	}
	return [htmlBlock(content)];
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
	// Extension fields belong to the original widget. Lifting only the title
	// and body could remove a visibility or language restriction.
	if (data.acf !== undefined || data.extended_widget_opts !== undefined || bool(data.pll_lang))
		return [standalone(widget)];
	// These two fields identify a synthetic sidebar instance. They are
	// regenerated by the renderer and carry no authored content.
	const coreFields = (...keys: string[]) =>
		only(data, 'so_sidebar_emulator_id', 'option_name', 'pll_lang', ...keys);
	if (
		((id === 'WP_Widget_Text' || id === 'AMP_Widget_Text') &&
			!coreFields('title', 'text', 'filter', 'visual')) ||
		(id === 'WP_Widget_Custom_HTML' && !coreFields('title', 'content')) ||
		(id === 'WP_Widget_Block' && !coreFields('content'))
	)
		return [standalone(widget)];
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
		id === 'AMP_Widget_Text' ||
		id === 'SiteOrigin_Widget_Editor_Widget'
	) {
		const body = string(id === 'WP_Widget_Custom_HTML' ? data.content : data.text);
		if (/<!--\s*\/?wp:|<(?:script|style|form|iframe|object|embed)\b|\[.+?\]/i.test(body))
			return [standalone(widget)];
		return [
			...heading,
			...(id === 'WP_Widget_Custom_HTML' ? [htmlBlock(body)] : textBlocks(body)),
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
	if (wp.blocks.getBlockType(name))
		return [make(name, { widgetClass: id, widgetData: data, sowVersion: 2 })];
	return [standalone(widget)];
}
function alignment(value: unknown) {
	if (value === 'flex-start') return 'top';
	if (value === 'flex-end') return 'bottom';
	return value === 'center' ? 'center' : undefined;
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
		const style = fields(row.fields.style);
		const columns = row.columns.map((column, i) => {
			const children = column.widgets.flatMap((widget) => {
				const inner = convertWidget(widget, depth);
				if (inner.length === 1 && inner[0].name === blockName) return inner;
				const attrs = nativeStyles(fields(widget.info.style));
				if (widget.info.label) attrs.metadata = { name: widget.info.label };
				return Object.keys(attrs).length && inner.length
					? [make('core/group', attrs, inner)]
					: inner;
			});
			const cell = fields(column.fields.style);
			const attrs = nativeStyles(cell);
			if (!attrs.className && style.cell_class) attrs.className = style.cell_class;
			const align = alignment(cell.vertical_alignment);
			if (align) attrs.verticalAlignment = align;
			if (row.columns.length > 1) attrs.width = Math.round(sizes[i] * 10000) / 100 + '%';
			return make('core/column', attrs, children);
		});
		const attrs = nativeStyles(style);
		if (row.fields.label) attrs.metadata = { name: row.fields.label };
		if (style.row_stretch === 'full-width-stretch') attrs.align = 'full';
		if (style.collapse_behaviour === 'no_collapse') attrs.isStackedOnMobile = false;
		const align = alignment(style.cell_alignment);
		if (align) attrs.verticalAlignment = align;
		return make('core/columns', attrs, columns);
	});
}

export function asGroup(page: Page, attributes: Data = {}): Block {
	const wrapper: Data = {};
	for (const key of ['anchor', 'className', 'align', 'metadata', 'lock'])
		if (attributes[key] !== undefined) wrapper[key] = attributes[key];
	return make('core/group', wrapper, convertRows(page, 0));
}

function only(source: Data, ...known: string[]) {
	return Object.entries(source).every(
		([key, value]) => value === undefined || known.includes(key),
	);
}

function fromBlock(block: Block): Widget {
	const attrs = block.attributes;
	if (
		block.name.startsWith('sowb/') &&
		attrs.widgetClass &&
		attrs.widgetData &&
		only(
			attrs,
			'widgetClass',
			'widgetData',
			'sowVersion',
			'fallback',
			'widgetMarkup',
			'widgetIcons',
		)
	)
		return createWidget(string(attrs.widgetClass), fields(attrs.widgetData));
	if (
		block.name === blockName &&
		attrs.panelsData &&
		only(attrs, 'panelsData', 'contentPreview', 'soFallback')
	) {
		try {
			const page = read(attrs.panelsData);
			// A non-native widget isolated during conversion still belongs to
			// its original column. Avoid adding an unnecessary nested editor.
			const row = page.rows[0];
			const column = row?.columns[0];
			if (
				page.rows.length === 1 &&
				row.columns.length === 1 &&
				column.widgets.length === 1 &&
				only(row.fields, 'cells', 'style') &&
				only(fields(row.fields.style)) &&
				only(column.fields, 'weight', 'grid', 'index', 'style') &&
				only(fields(column.fields.style)) &&
				only(page.extra)
			)
				return column.widgets[0];
			return createWidget(layoutClass, { panels_data: attrs.panelsData });
		} catch {
			/* Keep unrecognized block data intact below. */
		}
	}
	// Preserve all serialized core attributes, including bindings, in the
	// standard block widget instead of guessing how to rebuild them.
	return createWidget('WP_Widget_Block', { content: wp.blocks.serialize([block]) });
}

function inheritedAlignment(value: unknown) {
	if (value === 'top') return 'flex-start';
	if (value === 'bottom') return 'flex-end';
	return value === 'center' ? 'center' : undefined;
}

function fromColumns(block: Block): Row | undefined {
	const attrs = block.attributes;
	if (block.name !== 'core/columns' || !block.innerBlocks.length || block.innerBlocks.length > 32)
		return;
	if (
		!only(
			attrs,
			'metadata',
			'isStackedOnMobile',
			'verticalAlignment',
			'className',
			'anchor',
			'align',
		) ||
		!only(fields(attrs.metadata), 'name') ||
		(attrs.align !== undefined && attrs.align !== 'full') ||
		(attrs.verticalAlignment && !inheritedAlignment(attrs.verticalAlignment))
	)
		return;
	const widths: number[] = [];
	for (const child of block.innerBlocks) {
		const cell = child.attributes;
		if (
			child.name !== 'core/column' ||
			!only(cell, 'width', 'verticalAlignment', 'className', 'anchor') ||
			(cell.verticalAlignment && !inheritedAlignment(cell.verticalAlignment))
		)
			return;
		const width = string(cell.width);
		if (!width) {
			widths.push(0);
			continue;
		}
		if (!/^\d+(?:\.\d+)?%$/.test(width) || !(Number.parseFloat(width) > 0)) return;
		widths.push(Number.parseFloat(width) / 100);
	}
	const unset = widths.filter((n) => n === 0).length;
	const remaining = 1 - widths.reduce((total, x) => total + x, 0);
	// Pixel widths or intentionally unallocated space have no equivalent in
	// the proportional Page Builder grid. Keep the whole block in that case.
	if (unset ? remaining <= 0 : Math.abs(remaining) > 0.001) return;
	const row = newRow(widths.map((width) => width || remaining / unset));
	const style: Data = {};
	if (attrs.anchor) style.id = attrs.anchor;
	if (attrs.className) style.class = attrs.className;
	if (attrs.align === 'full') style.row_stretch = 'full-width-stretch';
	if (attrs.isStackedOnMobile === false) style.collapse_behaviour = 'no_collapse';
	if (attrs.verticalAlignment) style.cell_alignment = inheritedAlignment(attrs.verticalAlignment);
	const label = string(fields(attrs.metadata).name);
	return {
		...row,
		fields: { ...(label ? { label } : {}), style },
		columns: row.columns.map((item, i) => {
			const child = block.innerBlocks[i];
			const cell = child.attributes;
			const style: Data = {};
			if (cell.anchor) style.id = cell.anchor;
			if (cell.className) style.class = cell.className;
			if (cell.verticalAlignment)
				style.vertical_alignment = inheritedAlignment(cell.verticalAlignment);
			return {
				...item,
				fields: { ...item.fields, style },
				widgets: child.innerBlocks.map(fromBlock),
			};
		}),
	};
}

export function fromBlocks(blocks: Block[]): Block {
	const page = emptyPage();
	const wrapper: Data = {};
	const group = blocks.length === 1 && blocks[0].name === 'core/group' ? blocks[0] : undefined;
	if (
		group &&
		group.innerBlocks.length &&
		(!group.attributes.tagName || group.attributes.tagName === 'div') &&
		only(group.attributes, 'tagName', 'anchor', 'className', 'align', 'metadata', 'lock') &&
		group.innerBlocks.every((block) => block.name === 'core/columns')
	) {
		blocks = group.innerBlocks;
		for (const key of ['anchor', 'className', 'align', 'metadata', 'lock']) {
			if (group.attributes[key] !== undefined) wrapper[key] = group.attributes[key];
		}
	}
	for (const block of blocks) {
		const columns = fromColumns(block);
		if (columns) page.rows.push(columns);
		else {
			const row = newRow();
			row.columns[0].widgets.push(fromBlock(block));
			page.rows.push(row);
		}
	}
	return make(blockName, { ...wrapper, panelsData: write(page) });
}

export const transforms = {
	to: [
		{
			type: 'block',
			blocks: ['core/group'],
			isMatch: (attributes: Data) => {
				try {
					return (
						permissions(config.builderSupports).revertToEditor &&
						!!read(attributes.panelsData).rows.length
					);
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
		// WordPress supplies the complete block to this callback, including
		// static HTML, which is absent from the two-argument transform.
		__experimentalConvert: (block: Block) => fromBlocks([block]),
		transform: (attributes: Data, innerBlocks: Block[] = []) =>
			fromBlocks([make(name, attributes, innerBlocks)]),
	})),
};
