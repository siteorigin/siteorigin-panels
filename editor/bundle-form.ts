import { pathFor } from './controls.ts';
import { reportExtensionError } from './hooks.ts';
import { detached, type Data } from './layout.ts';

const item = 'siteorigin-widget-field-repeater-item';
const selector = '.siteorigin-widget-field-repeater[data-element-name]';

function rows(list: HTMLElement) {
	const container = list.querySelector(':scope > .siteorigin-widget-field-repeater-items');
	return (
		container &&
		Array.from(container.children).filter((child) => child.classList.contains(item))
	);
}

/** A nested field path in the Bundle's original form contains a placeholder
 * for each enclosing repeater. Resolve positions from the current row order
 * so deleting an option on the second field cannot edit the first field. */
function listPath(list: HTMLElement, prefix: string) {
	const path = pathFor(list.dataset.elementName || '', prefix);
	if (!path) return;
	let parent = list.parentElement?.closest('.' + item);
	for (let i = path.length - 1; i >= 0; i--) {
		if (!/^#.+#$/.test(path[i])) continue;
		const container = parent?.parentElement?.closest<HTMLElement>(selector);
		if (!container || path[i] !== '#' + container.dataset.repeaterName + '#') return;
		const index = parent ? rows(container)?.indexOf(parent) : undefined;
		if (index === undefined || index < 0) return;
		path[i] = String(index);
		parent = container.parentElement?.closest('.' + item);
	}
	return path;
}

function holder(value: Data, path: string[]) {
	for (const part of path) {
		if (!Object.prototype.hasOwnProperty.call(value, part)) return;
		const child = value[part];
		if (!child || typeof child !== 'object') return;
		value = child as Data;
	}
	return value;
}

/** Legacy Bundle repeaters use numbered inputs. With zero items there is no
 * posted input. Associate saved values with their actual row elements before
 * the provider initializes, so the form collector sees both empty lists and
 * the correct unedited extension data after a drag, insertion or deletion. */
export function bundleLists(form: HTMLElement, prefix: string) {
	const initial = new Map<HTMLElement, Element[]>();
	form.querySelectorAll<HTMLElement>(selector).forEach((list) => {
		if (list.closest('.siteorigin-widget-field-repeater-item-html')) return;
		const before = rows(list);
		if (before?.length && listPath(list, prefix)) initial.set(list, before);
	});
	return (base: Data) => {
		let target = base;
		for (const [list, before] of initial) {
			if (!form.contains(list)) continue;
			const now = rows(list);
			if (
				!now ||
				(now.length === before.length && now.every((element, i) => element === before[i]))
			)
				continue;
			const path = listPath(list, prefix);
			const key = path?.pop();
			if (!key || !path) continue;
			// Process parent lists first. The nesting path refers to the new
			// position of a moved item, including its own list of options.
			if (target === base) target = detached(base);
			const parent = holder(target, path);
			const data =
				parent && Object.prototype.hasOwnProperty.call(parent, key) ? parent[key] : null;
			if (!parent || !Array.isArray(data) || data.length !== before.length) continue;
			const positions = new Map(before.map((element, index) => [element, index]));
			parent[key] = now.map((element) => {
				const i = positions.get(element);
				return i === undefined ? {} : data[i];
			});
		}
		return target;
	};
}

type TinyEditor = {
	id: string;
	initialized: boolean;
	getElement(): HTMLTextAreaElement | undefined;
	isHidden(): boolean;
	isDirty(): boolean;
	save(): void;
	remove(): void;
	on(events: string, listener: () => void): void;
	off(events: string, listener: () => void): void;
};
type LegacyEditor = { remove?(id: string): void };
type Entry = {
	editor: TinyEditor;
	changed: boolean;
	modified: () => void;
};
declare global {
	interface Window {
		wpActiveEditor?: string;
	}
}

const area = 'textarea.siteorigin-widget-input[id]';
const rich = '.siteorigin-widget-field-type-tinymce';

/** The old Bundle creates TinyMCE and Quicktags lazily via widget-added.
 * It can also remove a repeater row outside React. Release only the editors
 * this form owns, before another dialog can claim the active media target. */
export function bundleEditors(form: HTMLElement, notify: () => void) {
	if (!form.querySelector('.siteorigin-widget-form-main')) return;
	const doc = form.ownerDocument;
	const previous = window.wpActiveEditor;
	const owner = window.jQuery?.(doc);
	const entries = new Map<HTMLTextAreaElement, Entry>();
	const api = wp as { oldEditor?: LegacyEditor; editor?: LegacyEditor };
	const events = 'input change undo redo';
	const hooks = 'tinymce-editor-init.soPanelsBundle';
	const watch = (_event: unknown, editor: TinyEditor) => {
		const input = editor?.getElement?.();
		if (
			!input ||
			!input.matches(area) ||
			!input.closest(rich) ||
			input.closest('.sop-legacy-form') !== form ||
			entries.get(input)?.editor === editor
		)
			return;
		// A keyboard command or a click that leaves focus in the iframe
		// can Apply after input but before TinyMCE marks the editor dirty.
		const entry: Entry = {
			editor,
			changed: false,
			modified() {
				entry.changed = true;
				notify();
			},
		};
		entries.set(input, entry);
		editor.on(events, entry.modified);
	};
	owner?.on(hooks, watch);

	function release(input: HTMLTextAreaElement) {
		const entry = entries.get(input);
		entries.delete(input);
		const id = input.id;
		if (!id || !/^[a-zA-Z0-9_-]+$/.test(id)) return;
		const mounted = doc.getElementById(id);
		if (mounted && mounted !== input) return;
		const current = window.tinymce?.get(id);
		if (current && current !== entry?.editor && current.getElement?.() !== input) return;
		if (!current && !window.QTags?.instances?.[id]) return;
		try {
			if (entry && entry.editor === current) entry.editor.off(events, entry.modified);
			const tools = api.oldEditor?.remove ? api.oldEditor : api.editor;
			if (tools?.remove) tools.remove(id);
			else current?.remove();
		} catch (reason) {
			reportExtensionError(reason, 'remove widget editor');
		}
		if (window.wpActiveEditor === id)
			window.wpActiveEditor = previous && doc.getElementById(previous) ? previous : '';
	}
	const observer = new MutationObserver((changes) => {
		for (const input of entries.keys()) if (!form.contains(input)) release(input);
		// Code mode may initialize only Quicktags. Its textarea never
		// generated a TinyMCE init event, but still owns a toolbar.
		for (const change of changes) {
			for (const node of change.removedNodes) {
				if (node.nodeType !== 1 || node.isConnected) continue;
				for (const input of (node as Element).querySelectorAll<HTMLTextAreaElement>(
					rich + ' ' + area,
				)) {
					if (window.QTags?.instances?.[input.id]) release(input);
				}
			}
		}
	});
	observer.observe(form, { childList: true, subtree: true });
	const active = (input: HTMLTextAreaElement, { editor, changed }: Entry) =>
		form.contains(input) &&
		editor.initialized &&
		window.tinymce?.get(input.id) === editor &&
		!editor.isHidden() &&
		(changed || editor.isDirty());
	return {
		dirty() {
			for (const [input, entry] of entries) if (active(input, entry)) return true;
			return false;
		},
		flush() {
			for (const [input, entry] of entries) {
				if (!active(input, entry)) continue;
				entry.editor.save();
				entry.changed = false;
			}
		},
		close() {
			observer.disconnect();
			owner?.off(hooks, watch);
			const all = new Set(entries.keys());
			for (const input of form.querySelectorAll<HTMLTextAreaElement>(rich + ' ' + area)) {
				if (input.closest('.sop-legacy-form') === form) all.add(input);
			}
			all.forEach(release);
		},
	};
}
