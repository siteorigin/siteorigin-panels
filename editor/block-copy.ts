import { markers } from './audience.ts';
import { canvasOrders, orderForBlock } from './block-order.ts';
import type { LayoutOrder } from './collections.ts';
import { copyOrder } from './copy-order.ts';
import { encodedLike, portable, readStored, type Data } from './layout.ts';

type Block = {
	clientId: string;
	name: string;
	attributes: Data;
	innerBlocks: Block[];
};
type Blocks = Parameters<typeof orderForBlock>[1] & {
	getSelectedBlockClientIds: () => string[];
	getBlocksByClientId: (ids: string[]) => Block[];
};
type Selection = { attributes: Data; order?: LayoutOrder }[];

const name = 'siteorigin-panels/layout-block';

function comment(data: Data) {
	// JSON uses backslashes to quote literal quotes and backslashes.
	// Encode these and HTML comment delimiters using JSON escapes.
	return JSON.stringify(data).replace(/\\["\\]|--|[<>&]/g, (token) => {
		if (token === '--') return '\\u002d\\u002d';
		return '\\u00' + token.charCodeAt(token.length - 1).toString(16);
	});
}

/** A WordPress copy contains only the block markup. A different editor
 * will not have the original server's key order. Convert just those maps
 * into portable arrays, leaving every sibling and saved HTML byte intact. */
export function orderedCopy(markup: string, selected: Selection) {
	if (!markup.includes('<!-- wp:' + name + ' ')) return markup;
	try {
		let cursor = 0;
		let index = 0;
		const result = [];
		for (const part of markers(markup)) {
			if (part.name !== name || part.closing) continue;
			const item = selected[index++];
			if (!item) return markup;
			const attrs = JSON.parse(part.header);
			if (
				attrs.builder_id !== item.attributes.builder_id ||
				JSON.stringify(attrs.panelsData) !== JSON.stringify(item.attributes.panelsData)
			)
				return markup;
			if (!item.order) continue;
			const hint = copyOrder(attrs.panelsData, item.order);
			if (!hint) return markup;
			const page = readStored(attrs.panelsData, hint, false);
			const value = encodedLike(attrs.panelsData, portable(page));
			delete attrs.soLayoutOrder;
			const at = markup.indexOf(part.header, part.start);
			result.push(markup.slice(cursor, at), comment({ ...attrs, panelsData: value }));
			cursor = at + part.header.length;
		}
		if (!cursor || index !== selected.length) return markup;
		result.push(markup.slice(cursor));
		return result.join('');
	} catch {
		// Malformed or foreign markup must be left to its own handler.
		return markup;
	}
}

function watch(doc: Document, blocks: Blocks) {
	const orders = new Map<string, LayoutOrder>();
	const source = {
		orders,
		listOrder: undefined as ((id: string) => LayoutOrder | undefined) | undefined,
		close() {
			doc.removeEventListener('copy', prepare, true);
			doc.removeEventListener('cut', prepare, true);
		},
	};
	function prepare(event: ClipboardEvent) {
		const data = event.clipboardData;
		const view = doc.defaultView;
		if (!view || !data || event.defaultPrevented) return;
		const focused = doc.activeElement?.closest<HTMLElement>('[role="row"][data-block]');
		const row = focused?.dataset.block;
		if (!orders.size && !row) return;
		const ids = blocks.getSelectedBlockClientIds();
		const selection: Selection = [];
		function collect(block: Block) {
			if (!block) return;
			if (block.name === name) {
				const order = orders.get(block.clientId) ?? source.listOrder?.(block.clientId);
				selection.push({ attributes: block.attributes, order });
			} else block.innerBlocks?.forEach(collect);
		}
		// The currently focused List View row can be outside the selection.
		blocks.getBlocksByClientId(row && !ids.includes(row) ? [row] : ids).forEach(collect);
		if (!selection.some((item) => item.order)) return;
		// Capture the selection before Cut can unmount a block. Let the
		// WordPress document handler choose the content and perform Cut,
		// then inspect only the data it wrote in this clipboard event.
		function finish(next: Event) {
			if (next !== event || !event.defaultPrevented || !data) return;
			const html = data.getData('text/html');
			const replacement = orderedCopy(html, selection);
			if (html === replacement) return;
			data.setData('text/html', replacement);
			// 5.9 also writes block markup to the plain text slot. Current
			// WordPress writes a human-readable version which must survive.
			if (data.getData('text/plain') === html) data.setData('text/plain', replacement);
		}
		view.addEventListener(event.type, finish, { once: true });
		// A stopped event never reaches the Window listener.
		setTimeout(() => view.removeEventListener(event.type, finish), 0);
	}
	doc.addEventListener('copy', prepare, true);
	doc.addEventListener('cut', prepare, true);
	return source;
}

const active = new WeakMap<Document, WeakMap<Blocks, ReturnType<typeof watch>>>();

function surface(doc: Document, blocks: Blocks) {
	let scopes = active.get(doc);
	if (!scopes) active.set(doc, (scopes = new WeakMap()));
	let item = scopes.get(blocks);
	if (!item) scopes.set(blocks, (item = watch(doc, blocks)));
	return item;
}

/** Focus in List View can move without selecting the row. Hidden blocks
 * then have no mounted editor. Resolve this copy from the current entity,
 * even when all Layouts in the page are hidden. */
export function installListCopy(initial: Parameters<typeof canvasOrders>[1]) {
	if (!document.body.classList.contains('block-editor-page')) return;
	const blocks: Blocks = wp.data.select('core/block-editor');
	if (!blocks?.getSelectedBlockClientIds || !blocks.getBlocksByClientId) return;
	surface(document, blocks).listOrder = (id) => {
		const editor = wp.data.select('core/editor');
		const core = wp.data.select('core');
		return orderForBlock(
			canvasOrders(editor, initial, core),
			blocks,
			id,
			undefined,
			core,
			editor?.getRenderingMode?.() === 'template-locked'
				? { postType: editor.getCurrentPostType?.(), postId: editor.getCurrentPostId?.() }
				: undefined,
		);
	};
}

/** Register active Layouts in their writing canvas and the host document. */
export function useOrderedCopy(
	root: React.RefObject<HTMLElement | null>,
	id: string,
	order?: LayoutOrder,
) {
	const registry = wp.data.useRegistry();
	wp.element.useLayoutEffect(() => {
		const canvas = root.current?.ownerDocument;
		if (!order || !canvas) return;
		const blocks: Blocks = registry.select('core/block-editor');
		const release = Array.from(new Set([canvas, document]), (doc) => {
			const item = surface(doc, blocks);
			item.orders.set(id, order);
			return () => {
				item.orders.delete(id);
				if (item.orders.size || item.listOrder) return;
				item.close();
				active.get(doc)?.delete(blocks);
			};
		});
		return () => release.forEach((fn) => fn());
	}, [registry, root, id, order]);
}
