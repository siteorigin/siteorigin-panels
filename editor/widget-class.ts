export const layoutClass = 'SiteOrigin_Panels_Widgets_Layout';

/** Older exports escaped PHP namespace separators once or twice.
 * Resolve a lookup key without rewriting the stored class spelling. */
export function className(id: string) {
	return id
		.replace(/&#(?:92|x5[cC]);/g, '\\')
		.replace(/\\+/g, '\\')
		.replace(/^\\/, '');
}

/** Match Layout::widgetClass for unknown plugins as well as installed
 * widgets. PHP identifiers allow non-ASCII bytes, including UTF-8. */
export function validWidgetClass(value: unknown): value is string {
	return (
		typeof value === 'string' &&
		/^[a-zA-Z_\u0080-\u{10ffff}][a-zA-Z0-9_\\\u0080-\u{10ffff}]*$/u.test(className(value))
	);
}
