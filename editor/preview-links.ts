import type { Target } from './layout.ts';

// Scroll the smallest distance needed to expose the target. Leave a tall
// widget in place while reading its middle. Never scroll the enclosing post.
function offset(start: number, end: number, extent: number) {
	if (start <= 0 && end >= extent) return 0;
	if (start < 0 || (end > extent && end - start > extent)) return start - 10;
	return end > extent ? end - extent + 10 : 0;
}

function key({ row, column, position }: Target) {
	return [row, column, position].join(':');
}

/** Connect the two halves of one Live Editor for the lifetime of one
 * rendered snapshot. Coordinates follow the renderer's storage order,
 * which can differ from the order of cards on a historic page. */
export function linkWidgets(
	frame: HTMLIFrameElement,
	root: HTMLElement,
	addresses: Target[],
	cancelScroll?: () => void,
) {
	const host = frame.closest<HTMLElement>('.sop-live');
	const view = root.ownerDocument.defaultView;
	if (!host || !view) return;
	const items = new Map<string, HTMLElement>();
	for (const item of root.querySelectorAll<HTMLElement>('[data-so-edit]')) {
		const target = addresses[Number(item.dataset.soEdit)];
		if (target) items.set(key(target), item);
	}

	function preview(card: HTMLElement) {
		const row = card.closest<HTMLElement>('[data-so-row-index]')?.dataset.soRowIndex;
		const column = card.closest<HTMLElement>('[data-so-column-index]')?.dataset.soColumnIndex;
		return items.get([row, column, card.dataset.soWidgetIndex].join(':'));
	}
	function card(item: HTMLElement) {
		const target = addresses[Number(item.dataset.soEdit)];
		if (!target) return;
		return host?.querySelector<HTMLElement>(
			'[data-so-row-index="' +
				target.row +
				'"] [data-so-column-index="' +
				target.column +
				'"] [data-so-widget-index="' +
				target.position +
				'"]',
		);
	}

	let marked: HTMLElement | null = null;
	let source: HTMLElement | null = null;
	let timer = 0;
	function clear() {
		window.clearTimeout(timer);
		marked?.removeAttribute('data-so-highlight');
		source = marked = null;
	}
	function visit(event: Event) {
		const pointer = event as PointerEvent;
		if (pointer.buttons || pointer.pointerType === 'touch') return;
		const element = event.target as Element | null;
		// A pointer click is already opening a dialog. Only deliberate
		// hovering or keyboard navigation should move the other pane.
		if (event.type === 'focusin' && !element?.matches?.(':focus-visible')) return;
		const fromPreview = element?.ownerDocument === root.ownerDocument;
		const origin = element?.closest?.<HTMLElement>(
			fromPreview ? '[data-so-edit]' : '[data-so-widget-index]',
		);
		if (!origin || origin === source) return;
		clear();
		if (frame.getAttribute('aria-busy') === 'true') return;
		const target = fromPreview ? card(origin) : preview(origin);
		if (!target) return;
		source = origin;
		function reveal() {
			if (
				!target?.isConnected ||
				!origin?.isConnected ||
				frame.getAttribute('aria-busy') === 'true'
			)
				return;
			marked = target;
			target.setAttribute('data-so-highlight', '');
			const bounds = target.getBoundingClientRect();
			if (fromPreview) {
				const pane = target.closest<HTMLElement>('.sop-live-editor');
				if (!pane) return;
				const start = pane.getBoundingClientRect().top;
				pane.scrollTop += offset(
					bounds.top - start,
					bounds.bottom - start,
					pane.clientHeight,
				);
			} else {
				cancelScroll?.();
				view?.scrollBy(0, offset(bounds.top, bounds.bottom, frame.clientHeight));
				const clip = frame.parentElement;
				if (!clip || clip.scrollWidth <= clip.clientWidth) return;
				const start =
					frame.getBoundingClientRect().left - clip.getBoundingClientRect().left;
				clip.scrollLeft += offset(
					start + bounds.left,
					start + bounds.right,
					clip.clientWidth,
				);
			}
		}
		// Avoid following the cursor across every intervening widget.
		if (event.type === 'focusin') reveal();
		else timer = window.setTimeout(reveal, 180);
	}
	function leave(event: Event) {
		if (!source || !source.contains(event.target as Node)) return;
		const next = (event as FocusEvent).relatedTarget;
		if (!next || !('nodeType' in next) || !source.contains(next as Node)) clear();
	}
	const events: [string, (event: Event) => void][] = [
		['pointermove', visit],
		['pointerout', leave],
		['pointerdown', clear],
		['focusin', visit],
		['focusout', leave],
		['wheel', clear],
	];
	for (const node of [host, root])
		for (const [name, handler] of events) node.addEventListener(name, handler, true);
	return () => {
		clear();
		for (const node of [host, root])
			for (const [name, handler] of events) node.removeEventListener(name, handler, true);
	};
}
