import type { Data } from './layout.ts';

export type Collection = Data[] | Record<string, Data>;
export type LayoutOrder = {
	grids?: string[];
	grid_cells?: string[];
	widgets?: string[];
	nested?: Record<string, LayoutOrder>;
};
type Mode = 'stored' | 'rows' | 'list';

export function orderHint(value: unknown): LayoutOrder | undefined {
	if (typeof value === 'string') {
		try {
			value = JSON.parse(value);
		} catch {
			return;
		}
	}
	if (value && typeof value === 'object' && !Array.isArray(value)) return value as LayoutOrder;
}

/** JSON objects put integer-like names first when enumerated by JavaScript.
 * Honor the order supplied by WordPress only for a complete matching set.
 * An array is already explicit, including a new dense write after an edit. */
export function matchesOrder(value: object, hint?: string[]): hint is string[] {
	return (
		!Array.isArray(value) &&
		Array.isArray(hint) &&
		hint.length === Object.keys(value).length &&
		new Set(hint).size === hint.length &&
		hint.every(
			(name) => typeof name === 'string' && Object.prototype.hasOwnProperty.call(value, name),
		)
	);
}

export function orderedKeys(value: Collection, hint?: string[]) {
	return matchesOrder(value, hint) ? hint : Object.keys(value);
}

export function collection(value: unknown, mode: Mode, order?: string[]) {
	if (!value || typeof value !== 'object') return;
	const source = value as Collection;
	const keys = orderedKeys(source, order);
	const keyed = keys.some((id, index) => id !== String(index));
	if (Array.isArray(value) && (keyed || keys.length !== value.length)) return;
	if (keyed) {
		if (mode === 'list') return;
		for (const key of keys) {
			if (!/^[\p{L}\p{N}\p{M}_-]+$/u.test(key) || /^-[1-9]\d*$/.test(key)) return;
			if (mode === 'rows' && /^\d+$/.test(key)) return;
		}
	}
	const natural = Object.keys(source);
	return {
		keys,
		keyed,
		value: keyed ? source : Object.values(source),
		// Contiguous integer keys in a different order look like a list to
		// the server after a JSON round-trip. Reindex in the displayed order.
		ambiguous: keyed && natural.every((key, i) => key === String(i)),
		reordered: keyed && natural.some((key, i) => key !== keys[i]),
	};
}

export function entry(records: Collection, key: string | number) {
	return Array.isArray(records) ? records[Number(key)] : records[key];
}

export function assign(records: Collection, key: string | number, data: Data) {
	if (Array.isArray(records)) records[Number(key)] = data;
	else records[key] = data;
}

export function copy(records: Collection): Collection {
	return Array.isArray(records) ? records.slice() : { ...records };
}
