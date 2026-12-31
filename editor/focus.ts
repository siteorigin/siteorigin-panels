import type { FocusEvent as ReactFocusEvent, RefObject } from 'react';
import type { DialogKind } from './extensions.ts';
import { composing } from './locale.ts';

// React portal events can reach a parent widget even when another dialog
// owns the keyboard. Use the DOM to identify the innermost editor first.
const shortcutScope = [
	'[data-so-editor]',
	'[data-so-dialog]',
	'.sop-widget-form',
	'.sop-native-host',
	'dialog',
	'[role="dialog"]',
	'[role="alertdialog"]',
	'.components-popover',
	'[popover]',
].join(',');

function shortcutTarget(event: React.KeyboardEvent, live = false) {
	if (!(event.metaKey || event.ctrlKey) || event.altKey || composing(event.nativeEvent))
		return false;
	const owner = (event.target as Element).closest?.(shortcutScope);
	// The full-screen workspace is the builder's own WordPress modal.
	return owner === event.currentTarget || (live && owner?.matches('[data-so-dialog="builder"]'));
}

export function ownsShortcut(event: React.KeyboardEvent, live = false) {
	return (
		!event.defaultPrevented &&
		!event.nativeEvent.defaultPrevented &&
		shortcutTarget(event, live)
	);
}

/** Only the documented keys move content. Leave modified arrows to
 * selection, navigation and assistive software, including VoiceOver. */
export function ownsMovementKey(event: React.KeyboardEvent | KeyboardEvent, allowShift = false) {
	const native = 'nativeEvent' in event ? event.nativeEvent : event;
	return (
		!event.defaultPrevented &&
		!native.defaultPrevented &&
		!event.ctrlKey &&
		!event.metaKey &&
		!event.altKey &&
		(allowShift || !event.shiftKey) &&
		!composing(native)
	);
}

export const layoutControls =
	'button.sop-btn, button.sop-card-main, button.sop-choice, .sop-divider, .sop-protected a, .sop-lock-recovery button, .sop-media-selection [role="group"]';

/** WebKit uses an unhandled Backspace on a button for browser Back. Leave
 * text and link editing, WordPress's block wrapper and modified keys alone. */
export function guardBackspace(event: React.KeyboardEvent) {
	if (
		event.key === 'Backspace' &&
		ownsMovementKey(event) &&
		(event.target as Element).matches?.(layoutControls)
	) {
		event.preventDefault();
		event.stopPropagation();
	}
}

export function historyShortcut(event: React.KeyboardEvent) {
	if (!(event.metaKey || event.ctrlKey) || event.altKey) return false;
	const key = event.key.toLowerCase();
	return key === 'z' || (key === 'y' && !event.shiftKey);
}

/** Follow the user's WordPress shortcut map, including platform modifiers. */
export function matchesShortcut(event: KeyboardEvent, command: string) {
	const keys = wp.data
		.select('core/keyboard-shortcuts')
		?.getAllShortcutKeyCombinations?.(command);
	type Combination = { modifier?: string; character: string };
	return keys?.some(({ modifier, character }: Combination) =>
		wp.keycodes?.isKeyboardEvent[modifier ?? 'undefined']?.(event, character),
	);
}

/** A second, unrelated WordPress modal dismisses the first. Let nested link
 * editors handle their shortcuts, then keep the command palette from
 * opening underneath an unfinished form. */
export function keepDialog(event: React.KeyboardEvent) {
	if (!wp.commands?.useCommand || event.defaultPrevented || composing(event.nativeEvent)) return;
	if (!matchesShortcut(event.nativeEvent, 'core/commands')) return;
	event.preventDefault();
	event.stopPropagation();
}

