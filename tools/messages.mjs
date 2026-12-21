import assert from 'node:assert/strict';
import { parse } from 'acorn';

// Inspect syntax, including escaped quotes and nested calls. A renamed gettext
// function or non-literal text domain will be invisible to WordPress extractors.
export function editorMessages(source) {
	const messages = [];
	function visit(node) {
		if (!node || typeof node !== 'object') return;
		if (node.type === 'CallExpression') {
			const { callee, arguments: args } = node;
			const method = callee.property?.name;
			if (
				callee.object?.object?.name === 'wp' &&
				callee.object.property?.name === 'i18n' &&
				['__', '_n'].includes(method)
			) {
				const plural = method === '_n';
				assert.equal(
					args[plural ? 3 : 1]?.value,
					'siteorigin-panels',
					'Expected a literal Page Builder domain',
				);
				assert.equal(typeof args[0]?.value, 'string', 'Expected a literal translation key');
				if (plural)
					assert.equal(typeof args[1]?.value, 'string', 'Expected a literal plural key');
				messages.push({
					start: node.start,
					id: args[0].value,
					plural: plural ? args[1].value : null,
				});
			}
		}
		for (const child of Object.values(node)) visit(child);
	}
	visit(parse(source, { ecmaVersion: 'latest', sourceType: 'module' }));
	return messages;
}
