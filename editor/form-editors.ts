import { reportExtensionError } from './hooks.ts';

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

/** Both providers attach TinyMCE after widget-added. Track the actual
 * control in this form, never the global active editor. Black Studio owns
 * its cleanup. The old Bundle can remove repeater rows outside React and
 * needs us to release those instances before another dialog uses them. */
export function formEditors(form: HTMLElement, notify: () => void) {
	const studio = form.querySelector<HTMLTextAreaElement>(
		'textarea[id^="widget-black-studio-tinymce-"][id$="-text"]',
	);
	const bundle = form.querySelector('.siteorigin-widget-form-main');
	if (!studio && !bundle) return;
	const doc = form.ownerDocument;
	const previous = window.wpActiveEditor;
	const owner = window.jQuery?.(doc);
	const entries = new Map<HTMLTextAreaElement, Entry>();
	const api = wp as { oldEditor?: LegacyEditor; editor?: LegacyEditor };
	const events = 'input change undo redo';
	const hooks = 'tinymce-editor-init.soPanelsForm';
	const watch = (_event: unknown, editor: TinyEditor) => {
		const input = editor?.getElement?.();
		if (
			!input ||
			(input !== studio && (!input.matches(area) || !input.closest(rich))) ||
			input.closest('.sop-legacy-form') !== form ||
			entries.get(input)?.editor === editor
		)
			return;
		// A keyboard command or a click that leaves focus in the iframe
		// can Apply after input but before TinyMCE marks the editor dirty.
		const earlier = entries.get(input);
		if (earlier) earlier.editor.off(events, earlier.modified);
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

	// Black Studio may attach to an already initialized visual editor.
	function detectStudio() {
		if (studio && !entries.has(studio)) {
			const current = window.tinymce?.get(studio.id);
			if (current?.initialized) watch(null, current);
		}
	}

	function release(input: HTMLTextAreaElement) {
		const entry = entries.get(input);
		entries.delete(input);
		const id = input.id;
		if (!id || !/^[a-zA-Z0-9_-]+$/.test(id)) return;
		const mounted = doc.getElementById(id);
		if (mounted && mounted !== input) return;
		const current = window.tinymce?.get(id);
		if (current && current !== entry?.editor && current.getElement?.() !== input) return;
		try {
			if (entry && entry.editor === current) entry.editor.off(events, entry.modified);
			if (input !== studio && (current || window.QTags?.instances?.[id])) {
				const tools = api.oldEditor?.remove ? api.oldEditor : api.editor;
				if (tools?.remove) tools.remove(id);
				else current?.remove();
			}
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
	if (bundle) observer.observe(form, { childList: true, subtree: true });
	const active = (input: HTMLTextAreaElement, { editor, changed }: Entry) =>
		form.contains(input) &&
		editor.initialized &&
		window.tinymce?.get(input.id) === editor &&
		!editor.isHidden() &&
		(changed || editor.isDirty());
	return {
		quicktags: () => studio && window.QTags?.instances?.[studio.id],
		dirty() {
			detectStudio();
			for (const [input, entry] of entries) if (active(input, entry)) return true;
			return false;
		},
		flush() {
			detectStudio();
			for (const [input, entry] of entries) {
				if (!active(input, entry)) continue;
				// Black Studio applies its own wpautop setting to the saved
				// HTML. Let each provider write its textarea before collection.
				if (input === studio && window.bstw) window.bstw(input.id).update_content();
				else entry.editor.save();
				entry.changed = false;
			}
		},
		close() {
			observer.disconnect();
			owner?.off(hooks, watch);
			const all = new Set(entries.keys());
			// Black Studio removes its own Quicktags toolbar before panelsclose.
			// Restore the media target even if no visual editor was initialized.
			if (studio) all.add(studio);
			for (const input of form.querySelectorAll<HTMLTextAreaElement>(rich + ' ' + area)) {
				if (input.closest('.sop-legacy-form') === form) all.add(input);
			}
			all.forEach(release);
		},
	};
}
