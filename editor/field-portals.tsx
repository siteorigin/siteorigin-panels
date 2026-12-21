import type { ReactNode, RefObject } from 'react';

type Root = { render: (node: ReactNode) => void; unmount: () => void };
type Child = { key: number; host: HTMLElement; content: ReactNode };
const slots = new WeakMap<HTMLElement, (target: HTMLElement) => Root>();
let id = 0;

/**
 * Embedded page-builder fields can arrive in a widget's server-rendered
 * controls or be added later by its enqueued scripts. Keep these in the
 * widget's React tree so a child dialog cannot dismiss its parent.
 */
export function useFieldPortals(owner: RefObject<HTMLElement | null>) {
	const [children, update] = wp.element.useState<Child[]>([]);
	wp.element.useLayoutEffect(() => {
		const form = owner.current;
		if (!form || !wp.element.createPortal) return;
		let attached = true;
		slots.set(form, (host) => {
			const key = ++id;
			return {
				render(content) {
					if (attached)
						update((items) => [
							...items.filter((item) => item.key !== key),
							{ key, host, content },
						]);
				},
				unmount() {
					if (attached) update((items) => items.filter((item) => item.key !== key));
				},
			};
		});
		return () => {
			attached = false;
			slots.delete(form);
		};
	}, [owner]);
	return children.map(({ content, host, key }) =>
		wp.element.createPortal(content, host, String(key)),
	);
}
export function fieldPortal(target: HTMLElement) {
	const form = target.closest<HTMLElement>('.sop-legacy-form');
	return form ? slots.get(form)?.(target) : undefined;
}
