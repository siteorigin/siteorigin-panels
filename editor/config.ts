import { fields, string, type Data, type Layout, type Widget } from './layout.ts';
import { available, caption, plainLabel } from './widget-catalog.ts';
import { colorKey, type CountLimits } from './presets.ts';
import type { Supports } from './supports.ts';
import { classKey, className, registeredWidget } from './widget-class.ts';

export { className, layoutClass } from './widget-class.ts';
export const loopClass = 'SiteOrigin_Panels_Widgets_PostLoop';
export const blockName = 'siteorigin-panels/layout-block';
export const endpoint = '/siteorigin-panels/v3/';

export type WidgetDefinition = {
	name: string;
	title?: string;
	installed?: boolean;
	registeredClass?: string | false;
	panels_title?: unknown;
	panels_title_check_sub_fields?: unknown;
	description?: string;
	icon?: string;
	id_base: string;
	isBundle?: boolean;
	acf?: boolean;
	formExtensions?: boolean;
	groups?: string[] | string;
};
export type Scope = 'row' | 'cell' | 'widget';
export type StyleField = {
	name?: string;
	label?: string;
	type: string;
	group?: string;
	description?: string;
	default?: unknown;
	options?: Record<string, string>;
	fields?: Record<string, StyleField>;
	priority?: number;
	min?: number;
	max?: number;
	step?: number;
	multiple?: boolean;
	alpha?: boolean;
	placeholder?: string;
};
export type Group = { name?: string; label?: string; priority?: number };
export type StyleContext = {
	type: Scope;
	style: Data;
	widgetClass?: string;
	cellIndex?: number;
	builderType?: string;
};
export type BuilderInput = {
	value: unknown;
	builderType?: string;
	layoutOrder?: unknown;
	onChange: (layout: Layout) => void;
	supports?: Partial<Supports>;
};
export type LayoutInput = {
	value: unknown;
	builderType?: string;
	layoutOrder?: unknown;
	layoutWidget?: boolean;
	onChange: (layout: Layout | string) => void;
	supports?: Partial<Supports>;
};
export type LegacyOptions = {
	user?: unknown;
	default_columns?: unknown;
	column_sizes?: Record<string, unknown>;
	instant_open?: unknown;
	contextual?: { default_widgets?: unknown; actions?: Config['contextualActions'] };
	wpColorPickerOptions?: { palettes?: unknown };
	row_color?: { default?: string; migrations?: Record<string, string> };
	live_editor_swap_widgets?: unknown;
	row_layouts?: unknown;
	widget_dialog_tabs?: unknown;
	text_widget?: string;
};
export type Config = {
	toolsUrl?: string;
	canUpload?: boolean;
	styleFormTypes?: string[];
	styleOverrides?: Record<string, Partial<Record<Scope, Record<string, StyleField>>>>;
	mediaWidgets?: Record<
		string,
		Record<string, { default?: unknown; enum?: string[]; minimum?: number; maximum?: number }>
	>;
	layoutOrders?: import('./block-order.ts').LayoutOrders;
	postLoop?: {
		templates: Record<string, string>;
		defaultTemplate?: string;
		types: Record<string, string>;
		taxonomies: Record<string, { label: string; types: string[]; restBase?: string }>;
	};
	legacyOptions?: LegacyOptions;
	legacyLayout?: { toolsUrl: string; editorUrl: string };
	widgetFormAjax?: { url: string; nonce: string; only?: string[] };
	widgetExtensionAjax?: { url: string; nonce: string };
	seo?: { yoast?: boolean; rankMath?: boolean; aioseo?: boolean; seopress?: boolean };
	documentVersion?: string;
	postRoute?: string;
	firstLayout?: boolean;
	layoutSources?: Record<string, { title: string; external: boolean }>;
	layoutTabs?: { prebuilt?: string; import?: string };
	columnCount?: CountLimits;
	directoryEnabled?: boolean;
	builderType?: string;
	builderSupports?: Record<string, boolean>;
	layoutBuilderSupports?: boolean;
	contextualActions?: Partial<
		Record<
			'widget' | 'row' | 'cell' | 'builder',
			Record<string, { title: string; priority?: number; confirm?: boolean }>
		>
	>;
	postId: number;
	widgets: Record<string, WidgetDefinition>;
	historicWidgets?: Record<string, string>;
	styles: Record<Scope, Record<string, StyleField>>;
	styleGroups: Record<Scope, Record<string, Group>>;
	measurements?: string[];
	rowColors: Record<
		string,
		| string
		| {
				name: string;
				color?: string;
				active?: string;
				inactive?: string;
				cell_divider?: string;
				cell_divider_hover?: string;
		  }
	>;
	settings: Data;
	layouts: Record<string, { name: string; description?: string }>;
	previewStyles: string[];
	previewThemeCss?: string;
	ajaxUrl: string;
	nonce: string;
};

