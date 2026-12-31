import { string } from './layout.ts';

// Prebuilt styles can carry a URL#widthxheight instead of an attachment
// number. Show the two saved sources independently without fetching either.
function markedUrl(source: string) {
	if (!/^(?:(?:https?:)?\/\/[^/]|\/[^/])/i.test(source) || /[\s(){}<>"'\\;]/.test(source))
		return '';
	const parts = source.split('#', 3);
	if (parts.length !== 2 || !/^\d+x\d+$/.test(parts[1])) return '';
	if (parts[1].split('x').some((n) => !Number.isSafeInteger(Number(n)) || Number(n) <= 0))
		return '';
	try {
		const url = new URL(source, 'https://example.invalid');
		return url.username || url.password ? '' : source;
	} catch {
		return '';
	}
}

export function styleImage(id: unknown, url: unknown) {
	const source = string(id);
	const number = /^\d+$/.test(source) ? Number(source) : 0;
	const attachment = Number.isSafeInteger(number) ? number : 0;
	const external = attachment ? '' : markedUrl(source);
	const fallback = url === 'false' || url === '0' || url === 0 ? '' : string(url);
	return { attachment, external, fallback, present: !!(attachment || external || fallback) };
}
