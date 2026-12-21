import { config, failure, legacy, post } from './config.ts';
import { usePostId } from './context.ts';
import { indexTargets, widgetAt, write, type Page, type Target } from './layout.ts';
import { plainLayout, shell, replaceContents } from './preview-document.ts';
import { editable, permissions, type Supports } from './supports.ts';
import { Busy, Button, Message, Switch } from './ui.tsx';
const { useEffect, useRef, useState, useLayoutEffect } = wp.element;
const { __, sprintf } = wp.i18n;

export type Device = 'desktop' | 'tablet' | 'mobile';
type Response = { html: string; css: string; contentPreview?: string };
type Snapshot = {
	page: Page;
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

export function Preview({ page, edit, device = 'desktop', live = false, title, supports }: Props) {
	const postId = usePostId();
	const frame = useRef<HTMLIFrameElement>(null);
	const cleanup = useRef<(() => void) | null>(null);
	const scroll = useRef(0);
	const callback = useRef(edit);
	callback.current = edit;
	const [session, refresh] = useState(0);
	const [pending, set] = useState(true);
	const [message, problem] = useState('');
	const [result, display] = useState<Snapshot | null>(null);
	const generation = useRef(0);
	const [height, size] = useState(145);
	const [error, failed] = useState('');
	const interactive = !!edit;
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
					if (!reply || typeof reply.html !== 'string' || typeof reply.css !== 'string')
						throw new Error(
							__('The preview returned an unexpected response.', 'siteorigin-panels'),
						);
					if (frame.current?.contentWindow)
						scroll.current = frame.current.contentWindow.scrollY;
					const source = shell(
						config.previewStyles || [],
						interactive,
						document.documentElement.dir,
					);
					const reuse = plainLayout(page, reply.html, legacy().live_editor_swap_widgets);
					const frameKey = [postId, source, reuse ? 'static' : ++generation.current].join(
						'|',
					);
					display({ response: reply, page, frameKey, source });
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
	}, [page, session, postId, interactive]);
	// A static update reuses the document and swaps its managed content.
	// A new shell is populated only once the fresh frame has finished loading.
	useLayoutEffect(() => {
		ready();
		return () => {
			cleanup.current?.();
			cleanup.current = null;
		};
	}, [result]);

	function ready() {
		cleanup.current?.();
		const doc = frame.current?.contentDocument;
		if (!doc || !result) return;
		const root = replaceContents(doc, result.response.html, result.response.css);
		if (!root) return;
		const addresses = indexTargets(result.page);
		const layout = root.querySelector('.panel-layout');
		const allowed = supports ?? permissions();
		if (interactive) {
			root.querySelectorAll<HTMLElement>('.so-panel[data-index]').forEach((item) => {
				if (item.closest('.panel-layout') !== layout) return;
				const index = Number(item.dataset.index);
				const target = addresses[index];
				if (!target || !editable(widgetAt(result.page, target), allowed)) return;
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
			if (
				!target ||
				frame.current?.contentDocument !== doc ||
				frame.current?.getAttribute('aria-busy') === 'true'
			)
				return;
			const index = Number(target.getAttribute('data-so-edit'));
			const point = addresses[index];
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
	const stale = pending || !!error || result?.page !== page;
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
					key={result.frameKey}
					srcDoc={result.source}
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
