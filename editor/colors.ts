// Keep the text field authoritative. A native color input only accepts
// opaque six-digit RGB. Never infer new channels from theme variables.
export type RGB = { hex: string; channels: string; alpha: number };

function channel(part: string, limit: number) {
	if (!/^(?:\d+(?:\.\d+)?|\.\d+)%?$/.test(part)) return NaN;
	return part.endsWith('%') ? (Number(part.slice(0, -1)) * limit) / 100 : Number(part);
}

export function readColor(raw: string): RGB | undefined {
	const value = raw.trim();
	if (value.toLowerCase() === 'transparent')
		return { hex: '#000000', channels: '0,0,0', alpha: 0 };
	if (/^#(?:[\da-f]{3,4}|[\da-f]{6}|[\da-f]{8})$/i.test(value)) {
		const bytes = value.length < 6 ? value.slice(1).replace(/./g, '$&$&') : value.slice(1);
		return {
			hex: '#' + bytes.slice(0, 6).toLowerCase(),
			channels: [0, 2, 4].map((i) => parseInt(bytes.slice(i, i + 2), 16)).join(','),
			alpha: bytes.length === 8 ? parseInt(bytes.slice(6), 16) / 255 : 1,
		};
	}
	const text = /^rgba?\(([^()]{1,128})\)$/i.exec(value)?.[1].trim();
	if (!text) return;
	const comma = text.includes(',');
	const parts = comma ? text.split(',').map((token) => token.trim()) : text.split(/\s*\/\s*/);
	const components = comma ? parts.slice(0, 3) : parts[0].split(/\s+/);
	if (components.length !== 3 || parts.length > (comma ? 4 : 2)) return;
	if (components.some((item) => item.endsWith('%') !== components[0].endsWith('%'))) return;
	const rgb = components.map((token) => channel(token, 255));
	const alpha = channel(parts[comma ? 3 : 1] ?? '1', 1);
	if (rgb.some((n) => !Number.isFinite(n) || n > 255) || !Number.isFinite(alpha) || alpha > 1)
		return;
	return {
		hex: '#' + rgb.map((n) => Math.round(n).toString(16).padStart(2, '0')).join(''),
		channels: components.join(','),
		alpha,
	};
}

export function rgba(color: RGB, alpha: number) {
	// The PHP color validator accepts decimals only. Avoid scientific notation
	// when the original input contains a very small fractional opacity.
	const opacity = alpha > 0 && alpha < 0.000001 ? alpha.toFixed(20).replace(/\.?0+$/, '') : alpha;
	return 'rgba(' + color.channels + ',' + opacity + ')';
}

/** PB 2 also stores a shadow as an opaque hex color and a separate percent. */
export function shadowAlpha(name: string, color: string, style: Record<string, unknown>) {
	if (!/^box_shadow(?:_hover)?_color$/.test(name) || !/^#(?:[\da-f]{3}|[\da-f]{6})$/i.test(color))
		return;
	const key = name.slice(0, -5) + 'opacity';
	const value = style[key];
	if (
		typeof value !== 'number' &&
		(typeof value !== 'string' ||
			!/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:e[+-]?\d+)?$/i.test(value.trim()))
	)
		return;
	const percent = Number(value);
	if (Number.isFinite(percent)) return { key, percent: Math.max(0, Math.min(100, percent)) };
}
