import test from 'node:test';
import assert from 'node:assert/strict';

test('An older block schema retains its parent audience when Premium is absent', async () => {
	const registrations = [];
	globalThis.wp = { hooks: { addFilter: (...args) => registrations.push(args) } };
	try {
		await import('../admin/block-attributes.ts');
	} finally {
		delete globalThis.wp;
	}
	assert.equal(registrations.length, 1);
	const [[hook, namespace, filter]] = registrations;
	assert.equal(hook, 'blocks.registerBlockType');
	assert.equal(namespace, 'siteorigin/block-attributes');
	const saved = Object.freeze({ type: 'object', default: { custom: true } });
	const customFields = Object.freeze({ siteoriginPremium: saved, metadata: saved });
	const customized = Object.freeze({ attributes: customFields });
	assert.equal(filter(customized), customized);
	for (const field of Object.keys(customFields)) {
		const single = Object.freeze({ attributes: Object.freeze({ [field]: saved }) });
		assert.equal(filter(single).attributes[field], saved);
	}
	const other = Object.freeze({ type: 'string' });
	const old = Object.freeze({ attributes: Object.freeze({ className: other }), version: 2 });
	const result = filter(old, 'core/group', old);
	assert.deepEqual(result.attributes.siteoriginPremium, { type: 'object' });
	assert.deepEqual(result.attributes.metadata, { type: 'object' });
	assert.deepEqual(Object.keys(result.attributes), [
		'className',
		'siteoriginPremium',
		'metadata',
	]);
	assert.equal(result.attributes.className, other);
	assert.equal(result.version, 2);
	assert.equal(filter(result), result);
	assert.deepEqual(filter({}).attributes, {
		siteoriginPremium: { type: 'object' },
		metadata: { type: 'object' },
	});
});
