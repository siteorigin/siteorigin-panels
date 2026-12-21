/** Preserve the primary WordPress action, including any hooks a host attached. */
declare const soPanelsAddNew: { label: string; url: string };
const primary = document.querySelector<HTMLAnchorElement>('.wrap a.page-title-action');
if (primary && typeof soPanelsAddNew !== 'undefined' && !document.querySelector('[data-so-new]')) {
	const link = document.createElement('a');
	link.className = 'page-title-action';
	link.dataset.soNew = '';
	link.textContent = soPanelsAddNew.label;
	link.href = soPanelsAddNew.url;
	primary.after(' ', link);
}
export {};
