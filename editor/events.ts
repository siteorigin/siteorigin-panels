type EventHandler = (...values: unknown[]) => void;
export function eventHub() {
	const map = new Map<string, Set<EventHandler>>();
	return {
		on(name: string, fn: EventHandler) {
			for (const action of name.split(/\s+/)) {
				if (!map.has(action)) map.set(action, new Set());
				map.get(action)?.add(fn);
			}
			return this;
		},
		off(name?: string, fn?: EventHandler) {
			if (!name) map.clear();
			else if (!fn) map.delete(name);
			else map.get(name)?.delete(fn);
			return this;
		},
		trigger(name: string, ...args: unknown[]) {
			for (const listener of map.get(name) || []) listener(...args);
			return this;
		},
	};
}
