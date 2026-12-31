import type { WidgetDefinition } from './config.ts';
import { bool, detached, fields, record, string } from './layout.ts';
import { editorFilter } from './hooks.ts';
import { searchCase } from './locale.ts';

type Entry = [string, WidgetDefinition];
type Group = { id: string; label: string; message?: string; members: Set<string> };

export function available(widget?: WidgetDefinition) {
	return (
		record(widget) &&
		!!(string(widget.name) || string(widget.title)) &&
		(widget.installed === undefined || bool(widget.installed))
	);
}

/** A screen may disallow new instances without disabling the registered
 * widget or changing how existing instances are displayed and edited. */
export function widgetVisible(id: string, widget: WidgetDefinition) {
	if (!available(widget)) return false;
	if (wp.hooks?.hasFilter?.('siteorigin.panels.widgetVisible') === false) return true;
	const visible = editorFilter('widgetVisible', true, id, detached(widget));
	return !visible.ok || visible.value !== false;
}

export function names(value: unknown): string[] {
	const raw = Array.isArray(value) ? value : record(value) ? Object.values(value) : [value];
	return Array.from(
		new Set(
			raw
				.filter((item): item is string => typeof item === 'string')
				.map((item) => item.trim())
				.filter(Boolean),
		),
	);
}

export function groupWidgets(
	entries: Entry[],
	registered: unknown,
	recent: string[],
	labels: Record<string, string>,
): Group[] {
	const groups = new Map<string, Set<string>>();
	const all = new Set<string>();
	for (const [id, entry] of entries) {
		if (!available(entry)) continue;
		all.add(id);
		const categories = names(entry.groups);
		if (!categories.length) categories.push(entry.isBundle ? 'siteorigin' : 'wordpress');
		for (const key of categories) {
			if (!groups.has(key)) groups.set(key, new Set());
			groups.get(key)?.add(id);
		}
	}
	const initial: Group = { id: 'all', label: labels.all, members: all };
	const result = [initial];
	const ordered = recent.filter((id) => all.has(id));
	if (ordered.length)
		result.push({ id: 'recent', label: labels.recent, members: new Set(ordered) });
	const taken = new Set<string>();
	if (record(registered) || Array.isArray(registered)) {
		for (const [id, tab] of Object.entries(registered)) {
			if (!record(tab) || !string(tab.title).trim()) continue;
			const filter = fields(tab.filter);
			const requested = names(filter.groups);
			const label = string(tab.title);
			const message = string(tab.message);
			if (
				filter.installed !== false &&
				!requested.length &&
				(filter.groups === '' || id === 'all')
			) {
				initial.label = label;
				initial.message = message;
				continue;
			}
			const members = new Set<string>();
			if (filter.installed !== false) {
				if (!requested.length) all.forEach((item) => members.add(item));
				for (const tag of requested) {
					groups.get(tag)?.forEach((item) => members.add(item));
					// Early Page Builder releases used a separate group for
					// bundled Layout, Post Loop and Post Content widgets.
					if (tag === 'panels')
						all.forEach((item) => {
							if (item.startsWith('SiteOrigin_Panels_')) members.add(item);
						});
				}
			}
			if (!members.size && !message) continue;
			if (requested.length === 1 && members.size) taken.add(requested[0]);
			result.push({ id: 'tab:' + id, label, message, members });
		}
	}
	for (const [tag, members] of groups) {
		if (taken.has(tag)) continue;
		const label = Object.prototype.hasOwnProperty.call(labels, tag)
			? labels[tag]
			: tag.replace(/[-_]/g, ' ');
		result.push({ id: 'group:' + tag, label, members });
	}
	return result;
}

export function searchWords(text: string) {
	// Fold dotted and dotless I in the editor language before removing
	// combining marks, otherwise both capital letters become the same key.
	return searchCase(text)
		.normalize('NFKD')
		.replace(/\p{M}/gu, '')
		.replace(/[-_/\\]/g, ' ')
		.trim()
		.split(/\s+/);
}

/** The first result row sits immediately below the search field (-1).
 * A shorter final row may have no item in the current column. */
export function choiceIndex(
	key: string,
	index: number,
	count: number,
	width: number,
	rtl: boolean,
) {
	if (width < 1 || index < 0 || index >= count) return;
	if (key === 'Home') return 0;
	if (key === 'End') return count - 1;
	if (key === 'ArrowUp') return Math.max(-1, index - width);
	const row = Math.floor(index / width);
	if (key === 'ArrowDown')
		return (row + 1) * width < count ? Math.min(count - 1, index + width) : index;
	if (key !== 'ArrowLeft' && key !== 'ArrowRight') return;
	const next = index + ((key === 'ArrowLeft') === rtl ? 1 : -1);
	return next < count && Math.floor(next / width) === row ? next : index;
}

export function plainLabel(input: unknown) {
	return (
		string(input)
			// Leave arithmetic alone and skip greater-than signs in quoted
			// attributes. Card text never needs to become a live DOM subtree.
			.replace(/<\/?[a-z!?](?:[^<>"']|"[^"]*"|'[^']*')*>/gi, ' ')
			.replace(/\s+/g, ' ')
			.trim()
	);
}

/** Card subtitles summarize explicitly chosen fields. Never search opaque
 * settings or a nested layout for arbitrary strings. */
export function caption(data: Record<string, unknown>, spec?: WidgetDefinition) {
	if (spec?.panels_title === false) return '';
	const requested = names(spec?.panels_title);
	const candidates = requested.length
		? requested
		: ['title', 'text', 'content', 'headline.text', 'alt'];
	function value(item: Record<string, unknown>) {
		for (const field of candidates) {
			let current: unknown = item;
			const keys = Object.prototype.hasOwnProperty.call(item, field)
				? [field]
				: field.split('.');
			for (const key of keys) {
				current =
					record(current) && Object.prototype.hasOwnProperty.call(current, key)
						? current[key]
						: undefined;
			}
			const text = plainLabel(string(current).replace(/<!--[\s\S]*?-->/g, ' '));
			if (!text) continue;
			if (text.length <= 160) return text;
			// Descriptions are decoded once at display time. Stop at a whole
			// character or entity, including when the last symbol is an emoji.
			return (
				text.match(
					/^(?:&(?:#\d{1,8}|#x[\da-f]{1,8}|[a-z][a-z\d]{1,31});|.){1,160}/iu,
				)?.[0] || ''
			);
		}
		return '';
	}
	const top = value(data);
	if (top || !bool(spec?.panels_title_check_sub_fields)) return top;
	const queue: unknown[] = [data];
	for (let i = 0; i < queue.length; i++) {
		const current = queue[i];
		if (record(current)) {
			const text = value(current);
			if (text) return text;
		}
		if (!Array.isArray(current) && !record(current)) continue;
		for (const [key, child] of Object.entries(current)) {
			if (queue.length >= 256) break;
			if (
				!/^(?:_|panels_(?:info|data)$|extended_widget_opts$|acf$|style$|so_sidebar)/.test(
					key,
				) &&
				(record(child) || Array.isArray(child))
			)
				queue.push(child);
		}
	}
	return '';
}
