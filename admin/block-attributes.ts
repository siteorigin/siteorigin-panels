/**
 * A block migration can parse the delimiter again with an older schema.
 * Include the parent visibility record before any block type is registered.
 * Older WordPress also lacks the global metadata attribute that holds Hide.
 */
interface BlockSettings {
	attributes?: Record<string, unknown>;
}
function preserveAudience(settings: BlockSettings) {
	if (!settings || typeof settings !== 'object') return settings;
	const fields = settings.attributes ?? {};
	const missing = ['siteoriginPremium', 'metadata'].filter(
		(key) => !Object.prototype.hasOwnProperty.call(fields, key),
	);
	if (!missing.length) return settings;
	const attributes = { ...fields };
	for (const key of missing) attributes[key] = { type: 'object' };
	return { ...settings, attributes };
}
wp.hooks.addFilter('blocks.registerBlockType', 'siteorigin/block-attributes', preserveAudience);
