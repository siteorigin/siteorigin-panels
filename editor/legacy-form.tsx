import { className, failure, post } from './config.ts';
import { usePostId } from './context.ts';
import { readForm } from './controls.ts';
import { useFieldPortals } from './field-portals.tsx';
import { type Data } from './layout.ts';
import { Busy, Button, Message } from './ui.tsx';

const { useEffect, useRef, useState } = wp.element;
const { __ } = wp.i18n;

type FormResult = { html: string; prefix: string };
export type FormBridge = { snapshot: () => Data; touched: boolean };
type LegacyProps = {
	widgetClass: string;
	value: Data;
	bridge: React.RefObject<FormBridge | null>;
	status: (ready: boolean) => void;
	dirty: () => void;
};

// The server runs the registered widget's form() and in_widget_form filters.
// Only insert passive controls. Integrations initialize via panelsopen or the
// WordPress hook below, never by executing scripts carried in a form response.
function mountForm(node: HTMLElement, markup: string) {
	const template = node.ownerDocument.createElement('template');
	template.innerHTML = markup;
	const body = template.content;
	body.querySelectorAll(
		'script,style,iframe,embed,object,link,meta,base,svg,math,template,noscript',
	).forEach((element) => element.remove());
	body.querySelectorAll('*').forEach((element) => {
		for (const { name, value } of Array.from(element.attributes)) {
			if (
				/^on/i.test(name) ||
				['form', 'formaction', 'srcdoc', 'srcset', 'action', 'autofocus', 'is'].includes(
					name,
				)
			)
				element.removeAttribute(name);
			if (name === 'style' && !/^\s*display\s*:\s*none\s*;?\s*$/i.test(value))
				element.removeAttribute('style');
			if (
				['href', 'src', 'xlink:href', 'poster'].includes(name) &&
				!/^\s*(?:https?:\/\/|\/(?!\/)|#)/i.test(value)
			)
				element.removeAttribute(name);
		}
		if (element.tagName === 'BUTTON') element.setAttribute('type', 'button');
		if (
			element.tagName === 'INPUT' &&
			['submit', 'image', 'reset'].includes((element as HTMLInputElement).type)
		)
			element.setAttribute('type', 'button');
		if (element.tagName === 'A') {
			element.setAttribute('target', '_blank');
			element.setAttribute('rel', 'noopener noreferrer');
		}
	});
	body.querySelectorAll('form').forEach((form) =>
		form.replaceWith(...Array.from(form.childNodes)),
	);
	node.replaceChildren(body);
}

export function LegacyForm({ widgetClass, value, bridge, status, dirty }: LegacyProps) {
	const postId = usePostId();
	const root = useRef<HTMLDivElement>(null);
	const fields = useFieldPortals(root);
	const initial = useRef(value);
	const [problem, setProblem] = useState('');
	const [loading, busy] = useState(true);
	const [retry, again] = useState(0);
	const callbacks = useRef({ status, dirty });
	callbacks.current = { status, dirty };

	useEffect(() => {
		const element = root.current;
		if (!element) return;
		const abort = new AbortController();
		let frame: FormBridge | undefined;
		let unsubscribe: undefined | (() => void);
		busy(true);
		setProblem('');
		callbacks.current.status(false);
		post<FormResult>(
			'form',
			{ postId, widgetClass: className(widgetClass), instance: initial.current },
			abort.signal,
		)
			.then((result) => {
				if (abort.signal.aborted) return;
				if (typeof result?.html !== 'string' || !result.prefix)
					throw Error(
						__(
							'This widget is unavailable. Its saved settings have been kept.',
							'siteorigin-panels',
						),
					);
				mountForm(element, result.html);
				frame = {
					snapshot: () => readForm(element, result.prefix, initial.current),
					touched: false,
				};
				bridge.current = frame;
				const notify = () => {
					if (!frame) return;
					frame.touched = true;
					callbacks.current.dirty();
				};
				element.addEventListener('input', notify);
				element.addEventListener('change', notify);
				unsubscribe = () => {
					element.removeEventListener('input', notify);
					element.removeEventListener('change', notify);
					wp.hooks?.doAction('siteorigin.panels.widgetWillUnmount', element, widgetClass);
					window.jQuery?.(element).trigger('panelsclose');
					element.replaceChildren();
				};
				window.jQuery?.(element).trigger('panelsopen');
				wp.hooks?.doAction(
					'siteorigin.panels.widgetMounted',
					element,
					widgetClass,
					initial.current,
				);
				callbacks.current.status(true);
			})
			.catch((reason) => {
				if (!abort.signal.aborted) setProblem(failure(reason));
			})
			.finally(() => {
				if (!abort.signal.aborted) busy(false);
			});
		return () => {
			abort.abort();
			unsubscribe?.();
			if (bridge.current === frame) bridge.current = null;
		};
	}, [widgetClass, bridge, retry, postId]);
	return (
		<>
			{loading && <Busy>{__('Loading widget settings…', 'siteorigin-panels')}</Busy>}
			{problem && (
				<Message error>
					{problem}{' '}
					<Button onClick={() => again((i) => i + 1)}>
						{__('Retry', 'siteorigin-panels')}
					</Button>
				</Message>
			)}
			<div
				ref={root}
				className="sop-legacy-form panel-dialog widget-content"
				data-so-form={widgetClass}
			/>
			{fields}
		</>
	);
}
