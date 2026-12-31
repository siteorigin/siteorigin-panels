import { blockAudience, conditional, markers, restrictedHeader } from './audience.ts';
import type { LayoutOrder } from './collections.ts';
import { fields, record, type Data } from './layout.ts';

const layout = 'siteorigin-panels/layout-block';
const limit = 16 * 1024 * 1024;
type Block = {
	name: string;
	clientId: string;
	attributes?: Data & { ref?: number };
	innerBlocks?: Block[];
};
type Slot = { start: number; end: number; ref: number; blocked: boolean };
type Replacement = Slot & { content: string };

// WordPress 6.6 supported these core bindings before it exposed the list
// through the block editor settings.
const coreFields: Record<string, string[]> = {
	'core/paragraph': ['content'],
	'core/heading': ['content'],
	'core/button': ['url', 'text', 'linkTarget', 'rel'],
	'core/image': ['id', 'url', 'title', 'alt'],
};

/** A synced instance can replace individual headings or links without
 * changing the source pattern. Only explicit pattern bindings participate. */
function overrides(
	blocks: Block[],
	content: unknown,
	supported: Record<string, string[]>,
): Block[] {
	if (!record(content)) return blocks;
	return blocks.map((block) => {
		if (block.name === 'core/block' || block.name === layout) return block;
		const metadata = fields(block.attributes?.metadata);
		const bindings = fields(metadata.bindings);
		const label = metadata.name;
		const options = block.name.startsWith('core/') ? supported[block.name] : undefined;
		let attributes = block.attributes;
		if (
			Array.isArray(options) &&
			typeof label === 'string' &&
			label &&
			Object.prototype.hasOwnProperty.call(content, label)
		) {
			const values = fields(content[label]);
			for (const key of options) {
				if (!Object.prototype.hasOwnProperty.call(values, key)) continue;
				const binding = fields(key in bindings ? bindings[key] : bindings.__default);
				const value = values[key];
				if (
					binding.source !== 'core/pattern-overrides' ||
					!['string', 'number', 'boolean'].includes(typeof value)
				)
					continue;
				attributes = { ...attributes, [key]: value };
			}
		}
		const innerBlocks = block.innerBlocks?.length
			? overrides(block.innerBlocks, content, supported)
			: block.innerBlocks;
		return attributes === block.attributes && innerBlocks === block.innerBlocks
			? block
			: { ...block, attributes, innerBlocks };
	});
}

function references(markup: string) {
	const positions: Slot[] = [];
	let depth = 0;
	const blocked: string[] = [];
	for (const token of markers(markup)) {
		if (token.name === layout) {
			if (!token.single) depth = Math.max(0, depth + (token.closing ? -1 : 1));
			continue;
		}
		if (depth) continue;
		// Compare the saved ancestor too. The editor may be migrating its
		// attributes, or a provider may still be analyzing an older copy.
		if (!token.single) {
			if (token.closing) {
				if (blocked[blocked.length - 1] === token.name) blocked.pop();
			} else if (blocked.length || restrictedHeader(token.header)) blocked.push(token.name);
			continue;
		}
		if (!['block', 'core/block'].includes(token.name)) continue;
		const ref = JSON.parse(token.header || '{}')?.ref;
		if (Number.isSafeInteger(ref) && ref > 0)
			positions.push({
				start: token.start,
				end: token.end,
				ref,
				blocked: !!blocked.length || !!restrictedHeader(token.header),
			});
	}
	return positions;
}

function splice(markup: string, refs: Replacement[]) {
	let offset = 0;
	const result: string[] = [];
	for (const item of refs) {
		result.push(markup.slice(offset, item.start), item.content);
		offset = item.end;
	}
	result.push(markup.slice(offset));
	return result.join('');
}

/** A provider can substitute the whole post at each unresolved reference.
 * Confirm every character of that exact result before using the original
 * source. Never deduplicate repeated paragraphs or arbitrary filter output. */
