const prefix = 'siteorigin.panels.';

/** An unrelated listener must not interrupt a completed editor transaction. */
export function reportExtensionError(error: unknown, name: string) {
	try {
		wp.hooks?.doAction(prefix + 'extensionError', error, name);
	} catch {
		// The reporter is itself an extension.
	}
}

export function announce(name: string, ...args: unknown[]) {
	try {
		wp.hooks?.doAction(prefix + name, ...args);
	} catch (error) {
		reportExtensionError(error, name);
	}
}

type Filter =
	| 'beforeApplyWidget'
	| 'convertWidget'
	| 'documentVisibilityRules'
	| 'libraryActions'
	| 'menuActions'
	| 'styleControl'
	| 'styleFields'
	| 'widgetVisible';

/** A failed save filter must stop the save. Optional controls and native
 * conversions have different fallbacks, so let each caller handle failure. */
export function editorFilter<T>(
	name: Filter,
	initial: T,
	...args: unknown[]
): { ok: true; value: T } | { ok: false; error: unknown } {
	try {
		return {
			ok: true,
			value: wp.hooks?.applyFilters(prefix + name, initial, ...args) ?? initial,
		};
	} catch (error) {
		reportExtensionError(error, name);
		return { ok: false, error };
	}
}
