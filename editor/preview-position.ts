/** A refreshed document can be too short to reach its old scroll position
 * while images and fonts are loading. Retry only on layout changes and stop
 * as soon as the user starts navigating the new preview. */
export function restorePosition(root: HTMLElement, top: number) {
	const doc = root.ownerDocument;
	const view = doc.defaultView;
	if (!view || top <= 0) return;
	const reach = () => {
		view.scrollTo({ top, behavior: 'instant' });
		return Math.abs(view.scrollY - top) < 1;
	};
	if (reach()) return;
	const manual = ['wheel', 'pointerdown', 'touchstart', 'keydown'];
	let active = true;
	const size = new ResizeObserver(() => {
		if (active && reach()) cancel();
	});
	const timeout = window.setTimeout(cancel, 10000);
	function cancel() {
		if (!active) return;
		active = false;
		size.disconnect();
		window.clearTimeout(timeout);
		for (const name of manual) doc.removeEventListener(name, cancel, true);
	}
	for (const name of manual) doc.addEventListener(name, cancel, { passive: true, capture: true });
	size.observe(root);
	return cancel;
}
