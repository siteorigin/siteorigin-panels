import { markers } from './audience.ts';
import type { LayoutOrder } from './collections.ts';
import { encodedLike, portable, readStored, type Data } from './layout.ts';

type Block = {
	clientId: string;
	name: string;
	attributes: Data;
	innerBlocks: Block[];
};
type Blocks = {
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
			const page = readStored(attrs.panelsData, item.order, false);
			const value = encodedLike(attrs.panelsData, portable(page));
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
	function prepare(event: ClipboardEvent) {
		const data = event.clipboardData;
		const view = doc.defaultView;
		if (!view || !data || event.defaultPrevented) return;
		const row = doc.activeElement?.closest<HTMLElement>('[role="row"][data-block]')?.dataset
			.block;
		const ids = blocks.getSelectedBlockClientIds();
		const selection: Selection = [];
		function collect(block: Block) {
			if (!block) return;
			if (block.name === name)
				selection.push({ attributes: block.attributes, order: orders.get(block.clientId) });
			else block.innerBlocks?.forEach(collect);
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
	return {
		orders,
		close() {
			doc.removeEventListener('copy', prepare, true);
			doc.removeEventListener('cut', prepare, true);
		},
	};
}

const active = new WeakMap<Document, WeakMap<Blocks, ReturnType<typeof watch>>>();

/** Install one observer per writing surface, only while the editor contains
 * a Layout that relies on a server-supplied collection order. */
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
			let scopes = active.get(doc);
			if (!scopes) active.set(doc, (scopes = new WeakMap()));
			let item = scopes.get(blocks);
			if (!item) scopes.set(blocks, (item = watch(doc, blocks)));
			item.orders.set(id, order);
			return () => {
				item.orders.delete(id);
				if (item.orders.size) return;
				item.close();
				scopes.delete(blocks);
			};
		});
		return () => release.forEach((fn) => fn());
	}, [registry, root, id, order]);
}
