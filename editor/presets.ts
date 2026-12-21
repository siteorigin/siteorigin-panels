import {
	detached,
	fields,
	newRow,
	normalize,
	record,
	string,
	type Data,
	type Row,
} from './layout.ts';

function sizes(items: unknown, count: number) {
	if (!Array.isArray(items) || items.length !== count || count < 1 || count > 32) return;
	const input = items.map((item) => {
		const raw = record(item) ? item.weight : item;
		return typeof raw === 'number' || typeof raw === 'string' ? Number(raw) : NaN;
	});
	if (input.some((item) => !Number.isFinite(item) || item <= 0)) return;
	if (!Number.isFinite(input.reduce((sum, item) => sum + item, 0))) return;
	return normalize(input);
}

export type CountLimits = { min: number; max: number; step: number; disabled: boolean };

/** Count controls define the valid choices for a new count. Existing rows
 * retain their stored columns until the author explicitly picks a new count. */
export function columnCounts(limits?: CountLimits, existing = 0) {
	const number = (value: number | undefined, fallback: number) =>
		value && Number.isSafeInteger(value) && value > 0 ? Math.min(value, 32) : fallback;
	const min = number(limits?.min, 1);
	const max = limits ? Math.max(min, number(limits.max, 32)) : Math.max(existing, 32);
	const step = number(limits?.step, 1);
	return Array.from({ length: Math.floor((max - min) / step) + 1 }, (_, i) => min + step * i);
}

export function initialRow(defaults: unknown, limits?: CountLimits): Row {
	const columns = Array.isArray(defaults) ? defaults : Object.values(fields(defaults));
	const widths = sizes(columns, columns.length);
	if (limits) {
		const counts = columnCounts(limits);
		const wanted = widths?.length ?? 2;
		if (!counts.includes(wanted)) {
			const nearest = counts.reduce((best, next) =>
				Math.abs(next - wanted) < Math.abs(best - wanted) ? next : best,
			);
			return newRow(Array(nearest).fill(1));
		}
	}
	if (!widths) return newRow([1, 1]);
	const row = newRow(widths);
	return {
		...row,
		columns: row.columns.map((column, i) => ({
			...column,
			fields: { ...detached(fields(columns[i])), weight: widths[i] },
		})),
	};
}

type Preset = { label: string; values: number[]; ratio: number; reverse: boolean };
export function configuredPresets(
	count: number,
	groups: Data | undefined,
	layouts: unknown,
	fallback: Preset[],
) {
	const result: Preset[] = [];
	const known = new Set<string>();
	function add(raw: unknown, label = '') {
		const values = sizes(raw, count);
		if (!values) return;
		const key = values.map((value) => Math.round(value * 10000)).join('/');
		if (known.has(key)) return;
		known.add(key);
		const title =
			label.trim() || values.map((value) => Math.round(value * 10000) / 100).join(' · ');
		const builtIn = fallback.find((item) => {
			const widths = normalize(item.values);
			return values.every((value, i) => Math.abs(widths[i] - value) < 0.00001);
		});
		result.push(
			builtIn && !label ? builtIn : { label: title, values, ratio: 0, reverse: false },
		);
	}
	if (groups === undefined) {
		for (const item of fallback) add(item.values);
	} else {
		const options = groups?.[count];
		if (Array.isArray(options)) options.forEach((choice) => add(choice));
	}
	for (const value of Array.isArray(layouts) ? layouts : Object.values(fields(layouts))) {
		const spec = fields(value);
		add(spec.columns ?? spec.weights ?? value, string(spec.title || spec.label));
	}
	return result;
}

/** Numeric row labels and named palettes both occur in stored layouts.
 * Resolve for display without rewriting any unedited metadata. */
export function colorKey(
	value: unknown,
	colors: Data,
	mapping?: { default?: string; migrations?: Record<string, string> },
): string {
	const id = string(value ?? mapping?.default);
	if (!id) return '';
	const names = mapping?.migrations || {};
	const own = (key: string) => Object.prototype.hasOwnProperty.call(colors, key);
	const slug = names[id];
	if (typeof slug === 'string' && own(slug)) return slug;
	if (own(id)) return id;
	return Object.keys(names).find((key) => names[key] === id && own(key)) || '';
}

export function swatches(source: unknown) {
	const entries = Array.isArray(source) ? source : Object.values(fields(source));
	const choices: { color: string; name: string }[] = [];
	const used = new Set<string>();
	for (const item of entries) {
		const color = string(fields(item).color ?? item).trim();
		const key = color.toLowerCase();
		if (!color || used.has(key) || color.length > 90) continue;
		if (
			!/^(?:#(?:[\da-f]{3,4}|[\da-f]{6}|[\da-f]{8})|(?:rgb|hsl)a?\([\d.%+\-/,\s]+\)|[a-z]+)$/i.test(
				color,
			)
		)
			continue;
		used.add(key);
		choices.push({ color, name: string(fields(item).name).trim() || color });
	}
	return choices;
}
