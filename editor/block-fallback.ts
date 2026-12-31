import type { Data } from './layout.ts';

/** A styled paragraph around a Hero [buttons] group used to put a div
 * inside a p. Parsing the portable copy splits it into three siblings.
 * Restore only those boundaries for Gutenberg's token comparison. Never
 * use the original HTML as a replacement for the parsed attribute. */
export function legacyButtonParagraphs(attributes: Data, source?: string): Data {
	const html = attributes.soFallback;
	const marker = '<div class="sow-hero-buttons">';
	if (
		typeof source !== 'string' ||
		typeof html !== 'string' ||
		html === source ||
		!source.startsWith('<div class="so-content">') ||
		!html.includes('</p>' + marker)
	)
		return attributes;

	const parts = source.split(marker);
	if (parts.length === 1) return attributes;
	const inert = document.createElement('template');
	inert.innerHTML = html;
	const groups = inert.content.querySelectorAll('div.sow-hero-buttons');
	if (groups.length !== parts.length - 1) return attributes;
	let restored = false;
	groups.forEach((group, i) => {
		if (!/<p(?:\s[^<>]*)?>$/.test(parts[i]) || !parts[i + 1].includes('</div></p>')) return;
		const before = group.previousSibling;
		const after = group.nextSibling;
		if (
			before?.nodeName !== 'P' ||
			before.hasChildNodes() ||
			after?.nodeName !== 'P' ||
			after.hasChildNodes() ||
			(after as Element).hasAttributes()
		)
			return;
		before.appendChild(group);
		after.remove();
		restored = true;
	});
	return restored ? { ...attributes, soFallback: inert.innerHTML } : attributes;
}
