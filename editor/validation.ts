import type { DialogView } from './extensions.ts';
import { reportExtensionError } from './hooks.ts';
import { detached, type Data } from './layout.ts';
import { composing } from './locale.ts';

/** A custom WP_Widget form needs an async update() round trip before its
 * containing block has the new settings. Core's keyboard shortcut may bypass
 * the disabled save button. Remember that explicit intent until the form is
 * valid. Never synthesize a browser event or save a different document.
 */
export type ValidationHost = {
	lock?: (name: string) => void;
	unlock?: (name: string) => void;
	save?: () => void | Promise<void>;
};

let pending = 0;

/** A classic validation callback can veto an edit. It receives a detached
 * proposal and the same mounted view it saw in open_dialog. Keep ordinary
 * synchronous forms synchronous, even on hosts with jQuery installed. */
export function validateDialog(
	view: DialogView | null,
	instance: Data,
	widgetClass: string,
	id: string,
	signal: AbortSignal,
): boolean | Promise<boolean> {
	const jquery = window.jQuery;
	if (!jquery || !view) return true;
	const name = 'close_dialog_validation';
	const event = jquery.Event?.(name);
	const accept = (value: unknown) => value !== false && !event?.isDefaultPrevented();
	const reject = (reason: unknown) => {
		if (!signal.aborted) reportExtensionError(reason, name);
		return false;
	};
	try {
		const result = jquery(document).triggerHandler(event || name, [
			detached(instance),
			widgetClass,
			id,
			view,
			signal,
		]);
		return typeof result?.then === 'function'
			? Promise.resolve(result).then(accept, reject)
			: accept(result);
	} catch (error) {
		return reject(error);
	}
}

export function holdSave(signal: AbortSignal, host?: ValidationHost) {
	const token = 'siteorigin-panels/validation/' + ++pending;
	let requested = false;
	let active = true;
	function handle(event: KeyboardEvent) {
		if (
			event.defaultPrevented ||
			composing(event) ||
			!(event.ctrlKey || event.metaKey) ||
			event.shiftKey ||
			event.altKey ||
			event.key.toLowerCase() !== 's'
		)
			return;
		event.preventDefault();
		event.stopImmediatePropagation();
		requested = true;
	}
	function release() {
		if (!active) return false;
		active = false;
		window.removeEventListener('keydown', handle, true);
		signal.removeEventListener('abort', release);
		if (host?.lock && host.unlock) host.unlock(token);
		return requested && !signal.aborted;
	}
	if (host?.lock && host.unlock) host.lock(token);
	window.addEventListener('keydown', handle, true);
	signal.addEventListener('abort', release, { once: true });
	return release;
}