export function ownsBlockHistory(event: React.KeyboardEvent) {
	if (!historyShortcut(event) || !shortcutTarget(event)) return false;
	const target = event.target as Element;
	if (target.closest('input,textarea,select')) return false;
	// Core RichText suppresses browser Undo at document capture, before
	// React receives it. The nested writing area still owns that command.
	return (
		!(event.defaultPrevented || event.nativeEvent.defaultPrevented) ||
		!!target.closest('.sop-native .block-editor-writing-flow')
	);
}

const field = [
	'input:not([type="hidden"],[type="file"])',
	'select',
	'textarea',
	'[contenteditable="true"]',
].join(',');

function canFocus(node: HTMLElement) {
	return (
		!node.matches(':disabled,[aria-disabled="true"]') &&
		!node.closest('[hidden],[inert],[aria-hidden="true"]') &&
		node.getClientRects().length > 0
	);
}

function available(node: HTMLElement) {
	return !node.matches('[tabindex="-1"]') && canFocus(node);
}

/** Enter finishes an editable row or widget label. Keep the old keyboard
 * path to the following control, even when optional fields are absent. */
export function advanceLabel(event: React.KeyboardEvent<HTMLInputElement>) {
	if (
		event.key !== 'Enter' ||
		event.defaultPrevented ||
		composing(event.nativeEvent) ||
		event.ctrlKey ||
		event.metaKey ||
		event.altKey ||
		event.shiftKey
	)
		return;
	const input = event.currentTarget;
	const dialog = input.closest('[data-so-dialog]');
	if (!dialog) return;
	event.preventDefault();
	event.stopPropagation();
	const controls = Array.from(
		dialog.querySelectorAll<HTMLElement>(field + ',button,a[href],summary,[tabindex]'),
	);
	controls
		.slice(controls.indexOf(input) + 1)
		.find(available)
		?.focus();
}

/** A provider may flag a field or move focus itself. If it does neither,
 * return to the last editable control after the busy region is released. */
export function useValidationFocus(issue: unknown, waiting: boolean) {
	const ref = wp.element.useRef<HTMLDivElement>(null);
	const previous = wp.element.useRef<HTMLElement | null>(null);
	wp.element.useLayoutEffect(() => {
		const node = ref.current;
		const frame = node?.closest('.sop-modal');
		if (!issue || waiting || !node || !frame) return;
		const doc = node.ownerDocument;
		const active = doc.activeElement;
		if (
			active &&
			active !== doc.body &&
			active !== doc.documentElement &&
			!frame.contains(active)
		)
			return;
		const controls = Array.from(node.querySelectorAll<HTMLElement>(field)).filter(available);
		const invalid = controls.find((input) => input.matches('[aria-invalid="true"],:invalid'));
		const last = previous.current;
		const target = invalid || (last && controls.includes(last) ? last : controls[0]);
		if (target && target !== active) target.focus();
	}, [issue, waiting]);
	return {
		ref,
		onFocusCapture(event: ReactFocusEvent<HTMLDivElement>) {
			if (event.target.matches(field)) previous.current = event.target;
		},
	};
}

/** WordPress records the launcher when the modal mounts. Focus after that
 * step so the search box itself does not become the focus return target.
 * An asynchronous third-party form must not take focus away from a user
 * who already started navigating the modal. */
