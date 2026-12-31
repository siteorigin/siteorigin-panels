import { test } from 'node:test';
import assert from 'node:assert/strict';
import { Recovery } from '../editor/recovery.ts';

const initial = { grids: [], grid_cells: [], widgets: [] };
const first = { ...initial, version: 1 };
const second = { ...initial, version: 2 };
const previous = { panelsData: first, token: 'prior', modified: 123, stale: false };
const conflict = { data: { status: 409 } };

function fixture(t, io = {}) {
	const calls = [];
	t.mock.timers.enable({ apis: ['setTimeout', 'Date'] });
	const history = [];
	let token = '';
	const store = {
		load: async () => null,
		save: async (data, key) => {
			calls.push(['save', data, key]);
			return { token: 'copy-' + calls.length, modified: Date.now() / 1000, stale: false };
		},
		remove: async (key) => {
			calls.push(['remove', key]);
		},
		update: (state) => history.push(state),
		setToken: (value) => {
			token = value;
		},
		...io,
	};
	const client = new Recovery(store, initial);
	const tick = async (ms) => {
		t.mock.timers.tick(ms);
		await Promise.resolve();
	};
	return { calls, client, tick, store, view: () => history.at(-1), token: () => token };
}

test('Classic recovery waits for a real change, debounces writes and caps delay during continuous editing', async (t) => {
	const { client, calls, tick, token, view } = fixture(t);
	await client.load();
	await tick(100000);
	client.change(first);
	await tick(4700);
	client.change(second);
	await tick(4999);
	assert.deepEqual(calls, []);
	await tick(1);
	assert.deepEqual(calls, [['save', second, '']]);
	assert.equal(token(), 'copy-1');
	assert.equal(view().kind, 'saved');
	for (let version = 3; version < 13; version++) {
		client.change({ ...initial, version });
		await tick(3000);
	}
	assert.equal(calls.length, 2);
	assert.equal(calls[1][1].version, 12);
	assert.equal(calls[1][2], 'copy-1');
	client.change(initial);
	await tick(5000);
	assert.deepEqual(calls[2], ['remove', 'copy-2']);
	assert.equal(token(), '');
	client.change(first);
	client.change(initial);
	await tick(5000);
	assert.equal(calls.length, 3);
});

test('A temporary account switch pauses queued writes and preserves the latest change', async (t) => {
	const { client, calls, tick, token } = fixture(t);
	await client.load();
	client.change(first);
	await tick(4900);
	client.pause(true);
	await tick(20000);
	client.change(second);
	await tick(40000);
	assert.deepEqual(calls, []);
	client.pause(false);
	await tick(1);
	assert.deepEqual(calls, [['save', second, '']]);
	client.pause(true);
	client.change(initial);
	await tick(6000);
	assert.equal(token(), 'copy-1');
	client.pause(false);
	await tick(1);
	assert.deepEqual(calls[1], ['remove', 'copy-1']);
	assert.equal(token(), '');
});

test('Losing the edit lock advances only pending writes, without skipping the recovery token check', async (t) => {
	const lookup = Promise.withResolvers();
	const { client, calls, tick, token } = fixture(t, { load: () => lookup.promise });
	const checking = client.load();
	assert.equal(client.expedite(), false);
	client.change(first);
	assert.equal(client.expedite(), true);
	await tick(5);
	assert.deepEqual(calls, []);
	lookup.resolve(null);
	await checking;
	await tick(1);
	assert.deepEqual(calls, [['save', first, '']]);
	const prior = token();
	client.pause(true);
	client.change(second);
	assert.equal(client.expedite(), true);
	await tick(10000);
	assert.equal(calls.length, 1);
	client.pause(false);
	await tick(1);
	assert.deepEqual(calls[1], ['save', second, prior]);
	assert.equal(client.expedite(), false);
	client.change(first);
	await tick(4500);
	assert.equal(calls.length, 2);
});

test('A paused tab cannot restore or discard an unresolved offer', async (t) => {
	const { client, calls, tick, view } = fixture(t, { load: async () => previous });
	await client.load();
	client.pause(true);
	client.change(second);
	assert.equal(
		client.accept(previous, () => true),
		false,
	);
	await client.discard(previous);
	client.pause(false);
	await tick(50000);
	assert.equal(view().kind, 'offer');
	assert.deepEqual(calls, []);
});

