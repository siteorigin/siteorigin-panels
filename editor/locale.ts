// The WordPress user, browser and post can all have different languages.
// The containing admin document supplies the one used for editing.
let source: string | undefined;
let locale: string | undefined;
export function editorLocale() {
	const language = typeof document === 'undefined' ? '' : document.documentElement?.lang || '';
	if (language === source) return locale;
	source = language;
	const tag = language.trim().replace(/_/g, '-');
	try {
		locale = tag ? Intl.getCanonicalLocales(tag)[0] : undefined;
	} catch {
		// Some multilingual sites supply a private locale suffix.
		const base = tag.split('-')[0];
		locale = /^[a-z]{2,3}$/i.test(base) ? base : undefined;
	}
	return locale;
}

export function searchCase(value: string) {
	return value.normalize('NFC').toLocaleLowerCase(editorLocale());
}

export function composing(event: KeyboardEvent) {
	// Safari can report the final key in a composition as key code 229.
	return event.isComposing || event.keyCode === 229;
}