export function useDialogFocus(
	type: DialogKind | undefined,
	body: RefObject<HTMLElement | null>,
	ready: boolean,
) {
	// Classic's editor-expand can focus #content_ifr while processing a
	// delayed wpAutoResize command. Keep keyboard input in the foreground
	// dialog, without taking focus from the media library or a later form.
	wp.element.useLayoutEffect(() => {
		const frame = body.current?.closest<HTMLElement>('.sop-modal');
		const doc = frame?.ownerDocument;
		if (!frame || !doc?.querySelector('[data-so-post]') || !window.jQuery) return;
		const owner = window.jQuery(doc);
		let last: HTMLElement | null = null;
		function remember(event: FocusEvent) {
			const next = event.target as HTMLElement | null;
			if (next?.id !== 'content_ifr') last = frame?.contains(next) ? next : null;
		}
		// Entering a visual editor blurs the parent window without a
		// focusin on its iframe. Keep the frame as the return target.
		function rememberFrame() {
			const next = doc?.activeElement;
			if (next instanceof HTMLIFrameElement && next.id !== 'content_ifr')
				last = frame?.contains(next) ? next : null;
		}
		function resized() {
			queueMicrotask(() => {
				// A programmatic focus target (e.g. the first image on a new
				// gallery page) can be outside the normal Tab sequence.
				if (doc?.activeElement?.id !== 'content_ifr' || !last || !canFocus(last)) return;
				// Focusing only the iframe allows keydown but leaves the
				// editable body inactive. Restore TinyMCE's caret and active
				// editor together once the resize has finished.
				if (last instanceof HTMLIFrameElement && last.id.endsWith('_ifr')) {
					const editor = window.tinymce?.get(last.id.slice(0, -4));
					if (editor?.initialized && editor.getWin?.() === last.contentWindow)
						return editor.focus();
				}
				last.focus({ preventScroll: true });
			});
		}
		doc.addEventListener('focusin', remember, true);
		doc.defaultView?.addEventListener('blur', rememberFrame);
		owner.on('wp-window-resized.soPanelsFocus', resized);
		return () => {
			last = null;
			doc.removeEventListener('focusin', remember, true);
			doc.defaultView?.removeEventListener('blur', rememberFrame);
			owner.off('wp-window-resized.soPanelsFocus', resized);
		};
	}, [body]);
	wp.element.useLayoutEffect(() => {
		const node = body.current;
		const frame = node?.closest('.sop-modal');
		if (!type || !node || !frame || node.ownerDocument.activeElement !== frame) return;
		let inside: HTMLElement = node;
		let selector: string;
		switch (type) {
			case 'widgets':
				selector = '.sop-search input';
				break;
			case 'prebuilt':
				selector = '.sop-search input, textarea[data-so-paste]';
				break;
			case 'history':
				selector = '.sop-history__list [aria-pressed="true"]';
				break;
			case 'builder':
				selector = '.sop-toolbar button';
				break;
			case 'widget':
				inside = node.querySelector<HTMLElement>('.sop-widget-form:not([hidden])') || node;
				selector = field;
				break;
			case 'row':
			case 'cell':
			case 'move':
				selector = field;
				break;
			default:
				return;
		}
		const first = Array.from(inside.querySelectorAll<HTMLElement>(selector)).find(available);
		first?.focus({ preventScroll: true });
	}, [type, body, ready]);
}

/** A top-level WordPress modal can obscure focus inside the Gutenberg iframe.
 * Keep any valid intervening focus, including focus in a newer dialog. */
export function canReturn(node: HTMLElement, previous?: HTMLElement) {
	if (!node.isConnected || !available(node)) return false;
	let doc = node.ownerDocument;
	let child: Element | null = previous ?? null;
	while (true) {
		const active = doc.activeElement;
		if (active && active !== doc.body && active !== doc.documentElement && active !== child)
			return false;
		child = doc.defaultView?.frameElement ?? null;
		if (!child) return true;
		doc = child.ownerDocument;
	}
}

export function historyFocus(trigger: HTMLButtonElement) {
	if (trigger.ownerDocument.activeElement !== trigger) return;
	requestAnimationFrame(() => {
		if (!trigger.disabled) return;
		const next = trigger.parentElement?.querySelector<HTMLElement>('[data-so-history]:enabled');
		// Chromium blurs a disabled button after the first animation frame.
		if (next && canReturn(next, trigger)) next.focus({ preventScroll: true });
	});
}

export function revealFocus(control: Element) {
	if (!control.isConnected || control.ownerDocument.activeElement !== control) return;
	const item = control.closest('.sop-card, .sop-row-heading, .sop-column-head') || control;
	item.scrollIntoView({ block: 'nearest', inline: 'nearest', behavior: 'instant' });
}

