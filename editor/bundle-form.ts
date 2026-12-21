import { pathFor } from './controls.ts';
import { detached, type Data } from './layout.ts';

const item = 'siteorigin-widget-field-repeater-item';
const selector = '.siteorigin-widget-field-repeater[data-element-name]';

function rows(list: HTMLElement) {
	const container = list.querySelector(':scope > .siteorigin-widget-field-repeater-items');
	return (
		container &&
		Array.from(container.children).filter((child) => child.classList.contains(item))
	);
}

/** A nested field path in the Bundle's original form contains a placeholder
 * for each enclosing repeater. Resolve positions from the current row order
 * so deleting an option on the second field cannot edit the first field. */
function listPath(list: HTMLElement, prefix: string) {
	const path = pathFor(list.dataset.elementName || '', prefix);
	if (!path) return;
	let parent = list.parentElement?.closest('.' + item);
	for (let i = path.length - 1; i >= 0; i--) {
		if (!/^#.+#$/.test(path[i])) continue;
		const container = parent?.parentElement?.closest<HTMLElement>(selector);
		if (!container || path[i] !== '#' + container.dataset.repeaterName + '#') return;
		const index = parent ? rows(container)?.indexOf(parent) : undefined;
		if (index === undefined || index < 0) return;
		path[i] = String(index);
		parent = container.parentElement?.closest('.' + item);
	}
	return path;
}

function holder(value: Data, path: string[]) {
	for (const part of path) {
		if (!Object.prototype.hasOwnProperty.call(value, part)) return;
		const child = value[part];
		if (!child || typeof child !== 'object') return;
		value = child as Data;
	}
	return value;
}

/** Legacy Bundle repeaters use numbered inputs. With zero items there is no
 * posted input. Associate saved values with their actual row elements before
 * the provider initializes, so the form collector sees both empty lists and
 * the correct unedited extension data after a drag, insertion or deletion. */
export function bundleLists(form: HTMLElement, prefix: string) {
	const initial = new Map<HTMLElement, Element[]>();
	form.querySelectorAll<HTMLElement>(selector).forEach((list) => {
		if (list.closest('.siteorigin-widget-field-repeater-item-html')) return;
		const before = rows(list);
		if (before?.length && listPath(list, prefix)) initial.set(list, before);
	});
	return (base: Data) => {
		let target = base;
		for (const [list, before] of initial) {
			if (!form.contains(list)) continue;
			const now = rows(list);
			if (
				!now ||
				(now.length === before.length && now.every((element, i) => element === before[i]))
			)
				continue;
			const path = listPath(list, prefix);
			const key = path?.pop();
			if (!key || !path) continue;
			// Process parent lists first. The nesting path refers to the new
			// position of a moved item, including its own list of options.
			if (target === base) target = detached(base);
			const parent = holder(target, path);
			const data =
				parent && Object.prototype.hasOwnProperty.call(parent, key) ? parent[key] : null;
			if (!parent || !Array.isArray(data) || data.length !== before.length) continue;
			const positions = new Map(before.map((element, index) => [element, index]));
			parent[key] = now.map((element) => {
				const i = positions.get(element);
				return i === undefined ? {} : data[i];
			});
		}
		return target;
	};
}
