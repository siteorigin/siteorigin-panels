import { config, legacy } from './config.ts';
import { encode, MAX_BYTES } from './transfer.ts';

let local: { key: string; until: number; value: string } | undefined;
const ttl = 60 * 60 * 1000;

function user() {
	const id = Number(legacy().user);
	return Number.isSafeInteger(id) && id > 0 ? id : 0;
}
function key() {
	return (
		'siteorigin.panels.clipboard.' +
		user() +
		'.' +
		new URL(config.ajaxUrl, location.href).pathname
	);
}

/** Keep a bounded copy in this tab for navigation between posts, scoped to
 * the logged-in WordPress account and the current site on a multisite. */
export async function copy(item: Parameters<typeof encode>[0]) {
	const value = encode(item);
	const until = Date.now() + ttl;
	local = { key: key(), until, value };
	let saved = false;
	try {
		if (user()) {
			sessionStorage.removeItem(key());
			if (value.length <= MAX_BYTES) {
				sessionStorage.setItem(key(), JSON.stringify({ until, value }));
				saved = true;
			}
		}
	} catch {
		/* The in-memory clipboard still works without storage. */
	}
	try {
		await navigator.clipboard.writeText(value);
		return 'system';
	} catch {
		return saved ? 'tab' : 'editor';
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