function index(item: HTMLElement) {
	const { soWidgetIndex, soColumnIndex, soRowIndex } = item.dataset;
	return Number(soWidgetIndex ?? soColumnIndex ?? soRowIndex);
}

// Capture the item and its list while the dialog launcher is still attached.
// React keeps that item for a reorder, but remounts it in a different list.
function locationOf(control: HTMLElement, board: Element) {
	const item = control.closest<HTMLElement>(
		'[data-so-widget-index], [data-so-column-index], [data-so-row-index]',
	);
	const list = item?.parentElement;
	return { control, board, item, list, position: item && index(item) };
}

function afterRemoval({ board, item, list, position }: ReturnType<typeof locationOf>) {
	if (!item || !list || position === null || !board.isConnected) return;
	const key = item.dataset.soFocusKey;
	const widget = item.matches('.sop-card');
	const [container, selector] = widget
		? ['.sop-card', '.sop-card-main:enabled']
		: item.matches('.sop-column')
			? ['.sop-column', '.sop-column-head button:enabled']
			: ['.sop-row', '.sop-row-heading .sop-row-label:enabled'];
	const moved = key && board.querySelector('[data-so-focus-key="' + CSS.escape(key) + '"]');
	const button = moved && moved.querySelector<HTMLElement>(selector);
	if (button && available(button)) return button;
	if (!list.isConnected) return;
	// Prefer the following item, then the preceding one, then the empty
	// column's Add widget button. Stay inside this editor, including Live.
	const items = Array.from(list.querySelectorAll<HTMLElement>(':scope > ' + container));
	const nearby = [...items.slice(position), ...items.slice(0, position).reverse()];
	for (const next of nearby) {
		const button = next.querySelector<HTMLElement>(selector);
		if (button && available(button)) return button;
	}
	if (widget) return list.parentElement?.querySelector<HTMLElement>('.sop-add-widget:enabled');
}

/** Live Editor replaces the launcher. Gutenberg also replaces the preview
 * when entering the board. Older WordPress versions return focus to the
 * canvas iframe without restoring the control inside it. */
export function useBoardFocus(
	root: RefObject<HTMLElement | null>,
	live: boolean,
	preview: boolean,
	dialog: boolean,
) {
	const before = wp.element.useRef({ live, preview, dialog });
	const launcher = wp.element.useRef<ReturnType<typeof locationOf> | null>(null);
	// WordPress 5.9 removes aria-hidden from the editor during the modal's
	// passive cleanup. A layout effect can precede that cleanup in WebKit.
	wp.element.useEffect(() => {
		const previous = before.current;
		before.current = { live, preview, dialog };
		const closedLive = previous.live && !live;
		const switchedView = previous.preview !== preview;
		const origin = previous.dialog && !dialog ? launcher.current : null;
		if (dialog || (!origin && !closedLive && !switchedView)) return;
		const frame = requestAnimationFrame(() => {
			const board = root.current;
			if (!board) return;
			const owner = origin?.board.isConnected ? origin.board : board;
			const button =
				(origin?.control.isConnected && available(origin.control) && origin.control) ||
				(origin && afterRemoval(origin)) ||
				(closedLive && board.querySelector<HTMLElement>('[data-so-live]:enabled')) ||
				owner.querySelector<HTMLElement>('.sop-preview-edit, .sop-toolbar button:enabled');
			if (button && canReturn(button)) button.focus({ preventScroll: true });
			if (
				button &&
				origin?.item &&
				(button !== origin.control || index(origin.item) !== origin.position)
			)
				revealFocus(button);
		});
		return () => cancelAnimationFrame(frame);
	}, [root, live, preview, dialog]);
	return (event: ReactFocusEvent<HTMLElement>) => {
		if (dialog) return;
		const owner = event.target.closest('.sop-builder');
		if (
			owner &&
			(owner === root.current || (live && owner.classList.contains('sop-live-editor')))
		)
			launcher.current = locationOf(event.target, owner);
	};
}
