import { widgetTitle } from './config.ts';
import type { OtherLayout, OtherLayouts } from './exchange.ts';
import { rowMove, sameColumn, widgetAt, type Page, type Target } from './layout.ts';
import { rowName } from './ui.tsx';

const { useEffect, useRef } = wp.element;
type Source = { kind: 'row'; index: number } | { kind: 'widget'; from: Target };
type Slot = { anchor: HTMLElement; side: 'before' | 'after' | 'inside'; commit: () => void };
export type SiblingDrag = {
	list: OtherLayouts;
	drop: (layout: OtherLayout, to: Target) => void;
};
type Recipient = { empty: boolean; drop: (to: Target) => void };

// Only a top-level builder in the same WordPress block list can receive
// a drop. Nested fields, previews and open live editors own separate state.
function recipientAt(element: Element, targets: Map<string, Recipient>) {
	const builder = element.closest<HTMLElement>('[data-so-editor]');
	if (builder?.dataset.soEditor !== 'block' || builder.classList.contains('is-preview')) return;
	const owner = builder.closest<HTMLElement>('[data-so-layout-owner]')?.dataset.soLayoutOwner;
	return owner ? targets.get(owner) : undefined;
}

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
	targets: Map<string, Recipient>,
): Slot | null {
	if (!element) return null;
	const local = grid.contains(element);
	const other = local ? undefined : recipientAt(element, targets);
	if (!local && !other) return null;
	if (other?.empty) {
		const anchor = element.closest<HTMLElement>('.sop-empty');
		return anchor
			? {
					anchor,
					side: 'inside',
					commit: () => other.drop({ row: 0, column: 0, position: 0 }),
				}
			: null;
	}
	if (source.kind === 'row') {
		const anchor = element.closest<HTMLElement>('[data-so-row-index]');
		if (!anchor) return null;
		const rect = anchor.getBoundingClientRect();
		const after = y > rect.top + rect.height / 2;
		const i = Number(anchor.dataset.soRowIndex) + (after ? 1 : 0);
		if (other)
			return {
				anchor,
				side: after ? 'after' : 'before',
				commit: () => other.drop({ row: i, column: 0, position: 0 }),
			};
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
	const final = other ? to : destination(source.from, to);
	if (!other && sameColumn(source.from, final) && source.from.position === final.position)
		return null;
	const before = widgets[to.position];
	const anchor = before || widgets[widgets.length - 1] || column;
	return {
		anchor,
		side: before ? 'before' : widgets.length ? 'after' : 'inside',
		commit: () => (other ? other.drop(final) : dropWidget(source.from, final)),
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
	siblings?: SiblingDrag,
) {
	const cleanup = useRef<(() => void) | null>(null);
	const dragged = useRef<HTMLElement | null>(null);
	useEffect(() => () => cleanup.current?.(), [page]);

	// A captured pointer can still click the handle on release after Escape.
	// Suppress that pointer's activation until the next press. Keyboard and
	// assistive clicks have detail zero and must work immediately.
	function activate(event: React.MouseEvent<HTMLElement>, action: () => void) {
		if (event.detail && dragged.current === event.currentTarget) {
			event.preventDefault();
			event.stopPropagation();
		} else action();
	}

	function start(event: React.PointerEvent<HTMLElement>, source: Source) {
		if (!event.isPrimary || event.button !== 0) return;
		dragged.current = null;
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
		const targets = new Map<string, Recipient>();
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
			selection = slot(
				grid,
				page,
				source,
				doc.elementFromPoint(x, y),
				y,
				change,
				dropWidget,
				targets,
			);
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
				dragged.current = handle;
				if (siblings) {
					const from =
						source.kind === 'widget'
							? source.from
							: { row: source.index, column: 0, position: 0 };
					for (const layout of siblings.list(page, source.kind, from)) {
						targets.set(layout.id, {
							empty: layout.page.rows.length === 0,
							drop: (to) => siblings.drop(layout, to),
						});
					}
				}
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
	}
	return { start, activate };
}
