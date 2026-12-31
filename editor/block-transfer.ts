import { blockName, widgetSubtitle, widgetTitle } from './config.ts';
import { blockAudience } from './audience.ts';
import { orderForBlock, type LayoutOrders } from './block-order.ts';
import {
	changesAudience,
	exchange,
	locked,
	type OtherLayout,
	type OtherLayouts,
} from './exchange.ts';
import { detached, fields, readStored, string, write, type Data, type Page } from './layout.ts';
import { allowedChange, layoutEditingMode, type Supports } from './supports.ts';

const { sprintf } = wp.i18n;
const store = 'core/block-editor';
type Block = {
	clientId: string;
	name: string;
	attributes: Data;
	isValid?: boolean;
};
type Selectors = {
	getBlockRootClientId: (id: string) => string | null;
	getBlockOrder: (root: string) => string[];
	getBlockName: (id: string) => string;
	getBlock: (id: string) => Block | null;
	getBlockAttributes?: (id: string) => Data | null;
	getBlockParents?: (id: string) => string[];
	getTemplateLock?: (root: string) => false | string;
	getBlockEditingMode?: (id: string) => string;
	areInnerBlocksControlled?: (id: string) => boolean;
	canEditBlock?: (id: string) => boolean;
	canMoveBlock?: (id: string) => boolean;
	canRemoveBlock?: (id: string) => boolean;
};
type Registry = {
	select: (store: string) => Selectors;
	dispatch: (store: string) => {
		updateBlockAttributes: (
			ids: string[],
			changes: Record<string, Data>,
			uniqueByBlock: boolean,
		) => void;
	};
};

/** Only direct siblings in a single editable block list share an undo stack.
 * Avoid synced patterns, query templates and separately controlled entities.
 */
function editable(blocks: Selectors, id: string, root: string) {
	if (blocks.getBlockRootClientId(id) !== root || blocks.getBlockName(id) !== blockName)
		return false;
	if (
		layoutEditingMode(blocks, id) !== 'default' ||
		blocks.canMoveBlock?.(id) === false ||
		blocks.canRemoveBlock?.(id) === false
	)
		return false;
	const block = blocks.getBlock(id);
	if (!block || block.isValid === false) return false;
	const lock = fields(block.attributes.lock);
	const bindings = fields(fields(block.attributes.metadata).bindings);
	return !lock.move && !lock.remove && !lock.edit && !bindings.panelsData;
}
function shared(blocks: Selectors, id: string, root: string | null): root is string {
	if (root === null || blocks.getTemplateLock?.(root) || !editable(blocks, id, root))
		return false;
	return !(blocks.getBlockParents?.(id) || []).some(
		(parent) =>
			blocks.areInnerBlocksControlled?.(parent) ||
			[
				'core/block',
				'core/template-part',
				'core/post-template',
				'core/query',
				'core/post-content',
			].includes(blocks.getBlockName(parent)),
	);
}
export function hasOtherLayouts(blocks: Selectors, id: string, supports: Supports) {
	if (
		!supports.addWidget ||
		!supports.moveWidget ||
		!supports.deleteWidget ||
		!supports.addRow ||
		!supports.editRow ||
		!supports.moveRow ||
		!supports.deleteRow
	)
		return false;
	const root = blocks.getBlockRootClientId(id);
	return (
		shared(blocks, id, root) &&
		blocks.getBlockOrder(root).some((other) => other !== id && editable(blocks, other, root))
	);
}
function describe(block: Block, page: Page, index: number) {
	const title = sprintf(wp.i18n.__('Layout %d', 'siteorigin-panels'), index + 1);
	const widget = page.rows[0]?.columns.find((column) => column.widgets.length)?.widgets[0];
	const name =
		string(fields(block.attributes.metadata).name).trim() ||
		string(page.rows[0]?.fields.label).trim() ||
		(widget && (widgetSubtitle(widget) || widgetTitle(widget))) ||
		(!page.rows.length ? wp.i18n.__('Empty layout', 'siteorigin-panels') : '');
	return name ? title + ' · ' + name.slice(0, 72) : title;
}
export function audienceScope(blocks: Selectors, id: string) {
	return [id, ...(blocks.getBlockParents?.(id) ?? [])].map((key) =>
		blockAudience(blocks.getBlock(key)?.attributes),
	);
}
function fingerprint(blocks: Selectors, id: string) {
	return JSON.stringify([
		blocks.getBlock(id)?.attributes.panelsData ?? false,
		audienceScope(blocks, id),
	]);
}
function attributes(page: Page) {
	return {
		panelsData: detached(write(page)),
		soLayoutOrder: undefined,
		soFallback: undefined,
		contentPreview: undefined,
	};
}

/** Capture the displayed choices once, then recheck identity, permissions and
 * both snapshots just before applying the single Gutenberg action. */
export function otherLayouts(
	registry: Registry,
	id: string,
	supports: Supports,
	orders?: LayoutOrders,
): OtherLayouts {
	return (source, kind, from) => {
		const blocks = registry.select(store);
		const root = blocks.getBlockRootClientId(id);
		if (!shared(blocks, id, root)) return [];
		const start = fingerprint(blocks, id);
		const sourceScope = audienceScope(blocks, id);
		const options: OtherLayout[] = [];
		const ids = blocks
			.getBlockOrder(root)
			.filter((other) => blocks.getBlockName(other) === blockName);
		if (locked(source, kind, from)) return [];
		ids.forEach((other, index) => {
			if (other === id || !editable(blocks, other, root)) return;
			const target = blocks.getBlock(other)!;
			let page: Page;
			try {
				page = readStored(
					target.attributes.panelsData ?? false,
					orderForBlock(orders, blocks, other),
				);
			} catch {
				return;
			}
			const original = fingerprint(blocks, other);
			const targetScope = audienceScope(blocks, other);
			options.push({
				id: other,
				title: describe(target, page, index),
				page,
				requiresReview: (to) =>
					changesAudience(source, kind, from, to, sourceScope, page, targetScope),
				place(to, copy) {
					const current = registry.select(store);
					if (
						!shared(current, id, root) ||
						!editable(current, other, root) ||
						start !== fingerprint(current, id) ||
						original !== fingerprint(current, other)
					)
						return false;
					const pair = exchange(source, page, kind, from, to, copy);
					if (
						!allowedChange(source, pair.source, supports) ||
						!allowedChange(page, pair.recipient, supports)
					)
						return false;
					const changes: Record<string, Data> = { [other]: attributes(pair.recipient) };
					if (!copy) changes[id] = attributes(pair.source);
					registry
						.dispatch(store)
						.updateBlockAttributes(Object.keys(changes), changes, true);
					return true;
				},
			});
		});
		return options;
	};
}
