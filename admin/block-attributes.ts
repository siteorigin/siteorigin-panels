/**
 * A block migration can parse the delimiter again with an older schema.
 * Include the parent visibility record before any block type is registered.
 */
interface BlockSettings {
	attributes?: Record<string, unknown>;
}
function preserveAudience(settings: BlockSettings) {
	if (!settings || typeof settings !== 'object') return settings;
	const fields = settings.attributes ?? {};
	if (Object.prototype.hasOwnProperty.call(fields, 'siteoriginPremium')) return settings;
	return { ...settings, attributes: { ...fields, siteoriginPremium: { type: 'object' } } };
}
wp.hooks.addFilter('blocks.registerBlockType', 'siteorigin/block-attributes', preserveAudience);
