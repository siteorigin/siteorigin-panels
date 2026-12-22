import { fields, record, type Data } from './layout.ts';

function present(value: unknown) {
	if (!value || value === '0') return false;
	return typeof value !== 'object' || !!Object.keys(value).length;
}

function enabled(value: unknown) {
	return present(value) && value !== 'false' && value !== 'off' && value !== 'no';
}

function active(group: unknown) {
	const settings = fields(group);
	return enabled(settings.enabled ?? settings.state ?? group);
}

function roleRule(settings: Data) {
	const roles = fields(settings.toggle_user_role);
	return (
		present(roles.roles ?? settings.toggle_user_role_roles) && active(settings.toggle_user_role)
	);
}

function scheduling(toggle: unknown) {
	if (toggle == null) return true;
	if (typeof toggle !== 'object') return enabled(toggle);
	const group = fields(toggle);
	return enabled(group.enabled ?? group.state ?? true);
}

function dateRule(settings: Data) {
	if (!scheduling(settings.toggle_scheduling)) return false;
	const dates = fields(settings.toggle_scheduling);
	return ['toggle_date_from', 'toggle_date_to'].some((key) =>
		present(settings['toggle_scheduling_' + key] ?? dates[key] ?? settings[key]),
	);
}

/** Keep in sync with Audience::conditional. Screen sizes and animations
 * apply to the presentation. Account, role and date rules affect readers. */
export function conditional(options: unknown) {
	if (!options || typeof options !== 'object') return false;
	const settings = fields(options);
	return (
		enabled(settings.disable_logged_in) ||
		enabled(settings.disable_logged_out) ||
		enabled(settings.disable_row) ||
		enabled(settings.disable_widget) ||
		roleRule(settings) ||
		dateRule(settings)
	);
}

/** WordPress can also hide a block without Premium. Only boolean false
 * removes the block entirely. A viewport map affects presentation. Project
 * Hide onto the same rule used by copy and move, never into saved settings. */
function hidden(attributes?: Data | null) {
	return record(attributes?.metadata) && attributes.metadata.blockVisibility === false;
}

export function blockAudience(attributes?: Data | null) {
	return hidden(attributes) ? { disable_widget: true } : attributes?.siteoriginPremium;
}

/** The editor identifies saved display rules even when the add-on is
 * inactive. Do not include role names, dates or rules from nested content. */
export function visibility(...sources: unknown[]) {
	const flags = new Set<
		'all' | 'desktop' | 'tablet' | 'mobile' | 'in' | 'out' | 'roles' | 'schedule'
	>();
	for (const source of sources) {
		if (!source || typeof source !== 'object') continue;
		const style = fields(source);
		if (enabled(style.disable_row) || enabled(style.disable_widget)) flags.add('all');
		for (const screen of ['desktop', 'tablet', 'mobile'] as const)
			if (enabled(style['disable_' + screen])) flags.add(screen);
		if (enabled(style.disable_logged_in)) flags.add('in');
		if (enabled(style.disable_logged_out)) flags.add('out');
		if (roleRule(style)) flags.add('roles');
		if (dateRule(style)) flags.add('schedule');
	}
	return flags;
}

/** Scan the exact serialized comments, without invoking block registrations or
 * reserializing a neighbour that belongs to another plugin. */
export function* markers(markup: string) {
	let position = 0;
	while (position < markup.length) {
		const start = markup.indexOf('<!--', position);
		if (start === -1) break;
		const close = markup.indexOf('-->', start + 4);
		if (close === -1) break;
		position = close + 3;
		const text = markup.slice(start + 4, close).trim();
		const match = /^(\/?)wp:([\w-]+(?:\/[\w-]+)?)(?=\s|\/|$)/.exec(text);
		if (!match) continue;
		const single = text.endsWith('/');
		yield {
			start,
			end: position,
			name: match[2],
			closing: !!match[1],
			single,
			header: text.slice(match[0].length, single ? -1 : undefined).trim(),
		};
	}
}

function mayHaveRule(source: string) {
	return (
		source.includes('blockVisibility') ||
		source.includes('siteoriginPremium') ||
		source.includes('\\u')
	);
}

export function restrictedHeader(header: string): 'core' | 'premium' | false {
	if (!mayHaveRule(header)) return false;
	try {
		const attributes = JSON.parse(header);
		if (hidden(attributes)) return 'core';
		return conditional(attributes?.siteoriginPremium) && 'premium';
	} catch {
		return false;
	}
}

