import type { Block } from './block-data.ts';
import type { Data } from './layout.ts';

type Source = {
	blockName: string | null;
	attrs: Data | null;
	innerBlocks: Source[];
	innerHTML: string;
};

/** WordPress can report a valid block after discarding unknown attributes,
 * substituting a default for a value of the wrong type or migrating a child.
 * Keep the whole widget if its original settings cannot travel with it. */
export function widgetBlocks(content: string, allowed?: string[]): Block[] {
	const source: Source[] | undefined = wp.blockSerializationDefaultParser?.parse?.(content);
	const recognized = (item: Source): boolean => {
		if (!item.blockName) return !item.innerHTML.trim();
		if (!item.attrs || (allowed && !allowed.includes(item.blockName))) return false;
		const schema = wp.blocks.getBlockType(item.blockName)?.attributes;
		return (
			!!schema &&
			Object.keys(item.attrs).every((key) =>
				Object.prototype.hasOwnProperty.call(schema, key),
			) &&
			item.innerBlocks.every(recognized)
		);
	};
	if (!source?.every(recognized)) return [];
	const blocks = wp.blocks.parse(content);
	return preserved(source, blocks) ? blocks : [];
}

function preserved(source: Source[], blocks: Block[]): boolean {
	let index = 0;
	for (const item of source) {
		// The low-level parser retains whitespace between sibling comments.
		if (!item.blockName) continue;
		const block = blocks[index++];
		if (!block || block.name !== item.blockName || block.isValid === false) return false;
		for (const [key, value] of Object.entries(item.attrs || {})) {
			if (JSON.stringify(block.attributes[key]) !== JSON.stringify(value)) return false;
		}
		if (!preserved(item.innerBlocks, block.innerBlocks)) return false;
	}
	return blocks.length === index;
}
