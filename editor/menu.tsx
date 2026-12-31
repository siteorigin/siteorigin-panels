import type { Supports } from './supports.ts';
import { AudienceContext } from './context.ts';
import { copySource, type Subject } from './exchange.ts';
import { names, searchWords, widgetVisible } from './widget-catalog.ts';
import { ownsMovementKey } from './focus.ts';
import { className, config, display, label as widgetLabel, legacy } from './config.ts';
import {
	columnAt,
	columnEdit,
	detached,
	record,
	rowEdit,
	widgetAt,
	widgetEdit,
	write,
	type Data,
	type Page,
	type Side,
} from './layout.ts';
import { Button, Confirm, Tool, type Mark } from './ui.tsx';
import { encode } from './transfer.ts';
import { bindSelection, placeLayout } from './legacy-model.ts';
import { announce, editorFilter, reportExtensionError } from './hooks.ts';

const { useEffect, useLayoutEffect, useRef, useState } = wp.element;
const { sprintf } = wp.i18n;

export type MenuAction = {
	label: string;
	icon: Mark;
	run: () => void;
	priority?: number;
	confirm?: boolean;
	hidden?: boolean;
	disabled?: boolean;
	destructive?: boolean;
};
type Apply = (page: Page, label: string) => void;
type Point = { x: number; y: number; top?: number; align?: 'start' | 'end' };
type Props = {
	label: string;
	subject?: Subject;
	actions: MenuAction[] | (() => MenuAction[]);
	add?: (name?: string) => void;
};

type Owner = { page: Page; apply: Apply; signal: AbortSignal; audience: () => unknown[] };
const MenuDocument = wp.element.createContext<React.RefObject<Owner | null> | null>(null);

// Read the current document when a menu opens. Most of the menus on a large
// page are closed, so only the open one needs notice of a new document.
export function MenuProvider({
	page,
	apply,
	supports,
	children,
}: {
	page: Page;
	apply: Apply;
	supports: Supports;
	children: React.ReactNode;
}) {
	const owner = useRef<Owner | null>(null);
	const audience = wp.element.useContext(AudienceContext);
	const command = useRef({ apply, audience });
	useLayoutEffect(() => {
		command.current = { apply, audience };
	});
	useLayoutEffect(() => {
		const controller = new AbortController();
		const { signal } = controller;
		owner.current = {
			page,
			signal,
			audience: () => command.current.audience(),
			apply: (next, label) => {
				if (!signal.aborted) command.current.apply(next, label);
			},
		};
		return () => {
			owner.current = null;
			controller.abort();
		};
	}, [page, supports]);
	return <MenuDocument.Provider value={owner}>{children}</MenuDocument.Provider>;
}

function kind(subject: Subject) {
	return subject === undefined
		? 'builder'
		: typeof subject === 'number'
			? 'row'
			: 'position' in subject
				? 'widget'
				: 'cell';
}

// Use the clipboard serializer for exact row keys and rebased positions. Each
// extension gets an independent copy on demand, without accessing the clipboard.
function transferFor(owner: Owner, subject: Subject) {
	const { item, losesInheritedVisibility } = copySource(owner.page, subject, owner.audience);
	return { getTransfer: () => JSON.parse(encode(item)), losesInheritedVisibility };
}

