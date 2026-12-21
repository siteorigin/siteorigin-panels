import { widgetOptionsName } from './controls.ts';

const { __ } = wp.i18n;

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
		button.textContent = !name || name === '+' ? __('More options', 'siteorigin-panels') : name;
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
	title.textContent = __('Widget Options', 'siteorigin-panels');
	form.replaceWith(section);
	section.append(title, form);
	form.querySelectorAll<HTMLUListElement>('ul[class*="-tabnav-ul"]').forEach((nav) =>
		connect(nav, title.id),
	);
}