test('Resuming a canceled navigation never releases a separate account pause', async (t) => {
	const { client, tick, calls } = fixture(t);
	await client.load();
	client.change(first);
	client.pause(true, 'submission');
	client.pause(true, 'account');
	await tick(6000);
	client.pause(false, 'submission');
	await tick(6000);
	assert.deepEqual(calls, []);
	client.pause(true, 'submission');
	client.pause(false, 'account');
	await tick(6000);
	assert.deepEqual(calls, []);
	client.change(second);
	await tick(5001);
	assert.deepEqual(calls, [['save', second, '']]);
});

test('A delayed recovery response cannot overwrite newer edits or mutate an unmounted form', async (t) => {
	const delayed = Promise.withResolvers();
	const { client, tick, calls, token, store } = fixture(t);
	await client.load();
	const save = store.save;
	store.save = (data) => {
		calls.push(['pending', data]);
		return delayed.promise;
	};
	client.change(first);
	await tick(5000);
	client.change(second);
	await tick(50000);
	assert.deepEqual(calls, [['pending', first]]);
	store.save = save;
	delayed.resolve(previous);
	await Promise.resolve();
	await tick(1);
	assert.deepEqual(calls[1], ['save', second, previous.token]);
	assert.equal(token(), 'copy-2');
	const next = Promise.withResolvers();
	store.save = () => next.promise;
	client.change(first);
	await tick(5000);
	client.stop();
	next.resolve(previous);
	await tick(2000);
	assert.equal(token(), 'copy-2');
});

test('An existing recovery copy pauses writes until it is accepted or explicitly discarded', async (t) => {
	const delayed = Promise.withResolvers();
	const { client, tick, calls, token, view } = fixture(t, { load: () => delayed.promise });
	const loading = client.load();
	client.change(second);
	await tick(12000);
	delayed.resolve(previous);
	await loading;
	assert.equal(view().kind, 'offer');
	assert.equal(view().edited, true);
	assert.equal(view().deleting, false);
	assert.equal(token(), '');
	await tick(100000);
	assert.equal(calls.length, 0);
	assert.equal(
		client.accept(previous, () => false),
		false,
	);
	assert.equal(view().kind, 'offer');
	await client.discard(previous);
	await tick(1);
	assert.deepEqual(calls, [
		['remove', previous.token],
		['save', second, ''],
	]);
	assert.equal(token(), 'copy-2');
});

test('Explicit recovery is undoable without posting the older version automatically', async (t) => {
	const copy = { ...previous, stale: true };
	const { client, tick, calls, token, view } = fixture(t, { load: async () => copy });
	await client.load();
	assert.equal(view().copy.stale, true);
	assert.equal(
		client.accept(copy, (data) => {
			client.change(data);
			return true;
		}),
		true,
	);
	await tick(9000);
	assert.equal(calls.length, 0);
	assert.equal(token(), copy.token);
	client.change(initial);
	await tick(5000);
	assert.deepEqual(calls, [['remove', copy.token]]);
});

test('Conflict detection preserves a newer draft and waits for a deliberate retry after a failed request', async (t) => {
	const { client, tick, calls, view, store } = fixture(t);
	await client.load();
	store.save = async () => {
		throw conflict;
	};
	client.change(first);
	await tick(5000);
	assert.deepEqual(view(), { kind: 'error', conflict: true });
	client.change(second);
	store.load = async () => previous;
	await client.load();
	assert.equal(view().kind, 'offer');
	store.remove = async () => {
		throw conflict;
	};
	await client.discard(previous);
	assert.deepEqual(view(), { kind: 'error', conflict: true });
	await tick(40000);
	assert.equal(calls.length, 0);
	store.load = async () => {
		throw new Error('offline');
	};
	await client.load();
	assert.deepEqual(view(), { kind: 'error', conflict: false });
});

