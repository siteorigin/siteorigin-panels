import { record, type Data } from './layout.ts';

export type ControlValue = { name: string; value?: unknown; textarea?: boolean };

/** Only an unchanged widget object in the same document can reuse a blank
 * extension result. No form HTML or serialized widget data is retained. */
export function emptyFormMemory(now = Date.now) {
	let documentId: number | undefined;
	let entries = new WeakMap<Data, { widget: string; until: number }>();
	const clear = () => {
		entries = new WeakMap();
	};
	return {
		clear,
		request(postId: number, widget: string, instance: Data) {
			if (documentId !== postId) {
				clear();
				documentId = postId;
			}
			const active = entries;
			const prior = active.get(instance);
			if (prior && prior.widget === widget && prior.until > now()) return;
			// A late response can't repopulate the cache after invalidation.
			return () => {
				active.set(instance, { widget, until: now() + 30_000 });
			};
		},
	};
}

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
function own(source: unknown, key: string) {
	return record(source) && Object.prototype.hasOwnProperty.call(source, key)
		? source[key]
		: undefined;
}

function writeKey(node: unknown, original: unknown, keys: string[], field: ControlValue): unknown {
	if (!keys.length) {
		// Browsers expose CRLF and CR as LF in a textarea. Changing a
		// neighboring field must not rewrite an otherwise equal string.
		if (
			field.textarea &&
			typeof original === 'string' &&
			original.includes('\r') &&
			original.replace(/\r\n?/g, '\n') === field.value
		)
			return original;
		return field.value;
	}
	const [head, ...tail] = keys;
	const numeric = /^(?:0|[1-9]\d*)$/.test(head);
	if (head === '' || (numeric && Number(head) < 10000 && !record(node) && !record(original))) {
		// Parent objects initially share nested arrays with the original.
		// Only append to a list built from controls in this collection.
		const list = Array.isArray(node) && node !== original ? node.slice() : [];
		if (head === '' && field.value === undefined) return list;
		const i = head === '' ? list.length : Number(head);
		// The controls define the list length. Preserve opaque properties of
		// surviving rows, such as an unedited disabled layout textarea.
		const prior = Array.isArray(original) ? original[i] : undefined;
		list[i] = writeKey(list[i], prior, tail, field);
		return list;
	}
	const obj: Data = record(node)
		? { ...node }
		: Array.isArray(node)
			? Object.fromEntries(node.entries())
			: // A hidden empty field explicitly starts a fresh collection. Carry
				// old values forward only when no such control was submitted.
				node === undefined && record(original)
				? { ...original }
				: {};
	const item = writeKey(own(node, head), own(original, head), tail, field);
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
	for (const field of values) {
		const { name, value } = field;
		const keys = pathFor(name, prefix);
		if (!keys || (value === undefined && submitted.has(name))) continue;
		const [root, ...path] = keys;
		const next = writeKey(own(patch, root), own(initial, root), path, field);
		patch[root] = next;
		if (next === undefined) delete out[root];
		else out[root] = next;
	}
	return out;
}

/** Widget Options uses a second namespace for SiteOrigin. Limit it to the
 * numbered form carrying its marker. Other widgets can share this dialog. */
export function widgetOptionsName(
	prefix: string,
	idBase: string,
	controls: Iterable<{ name: string; value: string; type: string }>,
) {
	const number = prefix.match(/\[(\d+)\]$/)?.[1];
	if (!idBase || !number || prefix !== 'widget-' + idBase + '[' + number + ']') return;
	const alternate = 'widgets[' + number + ']';
	for (const field of controls) {
		if (
			field.type !== 'hidden' ||
			field.value !== '1' ||
			field.name !== alternate + '[siteorigin]'
		)
			continue;
		return (name: string) =>
			name.startsWith(alternate + '[extended_widget_opts]')
				? prefix + name.slice(alternate.length)
				: name;
	}
}

// A malformed nested value must not be submitted by the browser or replaced
// by a partial rendering. Keep the original field for the parent widget's
// own snapshot, even when a newly added repeater has no prior instance.
const retained = new WeakMap<Element, string>();
export function retainPane(input: HTMLInputElement | HTMLTextAreaElement) {
	const disabled = input.disabled;
	retained.set(input, input.value);
	input.disabled = true;
	return () => {
		retained.delete(input);
		input.disabled = disabled;
	};
}

/** A provider may remove the final input in a list, leaving no [] field in
 * the DOM. Remember only lists that the form originally allowed editing. */
export function listedControls(form: HTMLElement, prefix: string) {
	const lists = new Map<string, string>();
	for (const input of form.querySelectorAll<HTMLInputElement>(
		'input[name$="[]"], textarea[name$="[]"], select[name$="[]"]',
	)) {
		const path = pathFor(input.name, prefix);
		if (path?.length === 2 && path[1] === '' && !input.matches(':disabled'))
			lists.set(path[0], input.name);
	}
	return lists;
}

export function readForm(
	form: HTMLElement,
	prefix: string,
	initial: Data,
	idBase = '',
	lists?: ReadonlyMap<string, string>,
): Data {
	const controls = form.querySelectorAll<
		HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement
	>('input[name],textarea[name],select[name]');
	const map = widgetOptionsName(prefix, idBase, controls);
	const values: ControlValue[] = [];
	const missing = new Map(lists);
	controls.forEach((element) => {
		const name = map ? map(element.name) : element.name;
		const path = pathFor(name, prefix);
		if (path) missing.delete(path[0]);
		const frozen = retained.get(element);
		if (!path || (frozen === undefined && element.matches(':disabled'))) return;
		// ACF's render-time field lists and repeater templates are not values.
		if (
			path[0] === '_acf_fields' ||
			(path[0] === 'acf' && (path.includes('acfcloneindex') || element.closest('.acf-clone')))
		)
			return;
		if (element.tagName === 'SELECT' && (element as HTMLSelectElement).multiple) {
			const selected = (element as HTMLSelectElement).selectedOptions;
			// Older providers can use a plain field name. In that case Page
			// Builder 2 submitted a scalar for one choice or a list for many.
			if (!selected.length) values.push({ name });
			else if (selected.length > 1 && !name.endsWith('[]'))
				values.push({ name, value: Array.from(selected, (option) => option.value) });
			else for (const option of selected) values.push({ name, value: option.value });
			return;
		}
		if (['file', 'button', 'submit', 'image', 'reset'].includes(element.type)) return;
		if (
			['radio', 'checkbox'].includes(element.type) &&
			!(element as HTMLInputElement).checked
		) {
			values.push({ name });
			return;
		}
		const value = frozen ?? element.value;
		if (element.type === 'checkbox' && value === '') {
			values.push({ name, value: true });
			return;
		}
		if (element.dataset.panelsFilter === 'json_parse') {
			try {
				values.push({ name, value: JSON.parse(value) });
				return;
			} catch {
				// A malformed legacy value must survive an unrelated field edit.
			}
		}
		values.push({ name, value, textarea: element.tagName === 'TEXTAREA' });
	});
	for (const name of missing.values()) values.push({ name });
	return collect(initial, prefix, values);
}
