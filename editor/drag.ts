import { widgetTitle } from './config.ts';
import { rowMove, sameColumn, widgetAt, type Page, type Target } from './layout.ts';
import { rowName } from './ui.tsx';

const { useEffect, useRef } = wp.element;
type Source = { kind: 'row'; index: number } | { kind: 'widget'; from: Target };
type Slot = { anchor: HTMLElement; side: 'before' | 'after' | 'inside'; commit: () => void };

export function destination(from: Target, to: Target): Target {
	return sameColumn(from, to) && from.position < to.position
		? { ...to, position: to.position - 1 }
		: to;
}

function slot(
	grid: HTMLElement,
	page: Page,
	source: Source,
	element: Element | null,
	y: number,
	change: (page: Page, label: string) => void,
	dropWidget: (from: Target, to: Target) => void,
): Slot | null {
	if (!element || !grid.contains(element)) return null;
	if (source.kind === 'row') {
		const anchor = element.closest<HTMLElement>('[data-so-row-index]');
		if (!anchor) return null;
		const rect = anchor.getBoundingClientRect();
		const after = y > rect.top + rect.height / 2;
		const i = Number(anchor.dataset.soRowIndex) + (after ? 1 : 0);
		const to = source.index < i ? i - 1 : i;
		if (to === source.index) return null;
		return {
			anchor,
			side: after ? 'after' : 'before',
			commit: () =>
				change(
					rowMove(page, source.index, to),
					wp.i18n.__('Move row', 'siteorigin-panels'),
				),
		};
	}
	const column = element.closest<HTMLElement>('[data-so-column-index]');
	const row = column?.closest<HTMLElement>('[data-so-row-index]');
	if (!column || !row) return null;
	const to = {
		row: Number(row.dataset.soRowIndex),
		column: Number(column.dataset.soColumnIndex),
		position: 0,
	};
	const widgets = Array.from(column.querySelectorAll<HTMLElement>('[data-so-widget-index]'));
	for (const card of widgets) {
		const rect = card.getBoundingClientRect();
		if (y < rect.top + rect.height / 2) break;
		to.position++;
	}
	const final = destination(source.from, to);
	if (sameColumn(source.from, final) && source.from.position === final.position) return null;
	const before = widgets[to.position];
	const anchor = before || widgets[widgets.length - 1] || column;
	return {
		anchor,
		side: before ? 'before' : widgets.length ? 'after' : 'inside',
		commit: () => dropWidget(source.from, final),
	};
}

function scrollable(element: HTMLElement): HTMLElement | undefined {
	for (let el = element.parentElement; el; el = el.parentElement) {
		if (/auto|scroll/.test(getComputedStyle(el).overflowY) && el.scrollHeight > el.clientHeight)
			return el;
	}
	return undefined;
}

export function useReorder(
	page: Page,
	change: (next: Page, label: string) => void,
	dropWidget: (from: Target, to: Target) => void,
	toggleSelection?: (enabled: boolean) => void,
) {
	const cleanup = useRef<(() => void) | null>(null);
	useEffect(() => () => cleanup.current?.(), [page]);

	return function start(event: React.PointerEvent<HTMLElement>, source: Source) {
		if (!event.isPrimary || event.button !== 0) return;
		const handle = event.currentTarget;
		const grid = handle.closest<HTMLElement>('[data-so-grid]');
		if (!grid) return;
		const doc = handle.ownerDocument;
		const win = doc.defaultView;
		if (!win) return;
		const startX = event.clientX,
			startY = event.clientY,
			id = event.pointerId;
		const item = handle.closest<HTMLElement>(
			source.kind === 'row' ? '[data-so-row-index]' : '[data-so-widget-index]',
		);
		const container = scrollable(grid);
		let ghost: HTMLDivElement | null = null;
		let selection: Slot | null = null;
		let x = startX,
			y = startY;
		let frame = 0;
		event.preventDefault();
		event.stopPropagation();
		cleanup.current?.();
		handle.setPointerCapture(id);
		const highlight = () => {
			selection?.anchor.removeAttribute('data-so-insert');
			selection = slot(grid, page, source, doc.elementFromPoint(x, y), y, change, dropWidget);
			if (selection) selection.anchor.dataset.soInsert = selection.side;
		};
		const scroll = () => {
			const box = container?.getBoundingClientRect();
			const bottom = Math.min(box?.bottom ?? win.innerHeight, win.innerHeight),
				top = Math.max(box?.top || 0, 0);
			const delta = y < top + 42 ? -12 : y > bottom - 42 ? 12 : 0;
			if (delta) {
				(container || win).scrollBy(0, delta);
				highlight();
			}
			frame = win.requestAnimationFrame(scroll);
		};
		const move = (pointer: PointerEvent) => {
			if (pointer.pointerId !== id) return;
			x = pointer.clientX;
			y = pointer.clientY;
			if (!ghost) {
				if (Math.hypot(x - startX, y - startY) < 5) return;
				toggleSelection?.(false);
				ghost = doc.createElement('div');
				ghost.className = 'sop sop-drag-ghost';
				ghost.setAttribute('aria-hidden', 'true');
				ghost.textContent =
					source.kind === 'row'
						? rowName(source.index, page.rows[source.index].fields.label)
						: widgetTitle(widgetAt(page, source.from));
				doc.body.append(ghost);
				grid.dataset.dragging = source.kind;
				item?.setAttribute('data-so-moving', '');
				frame = win.requestAnimationFrame(scroll);
			}
			pointer.preventDefault();
			pointer.stopPropagation();
			ghost.style.transform = 'translate(' + (x + 12) + 'px,' + (y + 10) + 'px)';
			highlight();
		};
		const cancel = () => {
			cleanup.current = null;
			win.cancelAnimationFrame(frame);
			handle.removeEventListener('pointermove', move);
			handle.removeEventListener('pointerup', end);
			handle.removeEventListener('lostpointercapture', cancel);
			handle.removeEventListener('pointercancel', cancel);
			doc.removeEventListener('keydown', escape, true);
			win.removeEventListener('blur', cancel);
			if (handle.hasPointerCapture(id)) handle.releasePointerCapture(id);
			item?.removeAttribute('data-so-moving');
			delete grid.dataset.dragging;
			selection?.anchor.removeAttribute('data-so-insert');
			if (ghost) {
				ghost.remove();
				toggleSelection?.(true);
			}
		};
		const end = (pointer: PointerEvent) => {
			if (pointer.pointerId !== id) return;
			if (ghost) {
				x = pointer.clientX;
				y = pointer.clientY;
				highlight();
				pointer.stopPropagation();
				pointer.preventDefault();
				const prevent = (click: MouseEvent) => {
					// A keyboard or assistive activation can arrive before the
					// next timer tick. Only cancel this drag's synthetic click.
					if (!click.detail || !handle.contains(click.target as Node)) return;
					click.preventDefault();
					click.stopPropagation();
				};
				doc.addEventListener('click', prevent, { capture: true, once: true });
				win.setTimeout(() => doc.removeEventListener('click', prevent, true), 0);
			}
			cancel();
			selection?.commit();
		};
		const escape = (event: KeyboardEvent) => {
			if (event.key === 'Escape') {
				event.preventDefault();
				event.stopPropagation();
				cancel();
			}
		};
		cleanup.current = cancel;
		handle.addEventListener('pointermove', move);
		handle.addEventListener('pointerup', end);
		handle.addEventListener('lostpointercapture', cancel);
		handle.addEventListener('pointercancel', cancel);
		doc.addEventListener('keydown', escape, true);
		win.addEventListener('blur', cancel);
	};
}
