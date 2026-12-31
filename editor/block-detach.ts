import { visibility } from './audience.ts';
import { boundary, orderForRecord, referenceRecord } from './block-order.ts';
import { copyOrder, selfContained } from './copy-order.ts';
import { encodedLike, fields, portable, readStored, record, type Data } from './layout.ts';

const layout = 'siteorigin-panels/layout-block';
type Block = {
	clientId: string;
	name: string;
	attributes: Data;
	innerBlocks?: Block[];
};
type Reference = {
	block: Block;
	parent: string;
	siblings: string[];
	children: Block[];
	nested?: boolean;
};
type Store = {
	getBlocksByName?: (name: string) => string[];
	getBlockParents: (id: string) => string[];
	areInnerBlocksControlled?: (id: string) => boolean;
	getClientIdsWithDescendants: () => string[];
	getBlock: (id: string) => Block | null;
	getBlocks: (id: string) => Block[];
	getBlockName: (id: string) => string;
	getBlockRootClientId: (id: string) => string | null;
	getBlockOrder: (id: string) => string[];
};
type Entities = Parameters<typeof referenceRecord>[2];
type Changes = Record<string, Data>;

/** WordPress replaces a pattern with cloned children, or a template part
 * with its existing children. In 5.9 Convert to regular blocks reparses
 * its source, so check the entire serialized value in those editors. */
function matchingChildren(
	source: Block[],
	inserted: Block[],
	layouts: Block[],
	reparsed: boolean,
): boolean {
	return (
		source.length === inserted.length &&
		source.every((before, index) => {
			const after = inserted[index];
			if (!after || before.name !== after.name) return false;
			// Controlled lists are empty in getBlock(). Check the identity of
			// the child reference itself, never another pattern in the same slot.
			if (before.name === 'core/block' && before.attributes.ref !== after.attributes.ref)
				return false;
			if (
				before.name === 'core/template-part' &&
				(before.attributes.slug !== after.attributes.slug ||
					before.attributes.theme !== after.attributes.theme)
			)
				return false;
			if (before.name === layout) {
				const data = before.attributes.panelsData;
				if (before.attributes.builder_id !== after.attributes.builder_id) return false;
				const current = after.attributes.panelsData;
				if (
					data !== current &&
					(!reparsed || JSON.stringify(data) !== JSON.stringify(current))
				)
					return false;
				layouts.push(after);
			}
			return matchingChildren(
				before.innerBlocks || [],
				after.innerBlocks || [],
				layouts,
				reparsed,
			);
		})
	);
}

/** A restriction on a single Layout can travel with the copy. Distinct
 * gates on the two levels cannot in general be collapsed into one. */
function inherit(source: Data, children: Block[], changes: Changes) {
	const rule = fields(source.metadata).blockVisibility;
	const premium = fields(source.siteoriginPremium);
	const guarded = visibility(premium).size > 0;
	if (!guarded && (rule === undefined || rule === true)) return true;
	const child = children[0];
	if (children.length !== 1 || child.name !== layout) return false;
	const attrs = child.attributes;
	const update: Data = {};
	if (rule !== undefined && rule !== true) {
		const metadata = fields(attrs.metadata);
		if (attrs.metadata != null && !record(attrs.metadata)) return false;
		if (metadata.blockVisibility !== undefined && metadata.blockVisibility !== rule)
			return false;
		if (metadata.blockVisibility === undefined)
			update.metadata = { ...metadata, blockVisibility: rule };
	}
	if (guarded) {
		const current = fields(attrs.siteoriginPremium);
		if (attrs.siteoriginPremium != null && !record(attrs.siteoriginPremium)) return false;
		const restricted = !!visibility(current).size;
		const combined = { ...current };
		for (const [key, value] of Object.entries(premium)) {
			if (
				!/^(?:disable_(?:row|widget|logged_in|logged_out|mobile|tablet|desktop)|toggle_(?:user_role|scheduling|date|time)(?:_.*)?)$/.test(
					key,
				)
			)
				continue;
			if (
				(restricted || Object.prototype.hasOwnProperty.call(current, key)) &&
				current[key] !== value
			)
				return false;
			combined[key] = value;
		}
		if (!restricted) update.siteoriginPremium = combined;
	}
	if (Object.keys(update).length)
		changes[child.clientId] = { ...update, contentPreview: undefined, soFallback: undefined };
	return true;
}