function repeated(input: string, source: string, refs: Replacement[]) {
	if (input.length <= source.length || !refs.length) return false;
	let cursor = 0;
	let offset = 0;
	let inserted = false;
	for (const ref of refs) {
		const prefix = source.slice(offset, ref.start);
		if (!input.startsWith(prefix, cursor)) return false;
		cursor += prefix.length;
		if (input.startsWith(source, cursor)) {
			inserted = true;
			cursor += source.length;
		} else if (input.startsWith(source.slice(ref.start, ref.end), cursor)) {
			cursor += ref.end - ref.start;
		} else if (ref.content && input.startsWith(ref.content, cursor)) {
			cursor += ref.content.length;
		} else return false;
		offset = ref.end;
	}
	return inserted && input.slice(cursor) === source.slice(offset);
}

/** Controlled pattern content lives in its own block list. Read the same
 * children that WordPress displays, including unsaved overrides. The actual
 * post keeps its references. Neither projection writes to an entity. */
export function patternContent(
	source: string,
	tree: Block[],
	children: (id: string) => Block[],
	serialize: (blocks: Block[]) => string,
	supported: Record<string, string[]> = coreFields,
	order?: (id: string) => LayoutOrder | undefined,
	available?: (ref: number) => boolean,
) {
	if (source.length > limit || !/<!--\s*wp:(?:core\/)?block(?=\s|\/)/.test(source)) return;
	const ids: string[] = [];
	const positions: (number | LayoutOrder)[] = [];
	const watches = new Map<string, Block[]>();
	const decisions = new Map<number, boolean>();
	function permitted(ref: number) {
		if (!available) return true;
		if (!decisions.has(ref)) decisions.set(ref, available(ref));
		return decisions.get(ref);
	}
	let remaining = limit - source.length;
	let ordinal = 0;
	function project(markup: string, items: Block[], ancestors: number[]) {
		const slots = references(markup);
		const edits: Replacement[] = [];
		function visit(nodes: Block[], restricted = false) {
			for (const block of nodes) {
				if (block.name === layout) {
					ids.push(block.clientId);
					positions.push(ancestors.length ? (order?.(block.clientId) ?? -1) : ordinal++);
					continue;
				}
				const hidden = restricted || conditional(blockAudience(block.attributes));
				const ref = block.attributes?.ref;
				if (block.name !== 'core/block' || typeof ref !== 'number' || ref <= 0) {
					if (block.innerBlocks?.length) visit(block.innerBlocks, hidden);
					continue;
				}
				const slot = slots[edits.length];
				if (!slot || slot.ref !== ref) throw Error('Pattern order');
				let content = '';
				if (
					!hidden &&
					!slot.blocked &&
					!ancestors.includes(ref) &&
					ancestors.length < 24 &&
					permitted(ref)
				) {
					const list = children(block.clientId);
					watches.set(block.clientId, list);
					if (list.length) {
						const rendered = overrides(list, block.attributes?.content, supported);
						const raw = serialize(rendered);
						remaining -= raw.length;
						if (remaining < 0) throw Error('Pattern size');
						content = project(raw, rendered, [...ancestors, ref]).body;
					} else content = markup.slice(slot.start, slot.end);
				}
				edits.push({ ...slot, content });
			}
		}
		visit(items);
		if (edits.length !== slots.length) throw Error('Pattern count');
		return { body: splice(markup, edits), edits };
	}

	try {
		const { body, edits } = project(source, tree, []);
		if (!edits.length) return;
		return {
			body,
			ids,
			positions,
			observed: decisions.size,
			withheld: Array.from(decisions.values()).includes(false),
			current() {
				// The pattern record can change before the controlled tree.
				for (const [ref, approved] of decisions)
					if (available?.(ref) !== approved) return false;
				for (const [id, list] of watches) if (children(id) !== list) return false;
				return true;
			},
			expand(markup: string) {
				if (markup === source || markup === body || repeated(markup, source, edits))
					return body;
				// Respect other plugins' edits around these exact references.
				try {
					const slots = references(markup);
					if (
						slots.length === edits.length &&
						slots.every(
							(slot, i) =>
								slot.blocked === edits[i].blocked &&
								markup.slice(slot.start, slot.end) ===
									source.slice(edits[i].start, edits[i].end),
						)
					)
						return splice(
							markup,
							slots.map((slot, i) => ({ ...slot, content: edits[i].content })),
						);
				} catch {
					// Foreign partial block comments are left intact.
				}
				return markup;
			},
		};
	} catch {
		// Stale control lists, malformed comments and unregistered blocks
		// must not interfere with analysis of the enclosing page.
		return;
	}
}