// Delegate only the small public get/set contract used by contextual actions.
// Changes reenter the same history and validation path as built-in controls.
function details(
	owner: Owner,
	subject: Subject,
	element: HTMLElement,
	action: string,
	label: string,
) {
	const { page, apply } = owner;
	const context = kind(subject);
	const getData = () => detached(write(page));
	const setData = (next: unknown, side?: Side) => apply(placeLayout(page, next, side), label);
	const builder = {
		getData,
		setData,
		model: { getPanelsData: getData, loadPanelsData: setData },
	};
	let data: Data;
	let change: (value: Data) => void;
	if (subject === undefined) {
		data = getData();
		change = setData;
	} else if (typeof subject === 'number') {
		const row = page.rows[subject];
		data = { ...row.fields, cells: row.columns.length };
		change = (value) => apply(rowEdit(page, subject, { ...row, fields: value }), label);
	} else if ('position' in subject) {
		const widget = widgetAt(page, subject);
		data = {
			...widget.info,
			grid: page.rows[subject.row].id ?? subject.row,
			cell: subject.column,
			cell_index: subject.position,
			values: widget.instance,
		};
		change = (value) => {
			const { values, ...info } = value;
			if (!record(values)) return;
			// Layout operations own placement. Displaying the current position
			// must not add derived fields when an extension only changes a label.
			for (const key of ['grid', 'cell', 'cell_index']) {
				if (key in widget.info) info[key] = widget.info[key];
				else delete info[key];
			}
			apply(
				widgetEdit(page, subject, {
					...widget,
					instance: values,
					info: { ...info, class: widget.info.class },
				}),
				label,
			);
		};
	} else {
		const column = columnAt(page, subject);
		data = column.fields;
		change = (value) => apply(columnEdit(page, subject, { ...column, fields: value }), label);
	}
	const draft = detached(data);
	const model = {
		attributes: draft,
		get: (key: string) => draft[key],
		toJSON: () => detached(draft),
		set(key: string | Data, value?: unknown) {
			change(detached({ ...draft, ...(typeof key === 'string' ? { [key]: value } : key) }));
		},
	};
	const cell =
		subject && typeof subject === 'object'
			? { ...subject, fields: detached(columnAt(page, subject).fields) }
			: undefined;
	const view = { el: element, $el: window.jQuery?.(element), model, cell, builder };
	const transfer = transferFor(owner, subject);
	bindSelection(model, transfer.getTransfer);
	return {
		context,
		action,
		view,
		model,
		cell,
		builder,
		subject,
		...transfer,
	};
}
function choices(props: Props, scope: HTMLElement, owner: Owner): MenuAction[] {
	const { signal } = owner;
	const { subject, actions } = props;
	const context = kind(subject);
	const options = legacy().contextual;
	const registered = { ...config.contextualActions?.[context], ...options?.actions?.[context] };
	// Large layouts can have hundreds of closed menus. Translate and build
	// each list when the author opens it against the current document.
	const standard = (typeof actions === 'function' ? actions() : actions)
		.filter((item) => !item.hidden)
		.map((item, i) => ({
			...item,
			priority: item.priority ?? (item.destructive ? 100 : 10 + i * 10),
		}));
	const custom: MenuAction[] = [];
	if (props.add) {
		const below = context === 'widget';
		if (below)
			custom.push({
				label: wp.i18n.__('Add widget below…', 'siteorigin-panels'),
				icon: 'add',
				priority: 81,
				run: () => props.add?.(),
			});
		const shortcuts = new Set(names(options?.default_widgets).map(className));
		for (const id of shortcuts) {
			if (
				!Object.prototype.hasOwnProperty.call(config.widgets, id) ||
				!widgetVisible(id, config.widgets[id])
			)
				continue;
			custom.push({
				label: sprintf(
					below
						? wp.i18n.__('Add %s below', 'siteorigin-panels')
						: wp.i18n.__('Add %s', 'siteorigin-panels'),
					widgetLabel(id),
				),
				icon: 'widget',
				priority: 82,
				run: () => props.add?.(id),
			});
		}
	}

	for (const [action, spec] of Object.entries(registered)) {
		if (!spec || typeof spec.title !== 'string' || !spec.title.trim()) continue;
		const label = display(spec.title);
		custom.push({
			label,
			icon: 'widget',
			priority: Number.isFinite(spec.priority) ? spec.priority : 50,
			confirm: !!spec.confirm,
			run: () => {
				const event = details(owner, subject, scope, action, label);
				window.SiteOriginPanels.events.trigger('contextual_menu_action', event);
				announce('contextualMenuAction', event);
			},
		});
	}
	// An extension can hold a built-in command until its own async dialog
	// finishes. Its captured coordinates belong to this version of the page.
	const entries = [...standard, ...custom].map((item) => ({
		...item,
		run: () => {
			if (!signal.aborted) item.run();
		},
	}));
	const filtered = editorFilter(
		'menuActions',
		entries.map((item) => ({ ...item })),
		{
			context,
			subject: detached(subject),
			element: scope,
			...transferFor(owner, subject),
		},
	);
	const list =
		filtered.ok && Array.isArray(filtered.value)
			? filtered.value
			: entries.slice(0, standard.length);
	return list
		.filter((item) => typeof item?.run === 'function' && typeof item.label === 'string')
		.map((item) => {
			if (entries.some(({ run }) => run === item.run)) return item;
			return {
				...item,
				run: async () => {
					try {
						await item.run();
					} catch (error) {
						reportExtensionError(error, 'menuActions');
					}
				},
			};
		})
		.sort((a, b) => (a.priority ?? 50) - (b.priority ?? 50));
}

/** Gutenberg may scale or scroll a nested canvas. Translate the anchor into
 * the admin viewport before displaying a menu outside the canvas. */