export function detachedLayoutChanges(previous: Reference, store: Store, core: Entities) {
	const { block, parent, siblings, children } = previous;
	if (!children.length || store.getBlockName(block.clientId)) return;
	const offset = siblings.indexOf(block.clientId);
	const next = store.getBlockOrder(parent);
	if (offset < 0 || next.length !== siblings.length - 1 + children.length) return;
	if (
		!siblings.every(
			(id, index) =>
				index === offset ||
				next[index < offset ? index : index + children.length - 1] === id,
		)
	)
		return;
	const ids = next.slice(offset, offset + children.length);
	const inserted = ids.map((id) => store.getBlock(id)).filter((item): item is Block => !!item);
	const layouts: Block[] = [];
	if (
		!matchingChildren(children, inserted, layouts, !store.getBlocksByName) ||
		(!previous.nested && !layouts.some((item) => item.attributes.panelsData))
	)
		return;
	const entry = referenceRecord(block.name, block.attributes, core);
	const changes: Changes = Object.create(null);
	// A template file may have no database status. A draft customization
	// must not replace the published part visible on the visitor's page.
	if (entry?.password || (entry?.status && entry.status !== 'publish'))
		return { ids, restore: block };
	if (
		block.name === 'core/block' &&
		(entry?.siteoriginCanDetachLayout !== true || entry.status !== 'publish')
	)
		return { ids, restore: block };
	if (!inherit(block.attributes, inserted, changes)) return { ids, restore: block };

	const entries = entry?.siteoriginLayoutOrders;
	for (const [index, item] of layouts.entries()) {
		const data = item.attributes.panelsData;
		if (!data || (record(data) && !Object.keys(data).length) || selfContained(data)) continue;
		const order =
			Array.isArray(entries) &&
			orderForRecord(entries, index, item.attributes.builder_id, data);
		const hint = copyOrder(data, order);
		if (!hint) return { ids, restore: block };
		try {
			const page = readStored(data, hint, false);
			changes[item.clientId] = {
				...changes[item.clientId],
				panelsData: encodedLike(data, portable(page)),
				soLayoutOrder: undefined,
			};
		} catch {
			return { ids, restore: block };
		}
	}
	if (Object.keys(changes).length) return { changes };
}

/** Remember references only while their children are mounted. A single
 * queued correction joins Detach in the native Undo stack. */
export function installDetach() {
	const store: Store = wp.data.select('core/block-editor');
	if (
		!store?.getClientIdsWithDescendants ||
		!store.getBlockRootClientId ||
		!store.getBlockParents
	)
		return false;
	let order: string[] | undefined;
	const references = new Set<string>();
	const nested = new Set<string>();
	let observed = new Map<string, Reference>();
	let owner: unknown;
	let queued = false;
	function inspect() {
		queued = false;
		const ids = store.getClientIdsWithDescendants();
		const changed = order !== ids;
		if (!changed && !references.size) return;
		const editor = wp.data.select('core/editor');
		const documentId = editor?.getCurrentPostId?.();
		const prior = documentId === owner ? observed : undefined;
		owner = documentId;
		if (changed) {
			order = ids;
			// Do not snapshot unrelated patterns, navigation or theme parts.
			references.clear();
			nested.clear();
			for (const id of ids) {
				if (store.getBlockName(id) !== layout) continue;
				// An outer pattern can hide another pattern. Its innerBlocks
				// will only contain a reference. Stop at content or widget
				// boundaries owned by a different document.
				let child = id;
				for (let root = boundary(store, id); root; root = boundary(store, root)) {
					const name = store.getBlockName(root);
					if (name !== 'core/block' && name !== 'core/template-part') break;
					if (child !== id) nested.add(root);
					if (references.has(root)) break;
					references.add(root);
					child = root;
				}
			}
		}
		observed = new Map();
		for (const id of references) {
			const block = store.getBlock(id);
			const parent = store.getBlockRootClientId(id);
			const children = store.getBlocks(id);
			if (!block || parent == null || !children.length) continue;
			observed.set(id, {
				block,
				parent,
				siblings: store.getBlockOrder(parent),
				children,
				nested: nested.has(id),
			});
		}
		if (!changed || !prior?.size) return;
		const core = wp.data.select('core');
		const actions = wp.data.dispatch('core/block-editor');
		for (const [id, placement] of prior) {
			if (observed.has(id)) continue;
			const correction = detachedLayoutChanges(placement, store, core);
			if (!correction) continue;
			actions.__unstableMarkNextChangeAsNotPersistent?.();
			if (correction.restore) {
				// A fresh client ID remounts the controlled child list even
				// when React batches both replacements before the next paint.
				actions.replaceBlocks(correction.ids, [wp.blocks.cloneBlock(correction.restore)]);
				wp.data
					.dispatch('core/notices')
					?.createWarningNotice?.(
						wp.i18n.__(
							'SiteOrigin kept this reference to protect its content. Review the original layout and its visibility settings before detaching.',
							'siteorigin-panels',
						),
						{ id: 'siteorigin-preserve-reference' },
					);
			} else {
				actions.updateBlockAttributes(
					Object.keys(correction.changes),
					correction.changes,
					true,
				);
			}
		}
	}
	wp.data.subscribe(() => {
		if (!queued) {
			queued = true;
			queueMicrotask(inspect);
		}
	}, 'core/block-editor');
	inspect();
	return true;
}
