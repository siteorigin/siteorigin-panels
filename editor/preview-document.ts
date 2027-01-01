import type { Page } from './layout.ts';
import { isLayoutClass } from './widget-class.ts';

function dynamic(value: unknown, depth = 0): boolean {
	if (typeof value === 'string')
		return value.includes('[') || /^\s*https?:\/\/\S+\s*$/im.test(value);
	if (!value || typeof value !== 'object') return false;
	return depth > 64 || Object.values(value).some((item) => dynamic(item, depth + 1));
}

/**
 * Only explicitly listed widgets may reuse an isolated document. Any
 * shortcode, nested builder, embed or scripted widget needs a fresh document
 * so controls and resources cannot carry state into a different preview.
 */
export function plainLayout(
	page: Page,
	markup: string,
	classes: unknown = ['WP_Widget_Text', 'WP_Widget_Custom_HTML'],
): boolean {
	if (
		/<(?:script|noscript|form|object|embed|iframe|link|audio|video|canvas|style|template)\b|\bdata-wp-interactive\b/i.test(
			markup,
		)
	)
		return false;
	if (!Array.isArray(classes) || !classes.length) return false;
	const allowed = new Set(classes);
	return page.rows.every((row) =>
		row.columns.every((column) =>
			column.widgets.every((widget) => {
				const name = widget.info.class;
				return allowed.has(name) && !isLayoutClass(name) && !dynamic(widget.instance);
			}),
		),
	);
}

// This shell contains only policy, registered stylesheet links and managed
// elements. No post content or generated CSS goes through the HTML parser here.
export function shell(
	styles: string[],
	interactive: boolean,
	direction: string,
	language: string,
	postLayout?: 'constrained' | 'padded' | '',
): string {
	const lang = /^[A-Za-z][A-Za-z0-9_-]{1,34}$/.test(language)
		? language.replace(/_/g, '-')
		: 'en';
	// Scope WordPress's content constraint to the layout as a whole. If the
	// class is placed directly on main, the theme will resize every individual
	// child, including extension output with its own sizing rules.
	const constrained = postLayout === 'padded' || postLayout === 'constrained';
	const policy =
		"default-src 'none'; script-src 'none'; style-src 'unsafe-inline' https: http:; img-src data: https: http:; font-src data: https: http:; form-action 'none'; base-uri 'none';";
	const links = styles
		.map((href) => {
			const link = document.createElement('link');
			link.rel = 'stylesheet';
			link.href = href;
			link.referrerPolicy = 'no-referrer';
			return /^https?:/.test(link.href) ? link.outerHTML : '';
		})
		.join('');
	return (
		'<!doctype html><html lang="' +
		lang +
		'" dir="' +
		(direction === 'rtl' ? 'rtl' : 'ltr') +
		'"><head><meta charset="utf-8">' +
		'<meta name="referrer" content="no-referrer"><meta http-equiv="Content-Security-Policy" content="' +
		policy +
		'">' +
		// Preserve the theme's own sizing even when it uses only an
		// element selector. A preview fallback must lose that cascade.
		'<style>:where(img){max-width:100%;height:auto}</style>' +
		links +
		'<style>html,body{margin:0!important;padding:0!important}:where(body){font:16px/1.6 -apple-system,system-ui,sans-serif;color:#172837;background:white}main[data-so-preview]{display:flow-root;margin:0 auto;padding:1px 0}body>main[data-so-preview]{max-width:100%}[data-so-embed]{display:grid;place-items:center;text-align:center;overflow-wrap:anywhere;background:#e9eff5;color:#43566a;border:1px solid #ccdae7;padding:12px;box-sizing:border-box;max-width:100%;min-height:64px;max-height:75vh;font:500 15px/1.5 system-ui,sans-serif}</style>' +
		'<style data-so-theme></style><style data-so-managed></style>' +
		(interactive
			? '<style>[data-so-edit]{cursor:pointer}[data-so-edit]:is(:hover,:focus-visible,[data-so-highlight]){outline:2px solid #1574b9!important;outline-offset:-2px;box-shadow:0 0 0 3px #fff8}[data-so-edit] :is(a,button,input,textarea,select){pointer-events:none!important}</style>'
			: '') +
		'</head><body' +
		(direction === 'rtl' ? ' class="rtl"' : '') +
		'>' +
		(constrained
			? '<div class="wp-block-post-content is-layout-constrained' +
				(postLayout === 'padded' ? ' has-global-padding' : '') +
				'">'
			: '') +
		'<main data-so-preview></main>' +
		(constrained ? '</div>' : '') +
		'</body></html>'
	);
}

