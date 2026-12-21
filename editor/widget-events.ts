import { reportExtensionError } from './hooks.ts';
import { socialKeys } from './social-keys.ts';
import { formEditors } from './form-editors.ts';

type EditorPresets = Record<string, Record<string, unknown>>;
declare global {
	interface Window {
		bstw?: (id: string) => { update_content: () => void };
		tinyMCEPreInit?: { qtInit?: EditorPresets; mceInit?: EditorPresets };
		QTags?: { instances?: Record<string, unknown> };
	}
}

/** Black Studio 2.7 initializes by assigning its shared editor settings
 * to a field ID, then mutating them in place. It also attempts this on
 * unrelated forms without a field ID. Give each event its own presets. */
function isolateEditorPresets(callback: () => void) {
	const init = window.tinyMCEPreInit;
	if (!window.bstw || !init) return callback();
	const key = 'black-studio-tinymce-widget';
	const quicktags = window.QTags?.instances;
	const empty = quicktags && !Object.prototype.hasOwnProperty.call(quicktags, 'undefined');
	const restore: (() => void)[] = [];
	try {
		for (const presets of [init.mceInit, init.qtInit]) {
			if (!presets?.[key]) continue;
			const original = presets[key];
			const copy = { ...original };
			presets[key] = copy;
			restore.push(() => {
				if (presets[key] === copy) presets[key] = original;
				if (presets.undefined === copy) delete presets.undefined;
			});
		}
		callback();
	} finally {
		restore.forEach((reset) => reset());
		if (empty && quicktags.undefined === undefined) delete quicktags.undefined;
	}
}

function widgetIdentity(element: HTMLElement, prefix: string) {
	const widget = element.closest<HTMLElement>('.sop-legacy-widget');
	const fields = element.nextElementSibling;
	const match = /^widget-([^\[\]\s]+)\[(\d+)\]$/.exec(prefix);
	if (!widget || !fields?.hasAttribute('data-so-identity') || !match) return;
	const [, base, number] = match;
	const id = base + '-' + number;
	// Keep these outside .widget-content. They are read by provider scripts,
	// never by the instance collector or a surrounding post form.
	widget.id = 'widget-so-panels-' + id;
	fields.replaceChildren();
	for (const [name, value] of Object.entries({
		'widget-id': id,
		id_base: base,
		widget_number: number,
	})) {
		const input = element.ownerDocument.createElement('input');
		input.type = 'hidden';
		input.className = input.name = name;
		input.value = value;
		input.disabled = true;
		fields.append(input);
	}
	return widget;
}

/** Match core's document events and Page Builder's form events. A form
 * closed with Cancel or a failed update is never reported as a save. */
export function widgetEvents(
	element: HTMLElement,
	prefix: string,
	extensionsOnly: boolean,
	notify: () => void,
) {
	const widget = extensionsOnly ? undefined : widgetIdentity(element, prefix);
	const rich = widget && formEditors(element, notify);
	const jquery = window.jQuery;
	const root = jquery?.(element);
	let disconnect: (() => void) | undefined;
	function dispatch(
		event: 'widget-added' | 'widget-updated' | 'panelsopen' | 'panelsdone' | 'panelsclose',
	) {
		if (!jquery) return;
		try {
			const deliver = () => {
				if (event.startsWith('widget-')) {
					if (widget) jquery(element.ownerDocument).trigger(event, [jquery(widget)]);
				} else root.trigger(event);
			};
			if (event === 'panelsopen' || (widget && event.startsWith('widget-')))
				isolateEditorPresets(deliver);
			else deliver();
		} catch (error) {
			reportExtensionError(error, event);
		}
	}
	return {
		mount() {
			dispatch('widget-added');
			dispatch('panelsopen');
			if (widget && prefix.startsWith('widget-jetpack_widget_social_icons['))
				disconnect = socialKeys(element, notify);
			// Sortable emits a jQuery event. Color pickers, repeaters and
			// rich editors also use jQuery-only changes on hidden fields.
			root?.on(
				'change.soPanelsControls input.soPanelsControls sortupdate.soPanelsControls',
				(event: { type: string; originalEvent?: Event }) => {
					if (event.type === 'sortupdate' || !event.originalEvent) notify();
				},
			);
		},
		changed: () => rich?.dirty(),
		flush() {
			rich?.flush();
		},
		updated() {
			const before = rich?.quicktags();
			dispatch('widget-updated');
			// Black Studio recreates Quicktags when notified. Core queues its
			// toolbar callback with jQuery ready. Unmounting in the meantime
			// would remove the instance while that callback still needs it.
			const after = rich?.quicktags();
			if (jquery && after && before !== after)
				return new Promise<void>((done) => jquery(() => done()));
		},
		unmount() {
			disconnect?.();
			root?.off('.soPanelsControls');
			dispatch('panelsdone');
			dispatch('panelsclose');
			rich?.close();
		},
	};
}
