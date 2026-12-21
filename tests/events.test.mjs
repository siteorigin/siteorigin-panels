import { test } from 'node:test';
import assert from 'node:assert/strict';
import { eventHub } from '../editor/events.ts';

test('Event adapters support named groups, event maps, context and removing one listener across groups', () => {
	const host = { id: 'host', ...eventHub() };
	const other = { id: 'external' };
	const log = [];
	function callback(value) {
		log.push([this.id, value]);
	}
	host.on('one two', callback).on({ one: callback, three: callback }, other);
	host.trigger('one', 1).trigger('two', 2).trigger('three', 3);
	assert.deepEqual(log, [
		['host', 1],
		['external', 1],
		['host', 2],
		['external', 3],
	]);
	log.length = 0;
	host.off('one three', callback, other).trigger('one two three', 4);
	assert.deepEqual(log, [
		['host', 4],
		['host', 4],
	]);
	host.off(null, callback);
	assert.equal(host.hasListeners('two'), false);
	host.on({ one: callback, two: callback }, other).off(null, null, other);
	assert.equal(host.hasListeners('one'), false);
	host.on('one two', callback).off('one two');
	assert.equal(host.hasListeners('one'), false);
	assert.equal(host.hasListeners('two'), false);
});

test('Event listeners isolate hosts and run once per named event even on reentry', () => {
	const host = eventHub();
	const neighbor = eventHub();
	const log = [];
	const all = [];
	host.on('all', (name, x) => all.push([name, x]));
	host.once('ready move', function (value) {
		log.push(value);
		host.trigger('ready', value + 1);
	});
	host.trigger('ready', 1).trigger('ready', 3);
	neighbor.trigger('move', 4);
	host.trigger('move', 5);
	assert.deepEqual(log, [1, 5]);
	assert.deepEqual(all, [
		['ready', 2],
		['ready', 1],
		['ready', 3],
		['ready', 6],
		['move', 5],
	]);
	host.off();
	assert.equal(host.hasListeners('ready'), false);
});

test('A failing extension is reported without preventing another editor listener', () => {
	const log = [];
	const host = eventHub((reason, name) => log.push([name, reason.message]));
	host.on('edit', () => {
		throw Error('Test extension');
	});
	host.on('edit', () => {
		log.push('edit');
		host.on('edit', () => log.push('late'));
	});
	host.trigger('edit');
	assert.deepEqual(log, [['edit', 'Test extension'], 'edit']);
	host.trigger('edit');
	assert.deepEqual(log.at(-1), 'late');
});
