import { decode, record, withStoredOrder, type Page } from './layout.ts';
import { orderHint } from './collections.ts';

type Entry = { id: symbol; page: Page; label: string; when: number; group?: string };
export type History = { entries: Entry[]; cursor: number; merged?: boolean };
export const MAX_ENTRIES = 80;

export function start(page: Page): History {
	return { entries: [{ id: Symbol(), page, label: '', when: Date.now() }], cursor: 0 };
}
export function current(history: History): Page {
	return history.entries[history.cursor].page;
}

/** A Gutenberg undo often passes the same object back to the block. Its
 * entry may have shifted after trimming or disappeared on a new branch.
 * Check the value too, since an extension can change the published object. */
export function findSnapshot(
	{ entries, cursor }: History,
	matches: (page: Page) => boolean,
	hint?: symbol,
) {
	const published = hint ? entries.findIndex((entry) => entry.id === hint) : -1;
	const candidates = new Set([published, cursor - 1, cursor + 1]);
	for (const index of candidates)
		if (entries[index] && matches(entries[index].page)) return index;
	return entries.findIndex((entry, index) => !candidates.has(index) && matches(entry.page));
}

/** Refresh the current source and its undo steps without creating an edit
 * or assigning the same order to an imported or replaced layout. */
export function receiveOrder(
	history: History,
	value: unknown,
	hint: unknown,
	owner = current(history),
) {
	const original = owner.original;
	const order = orderHint(hint);
	if (!original || !order) return history;
	const source = decode(value);
	if (!record(source)) return history;
	let updated = false;
	const entries = history.entries.map((entry) => {
		if (entry.page.original !== original) return entry;
		const page = withStoredOrder(entry.page, source, order);
		if (page === entry.page) return entry;
		updated = true;
		return { ...entry, page };
	});
	return updated ? { ...history, entries } : history;
}

// Persistent entries share every unchanged branch. Keep the first snapshot
// independently reachable even after trimming the oldest undo steps.
export function commit(
	history: History,
	page: Page,
	label: string,
	group?: string,
	when = Date.now(),
): History {
	if (current(history) === page) return history;
	const entries = history.entries.slice(0, history.cursor + 1);
	const tail = entries[history.cursor];
	const merged = !!(
		history.cursor > 0 &&
		group &&
		group === tail.group &&
		when - tail.when < 750 &&
		history.cursor === history.entries.length - 1
	);
	if (merged) entries.pop();
	entries.push({ id: Symbol(), page, label, group, when });
	if (entries.length > MAX_ENTRIES) entries.splice(1, entries.length - MAX_ENTRIES);
	return { entries, cursor: entries.length - 1, merged };
}
export function jump(history: History, index: number): History {
	if (
		!Number.isInteger(index) ||
		index < 0 ||
		index >= history.entries.length ||
		index === history.cursor
	)
		return history;
	return { entries: history.entries, cursor: index };
}
export function restore(history: History, index: number, label: string): History {
	const target = jump(history, index);
	return target === history ? history : commit(history, current(target), label);
}