function anchor(source: HTMLElement, pointer?: MouseEvent): Point {
	const box = source.getBoundingClientRect();
	const rtl = getComputedStyle(source).direction === 'rtl';
	let x = pointer ? pointer.clientX : rtl ? box.left : box.right;
	let y = pointer ? pointer.clientY : box.bottom + 5;
	let top = pointer ? pointer.clientY : box.top - 5;
	for (let doc = source.ownerDocument; doc !== document;) {
		const frame = doc.defaultView?.frameElement as HTMLElement | undefined;
		if (!frame) break;
		const rect = frame.getBoundingClientRect();
		const sx = rect.width / (frame.offsetWidth || rect.width || 1);
		const sy = rect.height / (frame.offsetHeight || rect.height || 1);
		x = rect.left + (x + frame.clientLeft) * sx;
		y = rect.top + (y + frame.clientTop) * sy;
		top = rect.top + (top + frame.clientTop) * sy;
		doc = frame.ownerDocument;
	}
	return { x, y, top, align: pointer || rtl ? 'start' : 'end' };
}

export function Actions(props: Props) {
	const root = useRef<HTMLDivElement>(null);
	const popup = useRef<HTMLDivElement>(null);
	const source = wp.element.useContext(MenuDocument);
	const [menu, open] = useState<{
		point: Point;
		items: MenuAction[];
		last: boolean;
		host: HTMLElement;
		signal: AbortSignal;
	} | null>(null);
	const [pending, confirm] = useState<(MenuAction & { signal: AbortSignal }) | null>(null);
	const latest = useRef(props);
	useLayoutEffect(() => {
		latest.current = props;
	});
	const button = () => root.current?.querySelector<HTMLButtonElement>('button');
	const enabled = () =>
		Array.from(
			popup.current?.querySelectorAll<HTMLButtonElement>('[role="menuitem"]:enabled') || [],
		);
	function show(event?: MouseEvent, last = false) {
		const trigger = button();
		const scope = root.current?.closest<HTMLElement>('[data-so-menu]');
		const owner = source?.current;
		if (!trigger || !scope || !owner) return;
		const items = choices(latest.current, scope, owner);
		if (!items.length) return;
		const host =
			scope.closest<HTMLElement>('.components-modal__screen-overlay') || document.body;
		open({ items, last, point: anchor(trigger, event), host, signal: owner.signal });
	}
	function close() {
		open(null);
		button()?.focus({ preventScroll: true });
	}
	function navigate(e: React.KeyboardEvent<HTMLDivElement>) {
		const key = e.key;
		const letter = /^[\p{L}\p{N}]$/u.test(key);
		if (!ownsMovementKey(e, key === 'Tab' || letter)) return;
		if (!letter && !['ArrowUp', 'ArrowDown', 'Home', 'End', 'Escape', 'Tab'].includes(key))
			return;
		e.stopPropagation();
		// Let the browser advance from the launcher in either direction.
		if (key !== 'Tab') e.preventDefault();
		if (key === 'Escape' || key === 'Tab') return close();
		const items = enabled();
		if (!items.length) return;
		const current = items.indexOf(e.target as HTMLButtonElement);
		if (letter) {
			// Start after the current item, so a repeated letter cycles through
			// matching actions, including filtered and translated labels.
			const start = searchWords(key)[0];
			for (let step = 1; step <= items.length; step++) {
				const item = items[(current + step) % items.length];
				if (searchWords(item.textContent || '')[0].startsWith(start)) {
					item.focus();
					break;
				}
			}
			return;
		}
		const offset = key === 'ArrowUp' ? -1 : 1;
		if (key === 'Home') items[0].focus();
		else if (key === 'End') items[items.length - 1].focus();
		else items[(current + offset + items.length) % items.length].focus();
	}
	useEffect(() => {
		const scope = root.current?.closest<HTMLElement>('[data-so-menu]');
		if (!scope) return;
		function eligible(e: Event) {
			const target = e.target as Element;
			return (
				!e.defaultPrevented &&
				target.closest('[data-so-menu]') === scope &&
				!target.closest('input,select,textarea') &&
				!(target as HTMLElement).isContentEditable
			);
		}
		function context(e: MouseEvent) {
			if (e.shiftKey || !eligible(e)) return;
			e.preventDefault();
			e.stopPropagation();
			show(e);
		}
		function keys(e: KeyboardEvent) {
			if (
				!(e.key === 'ContextMenu' || (e.shiftKey && e.key === 'F10')) ||
				!ownsMovementKey(e, e.key === 'F10') ||
				!eligible(e)
			)
				return;
			e.preventDefault();
			e.stopPropagation();
			show();
		}
		scope.addEventListener('contextmenu', context);
		scope.addEventListener('keydown', keys);
		return () => {
			scope.removeEventListener('contextmenu', context);
			scope.removeEventListener('keydown', keys);
		};
	}, []);
	const signal = menu?.signal ?? pending?.signal;
	useLayoutEffect(() => {
		if (!signal) return;
		const dismiss = () => {
			open(null);
			confirm(null);
		};
		if (signal.aborted) return dismiss();
		signal.addEventListener('abort', dismiss);
		return () => signal.removeEventListener('abort', dismiss);
	}, [signal]);
	useLayoutEffect(() => {
		const box = popup.current;
		const trigger = button();
		if (!menu || !box || !trigger) return;
		const { point } = menu;
		const { width, height } = box.getBoundingClientRect();
		const host = box.parentElement!.getBoundingClientRect();
		const right = document.documentElement.clientWidth - 10;
		const bottom = window.innerHeight - 10;
		const x = point.align === 'end' ? point.x - width : point.x;
		const y =
			point.y + height > bottom && (point.top || 0) > height + 10
				? (point.top || 0) - height
				: point.y;
		box.style.left = Math.max(10, Math.min(right - width, x)) - host.left + 'px';
		box.style.top = Math.max(10, Math.min(bottom - height, y)) - host.top + 'px';
		const outside = (event: Event) => {
			const target = event.target as Node;
			if (box.contains(target) || root.current?.contains(target)) return;
			open(null);
		};
		// A scroll event already queued by WordPress (or by revealing the
		// trigger) can arrive just after the click. Keep the menu when its
		// anchor did not move, including while scrolling unrelated controls.
		const origin = anchor(trigger);
		const scroll = (event: Event) => {
			if (box.contains(event.target as Node)) return;
			const next = anchor(trigger);
			if (Math.abs(next.x - origin.x) > 1 || Math.abs(next.y - origin.y) > 1) open(null);
		};
		const resize = () => open(null);
		const documents = new Set([document, trigger.ownerDocument]);
		for (const doc of documents) {
			doc.addEventListener('pointerdown', outside, true);
			doc.addEventListener('focusin', outside, true);
			doc.addEventListener('scroll', scroll, true);
		}
		window.addEventListener('resize', resize);
		const items = enabled();
		const target = items[menu.last ? items.length - 1 : 0];
		// Keep the canvas still while revealing an item in a tall menu.
		if (target)
			box.scrollTop = Math.max(0, target.offsetTop + target.offsetHeight - box.clientHeight);
		(target ?? box).focus({ preventScroll: true });
		return () => {
			for (const doc of documents) {
				doc.removeEventListener('pointerdown', outside, true);
				doc.removeEventListener('focusin', outside, true);
				doc.removeEventListener('scroll', scroll, true);
			}
			window.removeEventListener('resize', resize);
		};
	}, [menu]);
	return (
		<div className="sop-actions-menu" ref={root}>
			<Tool
				icon="more"
				label={props.label}
				aria-haspopup="menu"
				aria-expanded={!!menu}
				onClick={() => (menu ? close() : show())}
				onKeyDownCapture={(e) => {
					// Gutenberg handles arrows on its writing surface before
					// a regular React keydown listener on this button.
					if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && ownsMovementKey(e)) {
						e.preventDefault();
						e.stopPropagation();
						show(undefined, e.key === 'ArrowUp');
					}
				}}
			/>
			{menu &&
				wp.element.createPortal(
					<div className="sop sop-menu-host">
						<div
							ref={popup}
							role="menu"
							tabIndex={-1}
							aria-label={props.label}
							className="sop-menu"
							onKeyDown={navigate}
						>
							{menu.items.map((item, i) => (
								<Button
									key={i}
									role="menuitem"
									tabIndex={-1}
									icon={item.icon}
									tone={item.destructive ? 'warning' : 'plain'}
									disabled={item.disabled}
									onClick={() => {
										close();
										if (item.confirm) confirm({ ...item, signal: menu.signal });
										else item.run();
									}}
								>
									{item.label}
								</Button>
							))}
						</div>
					</div>,
					menu.host,
				)}
			{pending && (
				<Confirm
					title={pending.label}
					accept={wp.i18n.__('Continue', 'siteorigin-panels')}
					cancel={() => confirm(null)}
					ok={() => {
						confirm(null);
						pending.run();
					}}
					warning={pending.destructive}
				>
					<p>
						{wp.i18n.__(
							'Apply this action to the selected content?',
							'siteorigin-panels',
						)}
					</p>
				</Confirm>
			)}
		</div>
	);
}