export type Bundle = {
	analysis?: (content: string) => string;
	Fields: React.ComponentType<{
		widgetClass: string;
		value: Data;
		onChange: (value: Data) => void;
	}>;
	hasWidget: (name: string) => boolean;
	widgets: Record<string, { name: string; id: string; slug: string; blockName: string }>;
};
declare global {
	interface Window {
		panelsOptions?: LegacyOptions;
		SiteOriginPanelsConfig?: Config;
		SiteOriginWidgets?: Bundle;
		jQuery?: {
			(node: unknown): any;
			Event?(name: string): { isDefaultPrevented(): boolean };
		};
		tinymce?: { get: (id: string) => any };
	}
}
/** Bundle 1.x copies the Page Builder script to Gutenberg's editor iframe,
 * but omits the inline configuration that precedes it. A canvas already
 * sharing the host's WordPress APIs should use that post's configuration. */
function fromEditorCanvas(): Config | undefined {
	try {
		if (
			window.SiteOriginPanelsConfig ||
			!window.frameElement?.matches('iframe[name="editor-canvas"]') ||
			!window.parent.SiteOriginPanels?.mount
		)
			return;
		return window.parent.SiteOriginPanelsConfig;
	} catch {
		// A detached or cross-origin frame cannot share an editor.
		return;
	}
}
const canvasConfig = fromEditorCanvas();
export const inEditorCanvas = !!canvasConfig;
export const config: Config = window.SiteOriginPanelsConfig ||
	canvasConfig || {
		postId: 0,
		widgets: {},
		styles: { row: {}, cell: {}, widget: {} },
		styleGroups: { row: {}, cell: {}, widget: {} },
		settings: {},
		rowColors: {},
		layouts: {},
		previewStyles: [],
		ajaxUrl: '',
		nonce: '',
	};
export function post<T>(path: string, data: Data, signal?: AbortSignal) {
	return wp.apiFetch<T>({
		path: endpoint + path,
		method: 'POST',
		data: { postId: config.postId, ...data },
		signal,
	});
}
export function legacy(): LegacyOptions {
	// Extensions can update the historical options object after it loads.
	return { ...config.legacyOptions, ...window.panelsOptions };
}
export function accountId() {
	const id = Number(legacy().user);
	return Number.isSafeInteger(id) && id > 0 ? id : 0;
}
/** A multisite network can serve several dashboards on the same origin. */
export function storageKey(name: 'clipboard' | 'recent') {
	return (
		'siteorigin.panels.' +
		name +
		'.' +
		accountId() +
		'.' +
		new URL(config.ajaxUrl, location.href).pathname
	);
}
/** Match the server's replacement classes without changing the saved class
 * or showing duplicate choices in the widget library. */
