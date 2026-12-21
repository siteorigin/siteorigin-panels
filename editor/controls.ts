import { record, type Data } from './layout.ts';

export type ControlValue = { name: string; value?: string };
export function pathFor(name: string, prefix: string): string[] | null {
	if (!prefix || !name.startsWith(prefix)) return null;
	const rest = name.slice(prefix.length);
	if (!/^(?:\[[^\[\]]*\])+$/.test(rest)) return null;
	const keys = rest.slice(1, -1).split('][');
	if (
		keys.length > 64 ||
		!keys[0] ||
		keys.some((key) => ['__proto__', 'constructor', 'prototype'].includes(key))
	)
		return null;
	return keys;
}
function writeKey(node: unknown, keys: string[], value: string | undefined): unknown {
	if (!keys.length) return value;
	const [head, ...tail] = keys;
	const numeric = /^(?:0|[1-9]\d*)$/.test(head);
	if (head === '' || (numeric && Number(head) < 10000 && !record(node))) {
		const list = Array.isArray(node) ? node.slice() : [];
		if (head === '' && value === undefined) return list;
		const i = head === '' ? list.length : Number(head);
		list[i] = writeKey(list[i], tail, value);
		return list;
	}
	const obj: Data = record(node)
		? { ...node }
		: Array.isArray(node)
			? Object.fromEntries(node.entries())
			: {};
	const item = writeKey(
		Object.prototype.hasOwnProperty.call(obj, head) ? obj[head] : undefined,
		tail,
		value,
	);
	if (item === undefined) delete obj[head];
	else obj[head] = item;
	return obj;
}

/** A radio or checkbox may have no submitted value. Respect that absence,
 * while keeping opaque fields that the widget's form did not display at all. */
export function collect(initial: Data, prefix: string, values: ControlValue[]): Data {
	const patch: Data = {};
	let out: Data = { ...initial };
	const submitted = new Set(
		values.filter((item) => item.value !== undefined).map((item) => item.name),
	);
	for (const { name, value } of values) {
		const keys = pathFor(name, prefix);
		if (!keys || (value === undefined && submitted.has(name))) continue;
		const [root, ...path] = keys;
		const next = writeKey(patch[root], path, value);
		patch[root] = next;
		if (next === undefined) delete out[root];
		else out[root] = next;
	}
	return out;
}

export function readForm(form: HTMLElement, prefix: string, initial: Data): Data {
	const controls = form.querySelectorAll<
		HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement
	>('input[name],textarea[name],select[name]');
	const values: ControlValue[] = [];
	controls.forEach((element) => {
		const { name } = element;
		if (element.matches(':disabled') || !pathFor(name, prefix)) return;
		if (element.tagName === 'SELECT' && (element as HTMLSelectElement).multiple) {
			const selected = (element as HTMLSelectElement).selectedOptions;
			if (!selected.length) values.push({ name });
			for (const option of selected) values.push({ name, value: option.value });
			return;
		}
		if (['file', 'button', 'submit', 'image', 'reset'].includes(element.type)) return;
		if (['radio', 'checkbox'].includes(element.type) && !(element as HTMLInputElement).checked)
			values.push({ name });
		else values.push({ name, value: element.value });
	});
	return collect(initial, prefix, values);
}
