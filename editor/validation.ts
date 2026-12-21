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

export function holdSave(signal: AbortSignal, host?: ValidationHost) {
	const token = 'siteorigin-panels/validation/' + ++pending;
	let requested = false;
	let active = true;
	function handle(event: KeyboardEvent) {
		if (
			event.defaultPrevented ||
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