const calendars = [
	'WP_Widget_Calendar',
	'PLL_Widget_Calendar',
	'WP_Syntex\\Polylang\\Widgets\\Calendar',
];
export function widgetDefinition(id: string): WidgetDefinition | undefined {
	const key = className(id);
	const match = registeredWidget(key, config.widgets);
	if (match) return match.definition;
	if (key === 'AMP_Widget_Text') return config.widgets.WP_Widget_Text;
	if (calendars.includes(key))
		return Object.values(config.widgets).find((w) => w.id_base === 'calendar');
}
export function widgetEditor(key: string): string {
	return registeredWidget(key, config.widgets)?.editor ?? key;
}
export function textWidget() {
	const key = className(string(legacy().text_widget).trim());
	return key && widgetDefinition(key) ? key : 'WP_Widget_Text';
}
export function layoutTab(key: 'prebuilt' | 'import', fallback: string): string | undefined {
	if (!config.layoutTabs) return fallback;
	const title = config.layoutTabs[key];
	if (typeof title === 'string') return display(title).trim() || fallback;
}
export function libraryLabel() {
	return config.layoutTabs && typeof config.layoutTabs.import !== 'string'
		? wp.i18n.__('Layouts', 'siteorigin-panels')
		: wp.i18n.__('Layouts and import', 'siteorigin-panels');
}
export function display(value: string): string {
	// Decode text entities occasionally returned by older widget registries.
	if (!value.includes('&')) return value;
	const el = document.createElement('textarea');
	el.innerHTML = value.replace(/</g, '&lt;');
	return el.value;
}
function historicLabel(id: string) {
	const catalog = config.historicWidgets;
	if (!catalog) return '';
	if (Object.prototype.hasOwnProperty.call(catalog, id)) return string(catalog[id]);
	const key = classKey(id);
	for (const name of Object.keys(catalog))
		if (classKey(name) === key) return string(catalog[name]);
	return '';
}
// Provider changes in another tab do not reload this editor. A filter may
// resolve only some instances, so update the card that requested the form.
const liveProviders = new Map<string, string | null>();
export let providerRevision = 0;
export function providerStatus(widget: Widget, name: string | null) {
	const previous = liveProviders.get(widget.key);
	if (name !== null && available(widgetDefinition(widget.info.class)))
		liveProviders.delete(widget.key);
	else liveProviders.set(widget.key, name);
	if (previous !== liveProviders.get(widget.key)) providerRevision++;
}
export function widgetUnavailable(widget: Widget) {
	if (liveProviders.has(widget.key)) return liveProviders.get(widget.key) === null;
	const key = className(widget.info.class);
	return (
		!available(widgetDefinition(key)) &&
		!historicLabel(key) &&
		!window.SiteOriginWidgets?.hasWidget(key)
	);
}
export function label(id: string, card?: string) {
	const key = className(id);
	const widget = widgetDefinition(key);
	return display(
		string(widget?.name) ||
			string(widget?.title) ||
			window.SiteOriginWidgets?.widgets[key]?.name ||
			historicLabel(key) ||
			(card && liveProviders.get(card)) ||
			key,
	);
}
export function widgetTitle(widget: Widget) {
	return string(widget.info.label).trim() || label(widget.info.class, widget.key);
}
export function widgetSubtitle(widget: Widget, fallback?: 'description') {
	const spec = widgetDefinition(widget.info.class);
	const text = caption(widget.instance, spec);
	// A widget can suppress instance captions, including titles inside
	// repeaters. On its card use the registered description in that case.
	return display(text || (fallback === 'description' ? plainLabel(spec?.description) : ''));
}
export function rowColorKey(id: unknown) {
	return colorKey(id, config.rowColors, legacy().row_color);
}
export function rowColor(id: unknown) {
	const spec = config.rowColors[rowColorKey(id)];
	const value: Exclude<Config['rowColors'][string], string> =
		typeof spec === 'string' ? { name: spec, color: spec } : spec;
	const active = value?.active || value?.color || value?.inactive;
	if (!active) return;
	return {
		'--sop-row-active': active,
		'--sop-row-rest': value?.inactive || active,
		'--sop-divider': value?.cell_divider,
		'--sop-divider-hover': value?.cell_divider_hover,
	};
}
export function failure(reason: unknown) {
	const status = Number(fields(fields(reason).data).status);
	const message = string(fields(reason).message);
	return (
		(status ? status + ' · ' : '') +
		(message
			? display(message)
			: wp.i18n.__('Could not complete the request. Please try again.', 'siteorigin-panels'))
	);
}
