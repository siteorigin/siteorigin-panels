import { accountId as user, storageKey } from './config.ts';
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