export function replaceContents(
	doc: Document,
	html: string,
	css: string,
	embed: string,
	themeCss = '',
) {
	const root = doc.querySelector<HTMLElement>('main[data-so-preview]');
	const theme = doc.head?.querySelector<HTMLStyleElement>('style[data-so-theme]');
	const managed = doc.head?.querySelector<HTMLStyleElement>('style[data-so-managed]');
	if (!root || !managed) return;
	const inert = doc.createElement('template');
	inert.innerHTML = html;
	inert.content
		.querySelectorAll('script,noscript,link,base,meta,template')
		.forEach((node) => node.remove());
	for (const node of inert.content.querySelectorAll<HTMLElement>('*')) {
		if (node.matches('iframe,object,embed')) {
			// Keep embedded widgets visible and clickable without connecting to
			// the provider. Hidden and zero-size embeds must stay invisible.
			const w = parseFloat(node.getAttribute('width') || '');
			const h = parseFloat(node.getAttribute('height') || '');
			if (node.hidden || node.style?.display === 'none' || w === 0 || h === 0) {
				node.remove();
				continue;
			}
			const placeholder = doc.createElement('div');
			placeholder.setAttribute('data-so-embed', '');
			placeholder.style.aspectRatio =
				w > 0 && h > 0 && Number.isFinite(w / h) ? String(w / h) : '16/9';
			const title = node.getAttribute('title')?.trim().slice(0, 100);
			placeholder.textContent = title ? title + ' · ' + embed : embed;
			node.replaceWith(placeholder);
			continue;
		}
		for (const name of node.getAttributeNames()) {
			if (
				/^on/i.test(name) ||
				[
					'autofocus',
					'contenteditable',
					'data-so-edit',
					'data-so-highlight',
					'data-so-managed',
					'data-so-theme',
					'data-so-preview',
					'data-so-embed',
					'formaction',
					'ping',
					'target',
					'download',
				].includes(name)
			)
				node.removeAttribute(name);
		}
		if (node.matches('a,area,button,input,select,textarea,[tabindex],summary'))
			node.tabIndex = -1;
		if (node.matches('audio,video')) node.removeAttribute('autoplay');
	}
	// The full response includes row wrappers, column styles and widget CSS.
	// Replace them together, including removal of rules no longer returned.
	if (theme && theme.textContent !== themeCss) theme.textContent = themeCss;
	managed.textContent = css;
	root.replaceChildren(inert.content);
	return root;
}

export type Device = 'desktop' | 'tablet' | 'mobile';

// Settings::width() accepts breakpoints up to 10,000 CSS pixels. Desktop
// needs the first pixel outside both inclusive media queries.
const maxBreakpoint = 10000;
const maxHeight = 12000;

/** A narrow editor pane must not silently turn the desktop view into a
 * mobile page. Size the CSS viewport first, then scale the rendered frame. */
export function viewport(
	device: Device,
	available: number,
	fit: boolean,
	settings: Record<string, unknown>,
) {
	function width(key: string, fallback: number) {
		const value = parseInt(String(settings[key]), 10);
		return Number.isFinite(value) && value >= 200 ? Math.min(value, maxBreakpoint) : fallback;
	}
	const mobile = width('mobile-width', 780);
	const tablet = width('tablet-width', 1024);
	const pixels =
		device === 'mobile'
			? Math.min(390, mobile)
			: device === 'tablet'
				? Math.max(mobile + 1, Math.min(820, tablet))
				: Math.min(
						maxBreakpoint + 1,
						Math.max(1280, mobile + 1, tablet + 1, Math.floor(available)),
					);
	const scale = available > 0 && fit ? Math.min(1, available / pixels) : 1;
	return { pixels, scale };
}

/** Fitting an ultrawide layout on a phone can otherwise request a frame
 * tens of thousands of pixels tall. Limit its area to a 4096² CSS surface.
 * The frame scrolls vertically while keeping its media-query width. */
export function fittedHeight(available: number, pixels: number, scale: number) {
	const areaLimit = Math.floor((4096 * 4096) / pixels);
	return Math.min(maxHeight, areaLimit, Math.ceil(available / scale));
}

/**
 * A 100vh row grows with its own iframe. Fitting the frame to that row plus
 * the next one on every resize would enlarge both indefinitely. Measure at
 * the canvas height too. When content depends on viewport height, keep that
 * viewport and clip any unused space. Ordinary tall layouts still fit in full.
 */
export function previewExtent(frame: HTMLIFrameElement, root: HTMLElement, inline: boolean) {
	const cap = inline ? maxHeight : 1600;
	const clamp = (px: number) => Math.max(92, Math.min(cap, px));
	const screen = clamp(frame.ownerDocument.defaultView?.innerHeight || 768);
	const measure = () => Math.ceil(root.getBoundingClientRect().height) + 4;
	const current = frame.contentWindow?.innerHeight;
	const measured = measure();
	const full = clamp(measured);
	const probe = current === screen ? full : screen;
	if (current !== probe) {
		const original = frame.style.height;
		let second: number;
		try {
			frame.style.height = probe + 'px';
			second = measure();
		} finally {
			frame.style.height = original;
		}
		if (Math.abs(second - measured) > 1) {
			const atScreen = current === screen ? measured : second;
			return { frame: screen, visible: Math.min(screen, clamp(atScreen)) };
		}
	}
	return { frame: full, visible: full };
}
