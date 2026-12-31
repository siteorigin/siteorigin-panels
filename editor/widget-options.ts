import { widgetOptionsName } from './controls.ts';
import { ownsMovementKey } from './focus.ts';

// Some versions use adjacent captions or table cells instead of labels.
// Use the provider's localized text and leave explicitly labelled fields alone.
function captions(form: HTMLElement) {
	for (const field of form.querySelectorAll<
		HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement
	>('input,select,textarea')) {
		if (
			['hidden', 'button', 'submit', 'reset', 'image'].includes(field.type) ||
			field.labels?.length ||
			field.title ||
			field.hasAttribute('aria-label') ||
			field.hasAttribute('aria-labelledby')
		)
			continue;
		const row = field.closest('tr')?.querySelector('td,th');
		const caption = field.closest('p')?.querySelector('label,strong');
		const sibling = field.previousElementSibling;
		const heading = field.parentElement?.previousElementSibling;
		for (const source of [row, caption, sibling, heading]) {
			if (!source || source.contains(field) || source.matches('input,textarea,select'))
				continue;
			const copy = source.cloneNode(true) as Element;
			copy.querySelectorAll('input,textarea,select,button,script,style').forEach((node) =>
				node.remove(),
			);
			const text = copy.textContent?.replace(/\s+/g, ' ').trim();
			if (!text || text.length > 96) continue;
			field.setAttribute('aria-label', text);
			break;
		}
	}
}

// The add-on normally starts jQuery tabs from an inline form script.
// Keep all incoming controls intact and connect only local panel IDs.
function connect(nav: HTMLUListElement, labelId: string) {
	const container = nav.parentElement;
	if (!container) return;
	const regions = new Map(
		Array.from(container.querySelectorAll<HTMLElement>('[id]'), (item) => [item.id, item]),
	);
	const links = nav.querySelectorAll<HTMLAnchorElement>(':scope > li > a');
	const tabs: Array<{ button: HTMLButtonElement; panel: HTMLElement }> = [];
	const list = nav.ownerDocument.createElement('div');
	list.className = 'sop-addon-tabs';
	list.setAttribute('role', 'tablist');
	list.setAttribute(
		'aria-labelledby',
		container.closest('[role="tabpanel"]')?.getAttribute('aria-labelledby') || labelId,
	);
	for (const link of links) {
		const target = link.getAttribute('href');
		if (!target?.startsWith('#')) return;
		const panel = regions.get(target.slice(1));
		if (!panel || nav.contains(panel) || panel.contains(nav)) return;
		const button = nav.ownerDocument.createElement('button');
		button.id = panel.id + '-switch';
		button.type = 'button';
		button.setAttribute('role', 'tab');
		button.setAttribute('aria-controls', panel.id);
		const name = (link.title || link.textContent || '').trim();
		button.textContent =
			!name || name === '+' ? wp.i18n.__('More options', 'siteorigin-panels') : name;
		list.append(button);
		tabs.push({ button, panel });
	}
	if (!tabs.length) return;
	function activate(index: number, focus = false) {
		tabs.forEach(({ button, panel }, i) => {
			panel.hidden = i !== index;
			button.tabIndex = i === index ? 0 : -1;
			button.setAttribute('aria-selected', String(i === index));
		});
		if (focus) tabs[index].button.focus();
	}
	nav.replaceWith(list);
	tabs.forEach(({ button, panel }, i) => {
		panel.setAttribute('role', 'tabpanel');
		panel.setAttribute('aria-labelledby', button.id);
		panel.style.removeProperty('display');
		panel.tabIndex = 0;
		button.addEventListener('click', () => activate(i));
		button.addEventListener('keydown', (event) => {
			if (!ownsMovementKey(event)) return;
			const direction = getComputedStyle(button).direction === 'rtl' ? -1 : 1;
			let next: number;
			switch (event.key) {
				case 'Home':
					next = 0;
					break;
				case 'End':
					next = tabs.length - 1;
					break;
				case 'ArrowLeft':
					next = (i - direction + tabs.length) % tabs.length;
					break;
				case 'ArrowRight':
					next = (i + direction + tabs.length) % tabs.length;
					break;
				default:
					return;
			}
			event.preventDefault();
			event.stopPropagation();
			activate(next, true);
		});
	});
	activate(0);
}

export function widgetOptions(root: HTMLElement, prefix: string, idBase: string) {
	if (
		!widgetOptionsName(
			prefix,
			idBase,
			root.querySelectorAll<HTMLInputElement>('input[type=hidden]'),
		)
	)
		return;
	const form = root.querySelector<HTMLElement>('.extended-widget-opts-form');
	if (!form) return;
	const section = root.ownerDocument.createElement('details');
	section.className = 'sop-widget-options';
	const title = root.ownerDocument.createElement('summary');
	title.id = 'sop-options-' + prefix.replace(/[^\w-]+/g, '-');
	title.textContent = wp.i18n.__('Widget Options', 'siteorigin-panels');
	form.replaceWith(section);
	section.append(title, form);
	form.querySelectorAll<HTMLUListElement>('ul[class*="-tabnav-ul"]').forEach((nav) =>
		connect(nav, title.id),
	);
	captions(form);
}