/** Layout widgets, repeaters and WordPress blocks may store a second document
 * as a JSON string. Inspect each without modifying it or evaluating markup. */
export function containsAudience(value: unknown, depth = 0): boolean {
	if (depth > 96) return true;
	if (typeof value === 'string') {
		if (/(?:^|[^\[])\[\/?toggle_visibility(?=[\s/\]])[^\]]*\]/i.test(value)) return true;
		if (!value.includes('toggle_') && !value.includes('disable_') && !mayHaveRule(value))
			return false;
		if (/^\s*[\[{"]/.test(value)) {
			try {
				return containsAudience(JSON.parse(value), depth + 1);
			} catch {
				// A widget can contain literal text followed by valid blocks.
			}
		}
		if (value.includes('wp:') && mayHaveRule(value))
			for (const entry of markers(value)) if (restrictedHeader(entry.header)) return true;
		return false;
	}
	if (!value || typeof value !== 'object') return false;
	const data = fields(value);
	if (conditional(data.style) || conditional(blockAudience(data))) return true;
	return Object.values(value).some((item) => containsAudience(item, depth + 1));
}

export function restrictedLayout(value: unknown, settings: unknown) {
	return conditional(settings) || containsAudience(value);
}

type Blocks = {
	getBlockParents?: (id: string) => string[];
	getBlockAttributes?: (id: string) => Data | null | undefined;
};
export function inheritedAudience(blocks: Blocks | undefined, clientId: string) {
	return !!blocks
		?.getBlockParents?.(clientId)
		?.some((id) => conditional(blockAudience(blocks.getBlockAttributes?.(id))));
}

/** Multi-select saved either a list of slugs or a slug-to-slug map. Other
 * records must retain their keys and types when comparing two destinations. */
function roleSelection(roles: unknown) {
	if (!roles || typeof roles !== 'object') return ['stored', roles];
	const entries = Object.entries(roles);
	if (
		entries.some(
			([key, id]) => typeof id !== 'string' || (key !== id && !/^(?:0|[1-9]\d*)$/.test(key)),
		)
	)
		return [
			'stored',
			Object.keys(roles)
				.sort()
				.map((key) => [key, (roles as Data)[key]]),
		];
	return ['slugs', [...new Set(Object.values(roles))].sort()];
}

/** Project only active audience rules. Color, spacing, animation and screen
 * choices may differ between two places with the same readership. */
function rules(value: unknown): string[] {
	if (!conditional(value)) return [];
	const style = fields(value);
	if (enabled(style.disable_row) || enabled(style.disable_widget)) return ['hidden'];
	const result: string[] = [];
	for (const name of ['disable_logged_in', 'disable_logged_out'])
		if (enabled(style[name])) result.push(name);
	const group = fields(style.toggle_user_role);
	const roles = group.roles ?? style.toggle_user_role_roles;
	if (present(roles) && active(style.toggle_user_role)) {
		const mode = group.toggle_display ?? style.toggle_user_role_toggle_display ?? 'show';
		result.push(JSON.stringify(['roles', mode, roleSelection(roles)]));
	}
	if (scheduling(style.toggle_scheduling)) {
		const schedule = fields(style.toggle_scheduling);
		const get = (key: string) =>
			style['toggle_scheduling_' + key] ?? schedule[key] ?? style[key];
		const from = get('toggle_date_from'),
			until = get('toggle_date_to');
		if (present(from) || present(until))
			result.push(
				JSON.stringify([
					'date',
					get('toggle_display') || 'show',
					from || '',
					(from && get('toggle_time_from')) || '',
					until || '',
					(until && get('toggle_time_to')) || '',
				]),
			);
	}
	return result;
}

/** No prompt for equivalent destinations or when the item retains the
 * restriction itself. Different active dates or roles need a human decision. */
export function losesRule(before: unknown[], after: unknown[]) {
	const inherited = before.flatMap(rules);
	if (!inherited.length) return false;
	const remaining = new Set(after.flatMap(rules));
	if (
		remaining.has('hidden') ||
		(remaining.has('disable_logged_in') && remaining.has('disable_logged_out'))
	)
		return false;
	return inherited.some((rule) => !remaining.has(rule));
}
