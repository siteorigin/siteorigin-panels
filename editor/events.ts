type Handler = (...values: unknown[]) => void;
type Registration = string | Record<string, Handler>;
type Subscriber = { callback: Handler; owner: unknown; context: unknown; once: boolean };

const split = (value: string) => value.split(/\s+/).filter(Boolean);

// Earlier integrations use Backbone's event vocabulary. Store subscriptions
// per host so a nested builder and its parent never share a local listener.
export function eventHub(report?: (reason: unknown, name: string) => void) {
	const groups = new Map<string, Subscriber[]>();
	function register(
		owner: unknown,
		once: boolean,
		name: Registration,
		callback: unknown,
		context: unknown,
	) {
		if (typeof name !== 'string') {
			for (const [entry, fn] of Object.entries(name))
				register(owner, once, entry, fn, callback);
			return;
		}
		if (typeof callback !== 'function') return;
		for (const key of split(name)) {
			const group = groups.get(key) || [];
			group.push({ callback: callback as Handler, context, owner, once });
			groups.set(key, group);
		}
	}
	function remove(name?: Registration | null, callback?: unknown, context?: unknown) {
		if (name && typeof name !== 'string') {
			for (const [entry, fn] of Object.entries(name)) remove(entry, fn, callback);
			return;
		}
		for (const key of name ? split(name) : Array.from(groups.keys())) {
			const next = groups
				.get(key)
				?.filter(
					(item) =>
						(callback != null && item.callback !== callback) ||
						(context != null && item.context !== context),
				);
			if (next?.length) groups.set(key, next);
			else groups.delete(key);
		}
	}
	function dispatch(name: string, args: unknown[]) {
		// Dispatch from a snapshot. A callback can remove itself or register
		// a listener for a later event without changing this iteration.
		for (const item of groups.get(name)?.slice() || []) {
			if (item.once) {
				const active = groups.get(name);
				if (!active?.includes(item)) continue;
				active.splice(active.indexOf(item), 1);
				if (!active.length) groups.delete(name);
			}
			try {
				item.callback.apply(item.context ?? item.owner, args);
			} catch (reason) {
				if (!report) throw reason;
				report(reason, name);
			}
		}
	}
	return {
		on(name: Registration, callback?: unknown, context?: unknown) {
			register(this, false, name, callback, context);
			return this;
		},
		once(name: Registration, callback?: unknown, context?: unknown) {
			register(this, true, name, callback, context);
			return this;
		},
		off(name?: Registration | null, callback?: unknown, context?: unknown) {
			remove(name, callback, context);
			return this;
		},
		hasListeners(name: string) {
			return groups.has(name) || groups.has('all');
		},
		trigger(name: string, ...args: unknown[]) {
			for (const key of split(name)) {
				dispatch(key, args);
				if (key !== 'all' && groups.has('all')) dispatch('all', [key, ...args]);
			}
			return this;
		},
	};
}

export type EventHub = ReturnType<typeof eventHub>;
