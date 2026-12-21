import { readStored, write } from './layout.ts';

/** A preview posts the form into a different window. The source document
 * still owns unsaved changes and its private recovery point. */
export function staysOpen(form: HTMLFormElement, event: SubmitEvent) {
	const target = event.submitter?.getAttribute('formtarget') ?? form.target;
	return (
		(!!target && target !== '_self') ||
		form.querySelector<HTMLInputElement>('#wp-preview')?.value === 'dopreview'
	);
}

/** WordPress tracks the title and editor, but not the separate layout field.
 * Only watch a form after it differs from its baseline. Undoing all changes,
 * including a pending conversion or a home-page switch, releases the listener.
 */
export function guardChanges(form: HTMLFormElement, initial: unknown) {
	const toggle = form.querySelector<HTMLInputElement>(
		'input[name="siteorigin_panels_home_enabled"]',
	);
	let original: string | undefined;
	let changed = false;
	let saving: SubmitEvent | undefined;
	function warn(event: BeforeUnloadEvent) {
		if (saving && !saving.defaultPrevented) return;
		event.preventDefault();
		event.returnValue = true;
	}
	function refresh() {
		saving = undefined;
		if (
			changed ||
			toggle?.checked !== toggle?.defaultChecked ||
			form.querySelector('input[name="so_panels_intent"]')
		)
			window.addEventListener('beforeunload', warn);
		else window.removeEventListener('beforeunload', warn);
	}
	function submit(event: SubmitEvent) {
		// Other plugins can still cancel submission after this listener.
		if (!staysOpen(form, event)) saving = event;
	}
	toggle?.addEventListener('change', refresh);
	form.addEventListener('submit', submit);
	return {
		changed(serialized: string) {
			original ??= JSON.stringify(write(readStored(initial)));
			changed = serialized !== original;
			refresh();
		},
		refresh,
		remove() {
			toggle?.removeEventListener('change', refresh);
			form.removeEventListener('submit', submit);
			window.removeEventListener('beforeunload', warn);
		},
	};
}
