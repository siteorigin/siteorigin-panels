import { config, failure, legacy, post, widgetTitle, widgetSubtitle } from './config.ts';
import { usePostId } from './context.ts';
import { canReturn, ownsMovementKey } from './focus.ts';
import { indexTargets, widgetAt, previewLayout, type Page, type Target } from './layout.ts';
import {
	plainLayout,
	shell,
	replaceContents,
	viewport,
	fittedHeight,
	previewExtent,
	type Device,
} from './preview-document.ts';
import { editable, permissions, type Supports } from './supports.ts';
import { restorePosition } from './preview-position.ts';
import { linkWidgets } from './preview-links.ts';
import { Busy, Button, Message, Switch } from './ui.tsx';
const { useEffect, useRef, useState, useLayoutEffect } = wp.element;
const { sprintf } = wp.i18n;

export type { Device } from './preview-document.ts';
type Response = {
	html: string;
	css: string;
	contentPreview?: string;
	previewLang?: string;
	previewDir?: 'ltr' | 'rtl';
	postLayout?: 'constrained' | 'padded' | '';
};
type Snapshot = {
	page: Page;
	widgetKeys?: Map<string, number>;
	response: Response;
	frameKey: string;
	source: string;
};
type Props = {
	supports?: Supports;
	page: Page;
	edit?: (target: Target) => void;
	device?: Device;
	live?: boolean;
	postLayout?: boolean;
	editing?: boolean;
	inline?: boolean;
	fit?: boolean;
	measured?: (size: string) => void;
	dismiss?: () => void;
	title?: string;
};

// The preview measures its document and then updates its parent frame.
// Writing those dimensions inside a ResizeObserver callback can prevent
// WebKit from delivering a sibling's resize during the same layout pass.
function watchSize(node: Element, update: () => void, viewport?: Window | null) {
	let pending: number | undefined;
	function request() {
		if (pending !== undefined) return;
		pending = requestAnimationFrame(() => {
			pending = undefined;
			update();
		});
	}
	const observer = new ResizeObserver(request);
	observer.observe(node);
	viewport?.addEventListener('resize', request);
	update();
	return () => {
		observer.disconnect();
		viewport?.removeEventListener('resize', request);
		if (pending !== undefined) cancelAnimationFrame(pending);
	};
}

export function Devices({ device, set }: { device: Device; set: (device: Device) => void }) {
	return (
		<Switch
			compact
			label={wp.i18n.__('Preview width', 'siteorigin-panels')}
			value={device}
			onChange={set}
			choices={[
				{
					id: 'desktop',
					icon: 'desktop',
					label: wp.i18n.__('Desktop', 'siteorigin-panels'),
				},
				{ id: 'tablet', icon: 'tablet', label: wp.i18n.__('Tablet', 'siteorigin-panels') },
				{ id: 'mobile', icon: 'mobile', label: wp.i18n.__('Mobile', 'siteorigin-panels') },
			]}
		/>
	);
}

// The language picker belongs to the current post, not every referenced
// record shown in a template or queried by a block. A new translation can
// have a selection before Polylang has attached anything to its draft.
function usePreviewLanguage(postId: number) {
	const current = postId === config.postId;
	const [language, select] = useState(
		() => document.querySelector<HTMLSelectElement>('select#post_lang_choice')?.value,
	);
	useEffect(() => {
		if (!current) return;
		function changed() {
			select(document.querySelector<HTMLSelectElement>('select#post_lang_choice')?.value);
		}
		function listen(event: Event) {
			if ((event.target as HTMLElement | null)?.id === 'post_lang_choice') changed();
		}
		changed();
		document.addEventListener('change', listen, true);
		return () => document.removeEventListener('change', listen, true);
	}, [current]);
	return current ? language || undefined : undefined;
}

