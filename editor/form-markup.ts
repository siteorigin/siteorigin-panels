// WordPress providers can print complete controls. Insert only passive
// markup. Admin scripts initialize controls using WordPress events.
export function mountForm(node: HTMLElement, markup: string) {
	const template = node.ownerDocument.createElement('template');
	template.innerHTML = markup;
	const body = template.content;
	body.querySelectorAll(
		'script,style,iframe,embed,object,link,meta,base,svg,math,template,noscript',
	).forEach((element) => element.remove());
	body.querySelectorAll('*').forEach((element) => {
		for (const { name, value } of Array.from(element.attributes)) {
			if (
				/^on/i.test(name) ||
				['form', 'formaction', 'srcdoc', 'srcset', 'action', 'autofocus', 'is'].includes(
					name,
				)
			)
				element.removeAttribute(name);
			if (name === 'style' && !/^\s*display\s*:\s*none\s*;?\s*$/i.test(value))
				element.removeAttribute('style');
			if (
				['href', 'src', 'xlink:href', 'poster'].includes(name) &&
				!/^\s*(?:https?:\/\/|\/(?!\/)|#)/i.test(value)
			)
				element.removeAttribute(name);
		}
		if (element.tagName === 'BUTTON') element.setAttribute('type', 'button');
		if (
			element.tagName === 'INPUT' &&
			['submit', 'image', 'reset'].includes((element as HTMLInputElement).type)
		)
			element.setAttribute('type', 'button');
		if (element.tagName === 'A') {
			element.setAttribute('target', '_blank');
			element.setAttribute('rel', 'noopener noreferrer');
		}
	});
	body.querySelectorAll('form').forEach((form) =>
		form.replaceWith(...Array.from(form.childNodes)),
	);
	node.replaceChildren(body);
}
