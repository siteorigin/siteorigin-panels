import type { Data } from './layout.ts';
export type Block = {
	name: string;
	attributes: Data;
	innerBlocks: Block[];
	innerContent?: Array<string | null>;
	isValid?: boolean;
};
export const make = (name: string, attributes: Data = {}, children: Block[] = []): Block =>
	wp.blocks.createBlock(name, attributes, children);

export function only(source: Data, ...known: string[]) {
	return Object.entries(source).every(
		([key, value]) => value === undefined || known.includes(key),
	);
}