export function Preview({
	page,
	edit,
	device = 'desktop',
	live = false,
	postLayout = false,
	editing = false,
	inline = false,
	fit = true,
	measured,
	dismiss,
	title,
	supports,
}: Props) {
	const postId = usePostId();
	const previewLanguage = usePreviewLanguage(postId);
	const frame = useRef<HTMLIFrameElement>(null);
	const holder = useRef<HTMLDivElement>(null);
	const [space, resize] = useState({ width: 0, height: 0, canvas: 0 });
	const { pixels, scale } = viewport(device, space.width, fit, config.settings);
	useLayoutEffect(() => {
		const node = holder.current;
		if (!node || !(live || inline)) return;
		const host = node.ownerDocument.defaultView;
		// In an inline block the canvas sets the CSS viewport, while the
		// theme's constrained content column sets the available row width.
		// They can change separately when toggling device or sidebar modes.
		function sync() {
			if (!node) return;
			const width = node.clientWidth;
			const height = live ? node.clientHeight : 0;
			const canvas = inline ? Math.max(width, host?.innerWidth || 0) : 0;
			resize((prev) =>
				prev.width === width && prev.height === height && prev.canvas === canvas
					? prev
					: { width, height, canvas },
			);
		}
		return watchSize(node, sync, inline ? host : undefined);
	}, [live, inline]);
	useLayoutEffect(() => {
		if (!inline) return;
		const root =
			frame.current?.contentDocument?.querySelector<HTMLElement>('main[data-so-preview]');
		if (root) root.style.width = space.width + 'px';
	}, [inline, space.width]);
	useEffect(() => {
		if (live && measured && space.width > 0)
			measured(
				sprintf(
					wp.i18n.__('%1$d px · %2$d%%', 'siteorigin-panels'),
					pixels,
					Math.round(scale * 100),
				),
			);
	}, [live, measured, pixels, scale, space.width]);
	// The same document can sit underneath a widget or a nested builder.
	// A late Escape there must not remount the open form with its old data.
	const escape = useRef(dismiss);
	escape.current = editing ? undefined : dismiss;
	const cleanup = useRef<(() => void) | null>(null);
	const scroll = useRef(0);
	const callback = useRef(edit);
	callback.current = editing ? undefined : edit;
	const [session, refresh] = useState(0);
	const [pending, set] = useState(true);
	const [message, problem] = useState('');
	const [result, display] = useState<Snapshot | null>(null);
	const template = useRef<{
		postId: number;
		language?: string;
		layout: NonNullable<Response['postLayout']>;
	} | null>(null);
	const generation = useRef(0);
	const requested = useRef<number | null>(null);
	const [extent, size] = useState({ frame: 145, visible: 145 });
	const [error, failed] = useState('');
	const keyboardWidget = useRef<{ key: string } | null>(null);
	const stale = pending || !!error || result?.page !== page;
	const interactive = !!edit;
	useEffect(() => {
		const controller = new AbortController();
		const { signal } = controller;
		let active = true;
		set(true);
		problem('');
		failed('');
		const timeout = window.setTimeout(() => {
			if (active)
				problem(
					wp.i18n.__(
						'The preview is taking longer than expected. You can continue editing.',
						'siteorigin-panels',
					),
				);
		}, 20000);
		// Opening or retrying a preview is a deliberate action. Only edits
		// need a typing delay. Schedule both so a discarded mount can cancel.
		const delay = requested.current === session ? 160 : 0;
		const request = window.setTimeout(() => {
			requested.current = session;
			const panelsData = previewLayout(page);
			const widgetKeys = Array.isArray(panelsData.widgets)
				? undefined
				: new Map(Object.keys(panelsData.widgets).map((key, i) => [key, i]));
			// Resolve the surrounding template once per open post and language.
			// Reordering a widget should only render the changed layout.
			const previous = template.current;
			const layout =
				postLayout && previous?.postId === postId && previous.language === previewLanguage
					? previous.layout
					: undefined;
			const resolve = postLayout && layout === undefined;
			post<Response>(
				'preview',
				{ postId, panelsData, previewLanguage, ...(resolve && { postLayout: true }) },
				signal,
			)
				.then((reply) => {
					if (!active) return;
					if (!reply || typeof reply.html !== 'string' || typeof reply.css !== 'string')
						throw new Error(
							wp.i18n.__(
								'The preview returned an unexpected response.',
								'siteorigin-panels',
							),
						);
					if (frame.current?.contentWindow)
						scroll.current = frame.current.contentWindow.scrollY;
					if (resolve)
						template.current = {
							postId,
							language: previewLanguage,
							layout: reply.postLayout ?? '',
						};
					const source = shell(
						config.previewStyles || [],
						interactive,
						reply.previewDir || document.documentElement.dir,
						reply.previewLang || document.documentElement.lang,
						postLayout ? (layout ?? reply.postLayout) : undefined,
					);
					const reuse = plainLayout(page, reply.html, legacy().live_editor_swap_widgets);
					const frameKey = [postId, source, reuse ? 'static' : ++generation.current].join(
						'|',
					);
					display({ response: reply, page, widgetKeys, frameKey, source });
				})
				.catch((reason) => {
					if (active) failed(failure(reason));
				})
				.finally(() => {
					window.clearTimeout(timeout);
					if (active) {
						set(false);
						problem('');
					}
				});
		}, delay);
		return () => {
			// Ignore late replies now. Undo can unmount several Layout blocks
			// in one WordPress store update. Let it finish before notifying
			// REST listeners, which run synchronously during abort().
			active = false;
			window.clearTimeout(request);
			window.clearTimeout(timeout);
			queueMicrotask(() => controller.abort());
		};
	}, [page, session, postId, previewLanguage, interactive, postLayout]);
	// A static update reuses the document and swaps its managed content.
	// A new shell is populated only once the fresh frame has finished loading.
	useLayoutEffect(() => {
		ready();
		return () => {
			cleanup.current?.();
			cleanup.current = null;
		};
	}, [result]);

	// Updating the preview replaces the element that launched the dialog.
	// Match the editor's stable widget key, even if the rendered index moved.
	// Both a newly loaded frame and an unchanged, cancelled dialog need this.
	function restoreFocus() {
		const intent = keyboardWidget.current;
		const doc = frame.current?.contentDocument;
		if (
			!intent ||
			!live ||
			editing ||
			stale ||
			!result ||
			// WebKit can expose the shell while its managed content is still
			// empty. Wait for ready() to finish populating the same document.
			doc?.readyState !== 'complete' ||
			!doc.querySelector('main[data-so-preview] [data-so-edit]')
		)
			return;
		requestAnimationFrame(() => {
			// Escape and an immediate reopen can target the same widget
			// before this frame. Each activation owns its own return.
			if (
				intent !== keyboardWidget.current ||
				doc !== frame.current?.contentDocument ||
				frame.current.getAttribute('aria-busy') === 'true'
			)
				return;
			keyboardWidget.current = null;
			const index = indexTargets(result.page).findIndex(
				(address) => !!address && widgetAt(result.page, address).key === intent.key,
			);
			const target = doc.querySelector<HTMLElement>('[data-so-edit="' + index + '"]');
			if (target && canReturn(target)) target.focus({ preventScroll: true });
		});
	}
	useEffect(() => {
		if (error) keyboardWidget.current = null;
		else restoreFocus();
	}, [editing, stale, result, error]);

	function ready() {
		cleanup.current?.();
		const doc = frame.current?.contentDocument;
		if (!doc || !result) return;
		doc.title = title || wp.i18n.__('Layout preview', 'siteorigin-panels');
		const root = replaceContents(
			doc,
			result.response.html,
			result.response.css,
			wp.i18n.__('Open the WordPress preview to view embedded media.', 'siteorigin-panels'),
			config.previewThemeCss,
		);
		if (!root) return;
		if (inline) root.style.width = space.width + 'px';
		const currentPage = result.page;
		const addresses = indexTargets(currentPage);
		const layout = root.querySelector('.panel-layout');
		const allowed = supports ?? permissions();
		if (interactive) {
			root.querySelectorAll<HTMLElement>('.so-panel[data-index]').forEach((item) => {
				if (item.closest('.panel-layout') !== layout) return;
				const key = item.dataset.index;
				if (!key) return;
				const index = result.widgetKeys ? result.widgetKeys.get(key) : Number(key);
				if (index === undefined) return;
				const target = addresses[index];
				if (!target || !editable(widgetAt(result.page, target), allowed)) return;
				const widget = widgetAt(result.page, target);
				const description = widgetSubtitle(widget) || widgetTitle(widget);
				item.tabIndex = 0;
				item.setAttribute('data-so-edit', String(index));
				item.setAttribute('role', 'button');
				item.setAttribute(
					'aria-label',
					sprintf(
						wp.i18n.__('Edit widget %1$d · %2$s', 'siteorigin-panels'),
						index + 1,
						description.slice(0, 96),
					),
				);
			});
		}
		function activate(event: Event) {
			if (event.type === 'keydown') {
				const key = event as KeyboardEvent;
				if (!ownsMovementKey(key) || key.repeat) return;
				if (key.key === 'Escape' && escape.current) {
					event.preventDefault();
					event.stopPropagation();
					escape.current();
					return;
				}
				if (key.key !== 'Enter' && key.key !== ' ') return;
			}
			event.preventDefault();
			event.stopPropagation();
			if (event.type === 'auxclick' || !callback.current) return;
			const target = (event.target as Element)?.closest?.('[data-so-edit]');
			if (
				!target ||
				frame.current?.contentDocument !== doc ||
				frame.current?.getAttribute('aria-busy') === 'true'
			)
				return;
			const index = Number(target.getAttribute('data-so-edit'));
			const point = addresses[index];
			if (!point) return;
			keyboardWidget.current =
				live && event.type === 'keydown' ? { key: widgetAt(currentPage, point).key } : null;
			// Gutenberg listens for shortcuts in its own canvas. Give the
			// dialog a focus return target outside our passive child frame,
			// otherwise an immediate Save lands on that frame's body.
			if (inline)
				frame.current
					?.closest('.sop-block-preview')
					?.querySelector<HTMLElement>('.sop-preview-edit')
					?.focus({ preventScroll: true });
			callback.current(point);
		}
		function follow(event: FocusEvent) {
			if (!callback.current || !keyboardWidget.current) return;
			const item = (event.target as Element)?.closest?.('[data-so-edit]');
			if (!item) return;
			const point = addresses[Number(item.getAttribute('data-so-edit'))];
			if (point) keyboardWidget.current.key = widgetAt(currentPage, point).key;
		}
		doc.addEventListener('focusin', follow, true);
		doc.addEventListener('click', activate, true);
		doc.addEventListener('keydown', activate, true);
		doc.addEventListener('auxclick', activate, true);
		if (doc.readyState === 'complete' && !root.querySelector('[data-so-edit]'))
			keyboardWidget.current = null;
		else restoreFocus();
		const host = frame.current?.ownerDocument.defaultView;
		function measure() {
			if (!root || !frame.current) return;
			if (!live) {
				const next = previewExtent(frame.current, root, inline);
				size((old) =>
					old.frame === next.frame && old.visible === next.visible ? old : next,
				);
			}
		}
		const resize = live ? undefined : watchSize(root, measure, host);
		const cancelScroll = restorePosition(root, scroll.current);
		const unlink =
			live && frame.current
				? linkWidgets(frame.current, root, addresses, cancelScroll)
				: undefined;
		scroll.current = 0;
		cleanup.current = () => {
			unlink?.();
			cancelScroll?.();
			resize?.();
			doc.removeEventListener('focusin', follow, true);
			doc.removeEventListener('click', activate, true);
			doc.removeEventListener('keydown', activate, true);
			doc.removeEventListener('auxclick', activate, true);
		};
	}
	const preview = result && (
		<iframe
			title={title || wp.i18n.__('Layout preview', 'siteorigin-panels')}
			className="sop-frame"
			ref={frame}
			referrerPolicy="no-referrer"
			sandbox="allow-same-origin"
			key={result.frameKey}
			srcDoc={result.source}
			aria-busy={stale}
			onLoad={ready}
			style={{
				height: live
					? fit && space.height
						? fittedHeight(space.height, pixels, scale)
						: '100%'
					: extent.frame,
				width: live ? pixels : space.canvas || '100%',
				transform: live && fit ? 'translateX(-50%) scale(' + scale + ')' : undefined,
			}}
		/>
	);
	return (
		<div className={'sop-preview sop-preview--' + device + (live ? ' sop-preview--live' : '')}>
			{(message || error) && (
				<Message error={!!error}>
					{error || message}{' '}
					<Button icon="undo" onClick={() => refresh((i) => i + 1)}>
						{wp.i18n.__('Retry', 'siteorigin-panels')}
					</Button>
				</Message>
			)}
			{pending && !result && (
				<Busy>{wp.i18n.__('Preparing preview…', 'siteorigin-panels')}</Busy>
			)}
			{pending && result && (
				<div className="sop-progress" role="status">
					<span className="sop-sr-only">
						{wp.i18n.__('Updating preview…', 'siteorigin-panels')}
					</span>
				</div>
			)}
			{live ? (
				<div ref={holder} className={'sop-viewport' + (fit ? ' sop-viewport--fit' : '')}>
					{preview}
				</div>
			) : (
				<div
					ref={holder}
					className="sop-inline-viewport"
					style={{ height: result ? extent.visible : 0 }}
				>
					{preview}
				</div>
			)}
		</div>
	);
}
