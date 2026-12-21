import { fields, record, string, type Data } from './layout.ts';

const length = /^-?(?:\d+|\d*\.\d+)(?:px|rem|em|vw|vh|%)?$/;
export function hex(value: unknown) {
	return /^#(?:[a-f0-9]{3,4}|[a-f0-9]{6}|[a-f0-9]{8})$/i.test(string(value));
}

// Match the renderer's default when a theme omits the placeholder.
// A heading block can preserve the level and classes of a simple wrapper.
// Additional markup, attributes or text belong to the original widget.
export function widgetHeading(value: unknown) {
	const markup = string(value);
	if (!markup.includes('{{title}}')) return { level: 3, className: 'widget-title' };
	const heading =
		/^\s*<h([1-6])(?:\s+class\s*=\s*(["'])([\w\s-]*)\2)?\s*>\s*\{\{title\}\}\s*<\/h\1\s*>\s*$/i.exec(
			markup,
		);
	if (!heading) return;
	const className = heading[3]?.trim().replace(/\s+/g, ' ');
	return { level: Number(heading[1]), ...(className ? { className } : {}) };
}

function sides(value: unknown) {
	const parts = string(value).trim().split(/\s+/);
	if (parts.length > 4 || !parts.every((part) => length.test(part))) return;
	const [top, right = top, bottom = top, left = right] = parts;
	return { top, right, bottom, left };
}

export function alignment(value: unknown) {
	if (value === 'flex-start') return 'top';
	if (value === 'flex-end') return 'bottom';
	return value === 'center' ? 'center' : undefined;
}

export function inheritedAlignment(value: unknown) {
	if (value === 'top') return 'flex-start';
	if (value === 'bottom') return 'flex-end';
	return value === 'center' ? 'center' : undefined;
}

/** A value outside the portable subset stays editable in its layout.
 * Unknown zero and false values can carry explicit visibility settings. */
export function portableStyle(value: unknown, kind: 'row' | 'column' | 'widget') {
	if (value == null || value === '' || (Array.isArray(value) && !value.length)) return true;
	if (!record(value)) return false;
	return Object.entries(value).every(([key, raw]) => {
		if (raw == null || raw === '') return true;
		switch (key) {
			case 'class':
			case 'id':
				return typeof raw === 'string';
			case 'padding':
			case 'margin':
				return !!sides(raw);
			case 'gutter':
				return kind === 'row' && length.test(string(raw));
			case 'bottom_margin':
			case 'border_thickness':
			case 'border_radius':
				return length.test(string(raw));
			case 'background':
			case 'font_color':
			case 'border_color':
				return hex(raw);
			case 'cell_class':
				return kind === 'row' && typeof raw === 'string';
			case 'vertical_alignment':
				return kind === 'column' && (raw === 'auto' || !!alignment(raw));
			case 'cell_alignment':
				return kind === 'row' && (raw === 'stretch' || !!alignment(raw));
			case 'collapse_order':
				return kind === 'row' && raw === 'left-top';
			case 'collapse_behaviour':
				return kind === 'row' && raw === 'no_collapse';
			case 'row_stretch':
				return kind === 'row' && raw === 'full-width-stretch';
			case 'background_image_size':
			case 'background_image_opacity':
				// The image itself requires the original renderer. These defaults
				// can also be present without an image and then have no effect.
				return true;
			default:
				return false;
		}
	});
}

export function nativeStyles(source: Data) {
	const data: Data = {};
	const spacing: Data = {};
	const color: Data = {};
	const border: Data = {};
	for (const type of ['margin', 'padding']) {
		const value = sides(source[type]);
		if (value) spacing[type] = value;
	}
	if (length.test(string(source.bottom_margin)))
		spacing.margin = { ...fields(spacing.margin), bottom: string(source.bottom_margin) };
	if (length.test(string(source.gutter)))
		spacing.blockGap = { left: string(source.gutter), top: string(source.gutter) };
	if (hex(source.background)) color.background = source.background;
	if (hex(source.font_color)) color.text = source.font_color;
	if (hex(source.border_color)) border.color = source.border_color;
	if (length.test(string(source.border_thickness)))
		border.width = string(source.border_thickness);
	if (length.test(string(source.border_radius))) border.radius = string(source.border_radius);
	const style: Data = {};
	if (Object.keys(spacing).length) style.spacing = spacing;
	if (Object.keys(color).length) style.color = color;
	if (Object.keys(border).length) style.border = border;
	if (Object.keys(style).length) data.style = style;
	if (source.id) data.anchor = string(source.id);
	if (source.class) data.className = string(source.class);
	return data;
}
