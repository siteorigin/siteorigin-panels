import assert from 'node:assert/strict';
import { test } from 'node:test';
import { entityOrders, orderForBlock } from '../editor/block-order.ts';

const layoutName = 'siteorigin-panels/layout-block';
test('Layout order belongs only to the currently edited entity and skips controlled descendants', () => {
	const initial = { postId: 42, layoutOrders: [{ order: { widgets: ['coast', '7', '0'] } }] };
	const page = { getCurrentPostId: () => 42 };
	assert.equal(entityOrders(page, initial), initial.layoutOrders);
	assert.equal(entityOrders({ getCurrentPostId: () => 41 }, initial), undefined);
	const template = { getCurrentPostId: () => 'ipsum//page' };
	assert.equal(entityOrders(template, initial), undefined);
	const records = [
		{ order: { widgets: ['0', '7', 'coast'] } },
		{ order: { widgets: ['7', 'coast', '0'] } },
	];
	const active = entityOrders(
		{ ...template, getCurrentPost: () => ({ siteoriginLayoutOrders: records }) },
		initial,
	);
	assert.equal(active, records);
	const widgets = { coast: {}, 7: {}, 0: {} };
	const document = {
		getClientIdsWithDescendants: () => ['child', 'first', 'pattern', 'second'],
		getBlockName: (id) => (id === 'source' ? 'core/block' : layoutName),
		getBlockParents: (id) => (id === 'child' ? ['part'] : id === 'pattern' ? ['source'] : []),
		areInnerBlocksControlled: (id) => id === 'part',
		getBlock: () => ({ attributes: { panelsData: { widgets } } }),
	};
	assert.equal(orderForBlock(active, document, 'child'), undefined);
	assert.equal(orderForBlock(active, document, 'pattern'), undefined);
	assert.equal(orderForBlock(active, document, 'first'), records[0].order);
	assert.equal(orderForBlock(active, document, 'second'), records[1].order);
});
