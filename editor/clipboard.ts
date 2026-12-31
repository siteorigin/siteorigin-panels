import { accountId as user, storageKey } from './config.ts';
import { layoutControls, matchesShortcut } from './focus.ts';
import { LayoutError } from './layout.ts';
import { encode, MAX_BYTES, unpack } from './transfer.ts';

let local: { key: string; until: number; value: string } | undefined;
const ttl = 60 * 60 * 1000;

function key() {
	return storageKey('clipboard');
}

/** Keep a bounded copy in this tab for navigation between posts, scoped to
 * the logged-in WordPress account and the current site on a multisite. */
function retain(value: string): 'tab' | 'editor' {
	const until = Date.now() + ttl;
	local = { key: key(), until, value };
	try {
		if (user()) {
			sessionStorage.removeItem(key());
			if (value.length <= MAX_BYTES) {
				sessionStorage.setItem(key(), JSON.stringify({ until, value }));
				return 'tab';
			}
		}
	} catch {
		/* The in-memory clipboard still works without storage. */
	}
	return 'editor';
}

/** Integrations can stage a transfer while the destination pane is closed.
 * Leave the existing copy intact if the new item cannot be reviewed. */
export function stageTransfer(text: string) {
	if (typeof text !== 'string') throw new LayoutError('clipboard');
	if (!unpack(text).page.rows.length) throw new LayoutError('clipboard');
	return retain(text);
}

export function clipboardLimit(reason: unknown) {
	if (reason instanceof LayoutError && reason.message === 'size')
		return wp.i18n.__(
			'Page Builder accepts clipboard items up to 16 MiB.',
			'siteorigin-panels',
		);
}

export async function copy(item: Parameters<typeof encode>[0]) {
	const value = encode(item);
	// The encoded envelope can exceed the limit even for a valid document.
	// Verify the actual paste path before replacing either clipboard.
	const scope = stageTransfer(value);
	try {
		await navigator.clipboard.writeText(value);
		return 'system';
	} catch {
		return scope;
	}
}

export function copied() {
	if (local?.key === key() && local.until > Date.now()) return local.value;
	local = undefined;
	try {
		if (!user()) return '';
		const raw = sessionStorage.getItem(key());
		if (!raw) return '';
		const item = JSON.parse(raw);
		if (
			typeof item?.value === 'string' &&
			item.value.length <= MAX_BYTES &&
			Number(item.until) > Date.now()
		)
			return item.value as string;
		sessionStorage.removeItem(key());
	} catch {
		/* Treat unreadable data as an empty clipboard. */
	}
	return '';
}

export function previousCopy() {
	try {
		if (!user()) return '';
		const raw = localStorage.getItem('panels_clipboard_' + user());
		if (raw && raw.length <= MAX_BYTES) return raw;
	} catch {
		/* Old local storage is optional and never changed on import. */
	}
	return '';
}

export function discardCopied() {
	local = undefined;
	try {
		if (user()) sessionStorage.removeItem(key());
	} catch {
		/* A blocked tab store has no accessible item. */
	}
}

const changeBlocks = [
	'remove',
	'duplicate',
	'move-up',
	'move-down',
	'insert-before',
	'insert-after',
	'group',
	'paste-styles',
];

/** WordPress treats a focused button as a selection of the entire block.
 * In WordPress 5.9 even a cancelled Cut removes it. Intercept bubbling
 * only while a Layout control owns focus. Leave native text selections,
 * the block wrapper and List View alone. */
export function useBlockControls() {
	const registry = wp.data.useRegistry();
	const ref = wp.element.useRef<HTMLDivElement>(null);
	wp.element.useLayoutEffect(() => {
		const root = ref.current;
		if (!root) return;
		const body = root.ownerDocument.body;
		const events = ['copy', 'cut', 'paste'] as const;
		function control(active = body.ownerDocument.activeElement) {
			if (
				active?.matches(layoutControls) &&
				active.closest(
					'[data-so-layout-owner], [data-so-editor="field"], [data-so-dialog]',
				) === root
			)
				return active;
		}
		// In core's narrow canvas, focusing the first selected block adds
		// a toolbar above the iframe. If focus moves on mousedown, the
		// corresponding mouseup can hit the previous block instead. Defer
		// only the button's focus until a real click reaches that button.
		let pressed: HTMLButtonElement | null = null;
		function press(event: MouseEvent) {
			pressed = null;
			if (
				event.defaultPrevented ||
				event.button !== 0 ||
				event.ctrlKey ||
				event.metaKey ||
				event.shiftKey ||
				event.altKey ||
				!window.matchMedia('(max-width: 782px)').matches ||
				registry.select('core/block-editor').getBlockSelectionStart?.()
			)
				return;
			const button = (event.target as Element)?.closest?.('button');
			if (!button || !control(button)) return;
			pressed = button;
			event.preventDefault();
		}
		function focusPressed(event: MouseEvent) {
			const button = pressed;
			pressed = null;
			if (
				button &&
				event.detail &&
				!event.defaultPrevented &&
				button.contains(event.target as Node)
			)
				button.focus({ preventScroll: true });
		}
		function isolate(event: ClipboardEvent) {
			const active = control();
			if (!active) return release();
			// Browsers can dispatch to the owning body instead of the
			// button. Do not suppress another control's own event.
			const target = event.target as Node | null;
			if (active.contains(target) || target?.contains(active)) event.stopPropagation();
		}
		// The writing canvas handles native keydown before React sees it.
		// With a multi-selection even Enter can replace several blocks.
		// Keep the browser's default action so Enter still clicks a button.
		function keys(event: KeyboardEvent) {
			const active = control();
			if (!active?.contains(event.target as Node) || event.defaultPrevented) return;
			if (
				((['Enter', 'Delete', 'Backspace'].includes(event.key) ||
					(event.key.length === 1 && !event.metaKey && !event.ctrlKey)) &&
					registry.select('core/block-editor').hasMultiSelection?.()) ||
				changeBlocks.some((name) => matchesShortcut(event, 'core/block-editor/' + name))
			)
				event.stopPropagation();
		}
		function watch() {
			if (control()) for (const name of events) body.addEventListener(name, isolate);
		}
		function release() {
			for (const name of events) body.removeEventListener(name, isolate);
		}
		root.addEventListener('focusin', watch);
		root.addEventListener('focusout', release);
		root.addEventListener('keydown', keys);
		if (body.ownerDocument.defaultView?.frameElement?.matches('iframe[name="editor-canvas"]')) {
			root.addEventListener('mousedown', press);
			root.addEventListener('click', focusPressed, true);
		}
		watch();
		return () => {
			release();
			root.removeEventListener('focusin', watch);
			root.removeEventListener('focusout', release);
			root.removeEventListener('keydown', keys);
			root.removeEventListener('mousedown', press);
			root.removeEventListener('click', focusPressed, true);
		};
	}, [registry]);
	return ref;
}
