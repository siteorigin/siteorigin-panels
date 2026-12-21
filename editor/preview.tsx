import { config, failure, post } from './config.ts';
import { usePostId } from './context.ts';
import { targetForIndex, write, type Page, type Target } from './layout.ts';
import { Busy, Button, Message, Switch } from './ui.tsx';
const { useEffect, useRef, useState, useMemo } = wp.element;
const { __, sprintf } = wp.i18n;

export type Device = 'desktop' | 'tablet' | 'mobile';
type Response = { html: string; css: string; contentPreview?: string };
type Props = {
	page: Page;
	edit?: (target: Target) => void;
	device?: Device;
	live?: boolean;
	title?: string;
};

export function Devices({ device, set }: { device: Device; set: (device: Device) => void }) {
	return (
		<Switch
			compact
			label={__('Preview width', 'siteorigin-panels')}
			value={device}
			onChange={set}
			choices={[
				{ id: 'desktop', icon: 'desktop', label: __('Desktop', 'siteorigin-panels') },
				{ id: 'tablet', icon: 'tablet', label: __('Tablet', 'siteorigin-panels') },
				{ id: 'mobile', icon: 'mobile', label: __('Mobile', 'siteorigin-panels') },
			]}
		/>
	);
}

function srcdoc(response: Response, interactive: boolean) {
	const documentStyles = (config.previewStyles || [])
		.map((href) => {
			const link = document.createElement('link');
			link.rel = 'stylesheet';
			link.href = href;
			return /^https?:/.test(link.href) ? link.outerHTML : '';
		})
		.join('');
	const html = document.createElement('template');
	html.innerHTML = response.html;
	html.content
		.querySelectorAll('script,noscript,form script,link,base,meta,object,embed,iframe')
		.forEach((node) => node.remove());
	const policy =
		"default-src 'none'; script-src 'none'; style-src 'unsafe-inline' https: http:; img-src data: https: http:; font-src data: https: http:; form-action 'none'; base-uri 'none';";
	return (
		'<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="' +
		policy +
		'">' +
		documentStyles +
		'<style>html,body {margin:0;padding:0} body {font:16px/1.6 -apple-system,system-ui,sans-serif;color:#172837;background:white}main[data-so-preview]{display:flow-root;margin:0 auto;padding:1px 0;max-width:100%;}img{max-width:100%;height:auto}' +
		(response.css || '').replace(/<\/style/gi, '\\3c /style') +
		(interactive
			? '[data-so-edit]{cursor:pointer} [data-so-edit]:is(:hover,:focus-visible){outline:2px solid #1574b9!important;outline-offset:-2px;box-shadow:0 0 0 3px #fff8} [data-so-edit] :is(a,button,input,textarea,select){pointer-events:none!important}'
			: '') +
		'</style></head><body><main data-so-preview>' +
		html.innerHTML +
		'</main></body></html>'
	);
}