test('Checking the same recovery point after reconnecting saves newer local edits without a restore', async (t) => {
	const { client, tick, calls, view, store, token } = fixture(t);
	await client.load();
	client.change(first);
	await tick(5000);
	const saved = { ...previous, token: token() };
	const write = store.save;
	store.save = async () => {
		throw Error('offline');
	};
	client.change(second);
	await tick(5000);
	assert.deepEqual(view(), { kind: 'error', conflict: false });
	const last = { ...second, title: 'After the connection dropped' };
	client.change(last);
	await tick(5000);
	assert.equal(calls.length, 1);
	store.load = async () => saved;
	store.save = write;
	await client.load();
	await tick(1);
	assert.deepEqual(calls[1], ['save', last, saved.token]);
	assert.equal(view().kind, 'saved');
	assert.equal(token(), 'copy-2');
});

test('A stale copy or another tab’s token always requires a recovery choice', async (t) => {
	const { client, tick, calls, view, store, token } = fixture(t);
	await client.load();
	client.change(first);
	await tick(5000);
	const saved = { ...previous, token: token() };
	store.save = async () => {
		throw Error('offline');
	};
	client.change(second);
	await tick(5000);
	for (const copy of [{ ...saved, stale: true }, previous]) {
		store.load = async () => copy;
		await client.load();
		await tick(40000);
		assert.equal(calls.length, 1);
		assert.equal(view().kind, 'offer');
		assert.equal(view().edited, true);
		assert.equal(view().copy, copy);
	}
});

test('Reconnect reads first and never writes through a changed token or an HTTP error', async (t) => {
	const { client, tick, calls, view, store } = fixture(t);
	await client.load();
	let reads = 0;
	store.load = async () => {
		reads++;
		return previous;
	};
	store.save = async () => {
		throw { code: 'fetch_error' };
	};
	client.change(second);
	await tick(5000);
	client.pause(true);
	await client.reconnect();
	assert.equal(reads, 0);
	client.pause(false);
	await client.reconnect();
	await tick(20000);
	assert.equal(reads, 1);
	assert.equal(view().kind, 'offer');
	assert.equal(view().edited, true);
	assert.equal(calls.length, 0);
	store.save = async () => {
		throw conflict;
	};
	await client.discard(previous);
	await tick(1);
	assert.deepEqual(view(), { kind: 'error', conflict: true });
	await client.reconnect();
	assert.equal(reads, 1);
	assert.deepEqual(calls, [['remove', previous.token]]);
});

test('A fresh online read reuses a confirmed token after an offline failure', async (t) => {
	const { client, calls, tick, view, store } = fixture(t);
	await client.load();
	client.change(first);
	await tick(5000);
	const write = store.save;
	store.save = async () => {
		throw { code: 'offline_error' };
	};
	client.change(second);
	await tick(5000);
	store.load = async () => ({ ...previous, token: 'copy-1' });
	store.save = write;
	await client.reconnect();
	await tick(1);
	assert.deepEqual(calls[1], ['save', second, 'copy-1']);
	assert.equal(view().kind, 'saved');
});

test('A reconnection during a cancelled form submission waits for both pauses to clear', async (t) => {
	const { client, calls, tick, view, store } = fixture(t);
	await client.load();
	const write = store.save;
	let reads = 0;
	store.save = async () => {
		throw { code: 'fetch_error' };
	};
	client.change(first);
	await tick(5000);
	assert.equal(view().kind, 'error');
	store.load = async () => {
		reads++;
		return null;
	};
	store.save = write;
	client.pause(true, 'submission');
	client.pause(true);
	await client.reconnect();
	client.pause(false, 'submission');
	await tick(1);
	assert.equal(reads, 0);
	client.pause(false);
	await tick(1);
	assert.equal(reads, 1);
	await tick(1);
	assert.deepEqual(calls, [['save', first, '']]);
});

test('A failed in-flight write can report a network error just after the connection returns', async (t) => {
	const { client, calls, tick, view, store } = fixture(t);
	const pending = Promise.withResolvers();
	const write = store.save;
	await client.load();
	store.save = () => pending.promise;
	client.change(second);
	await tick(5000);
	await client.reconnect();
	assert.equal(calls.length, 0);
	store.save = write;
	pending.reject({ code: 'offline_error' });
	await tick(1);
	await tick(1);
	await tick(1);
	assert.deepEqual(calls, [['save', second, '']]);
	assert.equal(view().kind, 'saved');
});
