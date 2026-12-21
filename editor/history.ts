import type { Page } from './layout.ts';

type Entry = { page: Page; label: string; when: number; group?: string };
export type History = { entries: Entry[]; cursor: number };
export const MAX_ENTRIES = 80;

export function start(page: Page): History {
	return { entries: [{ page, label: '', when: Date.now() }], cursor: 0 };
}
export function current(history: History): Page {
	return history.entries[history.cursor].page;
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
	if (
		history.cursor > 0 &&
		group &&
		group === tail.group &&
		when - tail.when < 750 &&
		history.cursor === history.entries.length - 1
	)
		entries.pop();
	entries.push({ page, label, group, when });
	if (entries.length > MAX_ENTRIES) entries.splice(1, entries.length - MAX_ENTRIES);
	return { entries, cursor: entries.length - 1 };
}
export function jump(history: History, index: number): History {
	if (
		!Number.isInteger(index) ||
		index < 0 ||
		index >= history.entries.length ||
		index === history.cursor
	)
		return history;
	return { ...history, cursor: index };
}
export function restore(history: History, index: number, label: string): History {
	const target = jump(history, index);
	return target === history ? history : commit(history, current(target), label);
}
