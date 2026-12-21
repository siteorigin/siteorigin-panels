export const layoutClass = 'SiteOrigin_Panels_Widgets_Layout';

/** Older exports escaped PHP namespace separators once or twice.
 * Resolve a lookup key without rewriting the stored class spelling. */
export function className(id: string) {
	return id
		.replace(/&#(?:92|x5[cC]);/g, '\\')
		.replace(/\\+/g, '\\')
		.replace(/^\\/, '');
}

// PHP class lookup folds ASCII bytes, independent of the editor language.
const fold = (name: string) => name.replace(/[A-Z]/g, (letter) => letter.toLowerCase());
export const classKey = (name: string) => fold(className(name));
const layoutName = classKey(layoutClass);

/** Structural checks also run on imports before any providers are loaded. */
export function isLayoutClass(name: string) {
	return classKey(name) === layoutName;
}

/** An exact WordPress factory key always wins. Only use a class fallback
 * when it identifies a single registration, without changing saved data. */
export function registeredWidget<
	T extends { registeredClass?: string | false; installed?: boolean },
>(id: string, catalog: Record<string, T>): { definition: T; editor: string } | undefined {
	if (Object.prototype.hasOwnProperty.call(catalog, id))
		return { definition: catalog[id], editor: id };
	const expected = fold(id);
	let result: { definition: T; editor: string } | undefined;
	for (const [key, definition] of Object.entries(catalog)) {
		const editor = definition?.registeredClass ?? key;
		if (
			typeof editor !== 'string' ||
			!definition ||
			definition.installed === false ||
			fold(editor) !== expected
		)
			continue;
		if (result) return;
		result = { definition, editor };
	}
	return result;
}

/** Match Layout::widgetClass for unknown plugins as well as installed
 * widgets. PHP identifiers allow non-ASCII bytes, including UTF-8. */
export function validWidgetClass(value: unknown): value is string {
	return (
		typeof value === 'string' &&
		/^[a-zA-Z_\u0080-\u{10ffff}][a-zA-Z0-9_\\\u0080-\u{10ffff}]*$/u.test(className(value))
	);
}