export function Preview({ page, edit, device = 'desktop', live = false, title }: Props) {
	const postId = usePostId();
	const frame = useRef<HTMLIFrameElement>(null);
	const cleanup = useRef<(() => void) | null>(null);
	const scroll = useRef(0);
	const callback = useRef(edit);
	callback.current = edit;
	const [session, refresh] = useState(0);
	const [pending, set] = useState(true);
	const [message, problem] = useState('');
	const [result, display] = useState<{ response: Response; page: Page } | null>(null);
	const [height, size] = useState(145);
	const [error, failed] = useState('');
	const interactive = !!edit;
	const source = useMemo(
		() => (result ? srcdoc(result.response, interactive) : ''),
		[result, interactive],
	);

	useEffect(() => {
		const controller = new AbortController();
		const { signal } = controller;
		set(true);
		problem('');
		failed('');
		const timeout = window.setTimeout(() => {
			if (!signal.aborted)
				problem(
					__(
						'The preview is taking longer than expected. You can continue editing.',
						'siteorigin-panels',
					),
				);
		}, 20000);
		const request = window.setTimeout(() => {
			post<Response>('preview', { postId, panelsData: write(page) }, signal)
				.then((reply) => {
					if (signal.aborted) return;
					if (!reply || typeof reply.html !== 'string')
						throw new Error(
							__('The preview returned an unexpected response.', 'siteorigin-panels'),
						);
					if (frame.current?.contentWindow)
						scroll.current = frame.current.contentWindow.scrollY;
					display({ response: reply, page });
				})
				.catch((reason) => {
					if (!signal.aborted) failed(failure(reason));
				})
				.finally(() => {
					window.clearTimeout(timeout);
					if (!signal.aborted) {
						set(false);
						problem('');
					}
				});
		}, 160);
		return () => {
			controller.abort();
			window.clearTimeout(request);
			window.clearTimeout(timeout);
		};
	}, [page, session, postId]);
	useEffect(() => () => cleanup.current?.(), []);

	function ready() {
		cleanup.current?.();
		const doc = frame.current?.contentDocument;
		const root = doc?.querySelector<HTMLElement>('main[data-so-preview]');
		if (!doc || !root || !result) return;
		const layout = root.querySelector('.panel-layout');
		if (interactive) {
			root.querySelectorAll<HTMLElement>('a,button,input,select,textarea').forEach(
				(item) => (item.tabIndex = -1),
			);
			root.querySelectorAll<HTMLElement>('.so-panel[data-index]').forEach((item) => {
				if (item.closest('.panel-layout') !== layout) return;
				const index = Number(item.dataset.index);
				if (!targetForIndex(result.page, index)) return;
				item.tabIndex = 0;
				item.setAttribute('data-so-edit', String(index));
				item.setAttribute('role', 'button');
				item.setAttribute(
					'aria-label',
					sprintf(__('Edit widget %d', 'siteorigin-panels'), index + 1),
				);
			});
		}
		function activate(event: Event) {
			if (event.type === 'keydown' && !['Enter', ' '].includes((event as KeyboardEvent).key))
				return;
			event.preventDefault();
			event.stopPropagation();
			const target = (event.target as Element)?.closest?.('[data-so-edit]');
			if (!target || !result || frame.current?.getAttribute('aria-busy') === 'true') return;
			const index = Number(target.getAttribute('data-so-edit'));
			const point = targetForIndex(result.page, index);
			if (point) callback.current?.(point);
		}
		doc.addEventListener('click', activate, true);
		doc.addEventListener('keydown', activate, true);
		doc.addEventListener('auxclick', activate, true);
		function measure() {
			if (!root) return;
			const next = Math.ceil(root.getBoundingClientRect().height);
			size(Math.max(92, Math.min(1600, next + 4)));
			if (scroll.current > 0) {
				frame.current?.contentWindow?.scrollTo(0, scroll.current);
				scroll.current = 0;
			}
		}
		const resize = new ResizeObserver(measure);
		resize.observe(root);
		measure();
		cleanup.current = () => {
			resize.disconnect();
			doc.removeEventListener('click', activate, true);
			doc.removeEventListener('keydown', activate, true);
			doc.removeEventListener('auxclick', activate, true);
		};
	}
	const stale = pending || result?.page !== page;
	return (
		<div className={'sop-preview sop-preview--' + device + (live ? ' sop-preview--live' : '')}>
			{(message || error) && (
				<Message error={!!error}>
					{error || message}{' '}
					<Button icon="undo" onClick={() => refresh((i) => i + 1)}>
						{__('Retry', 'siteorigin-panels')}
					</Button>
				</Message>
			)}
			{pending && !result && <Busy>{__('Preparing preview…', 'siteorigin-panels')}</Busy>}
			{pending && result && (
				<div className="sop-progress" role="status">
					<span className="sop-sr-only">
						{__('Updating preview…', 'siteorigin-panels')}
					</span>
				</div>
			)}
			{result && (
				<iframe
					title={title || __('Layout preview', 'siteorigin-panels')}
					className="sop-frame"
					ref={frame}
					referrerPolicy="no-referrer"
					sandbox="allow-same-origin"
					srcDoc={source}
					aria-busy={stale}
					onLoad={ready}
					style={{
						height: live ? '100%' : height,
						width: device === 'desktop' ? '100%' : device === 'tablet' ? 820 : 390,
					}}
				/>
			)}
		</div>
	);
}
