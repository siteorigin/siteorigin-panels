import { composing } from './locale.ts';

/** Jetpack's sortable handle is pointer-only. Let the focused account URL
 * move its own item, and make the provider's original Remove links buttons
 * for the keyboard even when their inline href has been stripped. */
export function socialKeys(form: HTMLElement, notify: () => void) {
	const list = form.querySelector<HTMLElement>('.jetpack-social-icons-widget-list');
	const base = list?.dataset.urlIconId;
	if (!list || !base) return;
	const account = '.jetpack-widget-social-icons-url input';
	const remove = 'a.jetpack-widget-social-icons-remove-item-button';
	const row = '.jetpack-social-icons-widget-item';
	const hint = form.ownerDocument.createElement('span');
	hint.id = base + '-movement';
	hint.className = 'sop-sr-only';
	hint.textContent =
		wp.i18n.__('Move up', 'siteorigin-panels') +
		' Alt+↑ · ' +
		wp.i18n.__('Move down', 'siteorigin-panels') +
		' Alt+↓';
	list.before(hint);
	const sync = () => {
		list.querySelectorAll<HTMLInputElement>(account).forEach((field, index) => {
			// Jetpack's template assigns every item the same ID.
			field.id = base + '-' + index;
			if (field.placeholder)
				field.setAttribute('aria-label', field.placeholder + ' ' + (index + 1));
			field.setAttribute('aria-describedby', hint.id);
			field.setAttribute('aria-keyshortcuts', 'Alt+ArrowUp Alt+ArrowDown');
		});
		for (const link of list.querySelectorAll<HTMLAnchorElement>(remove)) {
			link.removeAttribute('href');
			link.removeAttribute('target');
			link.tabIndex = 0;
			link.setAttribute('role', 'button');
		}
	};
	sync();
	const observer = new MutationObserver(sync);
	observer.observe(list, { childList: true });
	const press = (event: KeyboardEvent) => {
		if (
			event.defaultPrevented ||
			composing(event) ||
			event.ctrlKey ||
			event.metaKey ||
			event.shiftKey
		)
			return;
		const field = event.target as HTMLElement;
		const item = field.closest<HTMLElement>(row);
		if (!item || item.parentElement !== list) return;
		if (
			field.matches(remove) &&
			!event.altKey &&
			!event.repeat &&
			(event.key === 'Enter' || event.key === ' ')
		) {
			event.preventDefault();
			event.stopPropagation();
			const sibling = item.nextElementSibling || item.previousElementSibling;
			field.click();
			const next =
				sibling?.querySelector<HTMLElement>(account) ??
				form.querySelector<HTMLElement>('.jetpack-social-icons-add-button');
			next?.focus();
		} else if (
			field.matches(account) &&
			event.altKey &&
			(event.key === 'ArrowUp' || event.key === 'ArrowDown')
		) {
			event.preventDefault();
			event.stopPropagation();
			const earlier = event.key === 'ArrowUp';
			const sibling = earlier ? item.previousElementSibling : item.nextElementSibling;
			if (!sibling?.matches(row)) return;
			list.insertBefore(item, earlier ? sibling : sibling.nextElementSibling);
			sync();
			field.focus();
			notify();
		}
	};
	list.addEventListener('keydown', press);
	return () => {
		observer.disconnect();
		list.removeEventListener('keydown', press);
		hint.remove();
	};
}
