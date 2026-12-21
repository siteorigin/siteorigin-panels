/** Keep all preferences usable with scripts disabled or a search in progress. */
const pane = document.querySelector<HTMLElement>('[data-so-preferences]');
if (pane) {
	const search = pane.querySelector<HTMLInputElement>('[type="search"]')!;
	const links = Array.from(pane.querySelectorAll<HTMLAnchorElement>('nav a'));
	const sections = Array.from(pane.querySelectorAll<HTMLElement>('section'));
	const empty = pane.querySelector<HTMLElement>('[data-no-results]')!;
	const normalize = (s: string) =>
		s
			.trim()
			.toLocaleLowerCase()
			.normalize('NFD')
			.replace(/[\u0300-\u036f]/g, '');
	const selected = () => links.find((link) => link.hash === location.hash) || links[0];
	const display = () => {
		const words = normalize(search.value).split(/\s+/);
		const find = words[0] !== '';
		const active = selected();
		for (const link of links) {
			if (!find && link === active) link.setAttribute('aria-current', 'location');
			else link.removeAttribute('aria-current');
		}
		for (const section of sections) {
			const fields = Array.from(section.querySelectorAll<HTMLElement>('[data-field]'));
			for (const field of fields) {
				const index = normalize((field.textContent || '') + ' ' + field.dataset.field);
				field.hidden = find && !words.every((word) => index.includes(word));
			}
			section.hidden = find
				? fields.every((field) => field.hidden)
				: '#' + section.id !== active.hash;
		}
		empty.hidden = sections.some((section) => !section.hidden);
	};
	search.hidden = false;
	search.addEventListener('input', display);
	window.addEventListener('hashchange', () => {
		search.value = '';
		display();
	});
	for (const link of links) {
		link.addEventListener('click', (event) => {
			if (event.metaKey || event.ctrlKey || event.shiftKey) return;
			event.preventDefault();
			history.pushState(null, '', link.hash);
			search.value = '';
			display();
			pane.querySelector<HTMLElement>('section:not([hidden]) h2')?.focus({
				preventScroll: true,
			});
		});
	}
	pane.addEventListener(
		'invalid',
		(event) => {
			if (!(event.target instanceof HTMLElement)) return;
			const section = event.target.closest('section');
			if (section?.hidden) {
				history.replaceState(null, '', '#' + section.id);
				search.value = '';
				display();
			}
		},
		true,
	);
	display();
}
export {};
