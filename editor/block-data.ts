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

// Both block types must support the wrapper's attributes. Bindings also
// name the attributes they update, even if no current value is serialized.
export const wrapperFields = [
	'anchor',
	'className',
	'align',
	'metadata',
	'lock',
	'siteoriginPremium',
];
export function carriesWrapper(source: Data, target: Data | undefined, wrapPremium = false) {
	const supported = (key: string) =>
		!!target && Object.prototype.hasOwnProperty.call(target, key);
	for (const key of wrapperFields) {
		if (key === 'siteoriginPremium' && wrapPremium) continue;
		if (source[key] !== undefined && !supported(key)) return false;
	}
	const metadata = source.metadata;
	if (metadata && typeof metadata === 'object' && 'bindings' in metadata) {
		const bindings = metadata.bindings;
		if (bindings && typeof bindings === 'object')
			for (const key of Object.keys(bindings))
				if (!wrapperFields.includes(key) || !supported(key)) return false;
	}
	return true;
}
