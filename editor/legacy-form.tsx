import { className, config, failure, layoutClass, post, widgetDefinition } from './config.ts';
import { usePostId } from './context.ts';
import { listedControls, readForm } from './controls.ts';
import { useFieldPortals } from './field-portals.tsx';
import { announce } from './hooks.ts';
import { detached, type Data } from './layout.ts';
import { Busy, Button, Message } from './ui.tsx';
import { widgetOptions } from './widget-options.ts';
import { widgetEvents } from './widget-events.ts';
import { widgetConditions } from './widget-conditions.ts';
import { panePermissions, type Supports } from './supports.ts';

const { useLayoutEffect, useRef, useState } = wp.element;

type FormResult = { html: string; prefix: string; builderSupports?: unknown };
export type FormBridge = {
	snapshot: (base: Data) => Data;
	readonly touched: boolean;
	updated: () => void;
};
type LegacyProps = {
	extensionsOnly?: boolean;
	widgetClass: string;
	value: Data;
	bridge: React.RefObject<FormBridge | null>;
	status: (ready: boolean) => void;
	dirty: () => void;
	controls?: (value: Supports) => void;
};

function layoutControls(result: FormResult) {
	const controls = panePermissions(result.builderSupports);
	if (!controls)
		throw Error(
			wp.i18n.__('The available layout controls could not be loaded.', 'siteorigin-panels'),
		);
	return controls;
}

// A standalone Widgets Bundle field has no parent Layout Builder form.
// Only ask PHP to evaluate the child filter when one is actually registered.
export async function fieldControls(postId: number, value: unknown, signal: AbortSignal) {
	return layoutControls(
		await widgetForm(postId, layoutClass, { panels_data: value }, true, signal),
	);
}

async function widgetForm(
	postId: number,
	widgetClass: string,
	instance: Data,
	extensionsOnly: boolean,
	signal: AbortSignal,
): Promise<FormResult> {
	const ajax = config.widgetFormAjax;
	if (!ajax || (ajax.only && !ajax.only.includes(widgetClass)))
		return post<FormResult>('form', { postId, widgetClass, instance, extensionsOnly }, signal);
	// Some widget plugins only register their form hooks inside wp-admin.
	// Send the same input to the admin endpoint only when PHP requires it.
	const body = new FormData();
	body.set('action', 'so_panels_widget_input');
	body.set('_panelsnonce', ajax.nonce);
	body.set('postId', String(postId));
	body.set('widgetClass', widgetClass);
	body.set('extensionsOnly', extensionsOnly ? '1' : '0');
	body.set('instance', JSON.stringify(instance));
	const response = await fetch(ajax.url, {
		method: 'POST',
		body,
		signal,
		credentials: 'same-origin',
		mode: 'same-origin',
		redirect: 'error',
	});
	const result = await response.json().catch(() => null);
	if (!response.ok || !result || result.success === false)
		throw {
			message: result?.message || result?.data?.message,
			data: { status: response.status },
		};
	return result;
}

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

type ACFEditor = {
	getElement: () => HTMLTextAreaElement;
	getContent: () => string;
	isHidden: () => boolean;
	isDirty: () => boolean;
	on: (events: string, fn: () => void) => void;
	off: (events: string, fn: () => void) => void;
};
declare global {
	interface Window {
		acf?: {
			doAction?: (name: string, element: unknown) => void;
			addAction?: (name: string, fn: (editor: ACFEditor) => void) => void;
			removeAction?: (name: string, fn: (editor: ACFEditor) => void) => void;
		};
	}
}

function customFields(element: HTMLElement, notify: () => void) {
	const root = window.jQuery?.(element);
	const acf = window.acf;
	if (!root || !acf?.doAction || !element.querySelector('.acf-field')) return;
	const editors = new Set<ACFEditor>();
	const attach = (editor: ACFEditor) => {
		if (!editor?.getElement || !element.contains(editor.getElement()) || editors.has(editor))
			return;
		editor.on('input change undo redo', notify);
		editors.add(editor);
	};
	const remove = () => {
		acf.removeAction?.('wysiwyg_tinymce_init', attach);
		editors.forEach((editor) => editor.off('input change undo redo', notify));
		acf.doAction?.('remove', root);
	};
	try {
		acf.addAction?.('wysiwyg_tinymce_init', attach);
		acf.doAction('append', root);
	} catch (error) {
		remove();
		throw error;
	}
	return {
		remove,
		flush: () => {
			for (const editor of editors) {
				const input = editor.getElement();
				if (input && element.contains(input) && !editor.isHidden() && editor.isDirty())
					input.value = editor.getContent();
			}
		},
	};
}

export function LegacyForm({
	widgetClass,
	value,
	bridge,
	status,
	dirty,
	controls,
	extensionsOnly,
}: LegacyProps) {
	const postId = usePostId();
	const root = useRef<HTMLDivElement>(null);
	const fields = useFieldPortals(root);
	const initial = useRef(value);
	const [problem, setProblem] = useState('');
	const [loading, busy] = useState(true);
	const [retry, again] = useState(0);
	const callbacks = useRef({ status, dirty, controls });
	callbacks.current = { status, dirty, controls };

	// Providers listen on document for panelsdone. Their cleanup needs to
	// run before React detaches this form and its editors from the document.
	useLayoutEffect(() => {
		const element = root.current;
		if (!element) return;
		const abort = new AbortController();
		let frame: FormBridge | undefined;
		let unsubscribe: undefined | (() => void);
		busy(true);
		setProblem('');
		callbacks.current.status(false);
		widgetForm(postId, className(widgetClass), initial.current, !!extensionsOnly, abort.signal)
			.then((result) => {
				if (abort.signal.aborted) return;
				if (typeof result?.html !== 'string' || !result.prefix)
					throw Error(
						wp.i18n.__(
							'This widget is unavailable. Its saved settings have been kept.',
							'siteorigin-panels',
						),
					);
				const supported = callbacks.current.controls ? layoutControls(result) : undefined;
				mountForm(element, result.html);
				const idBase = widgetDefinition(widgetClass)?.id_base || '';
				widgetOptions(element, result.prefix, idBase);
				const lists = listedControls(element, result.prefix);
				const sync = extensionsOnly
					? undefined
					: widgetConditions(element, className(widgetClass));
				let touched = false;
				const notify = () => {
					if (!frame) return;
					sync?.();
					touched = true;
					callbacks.current.dirty();
				};
				const extra = customFields(element, notify);
				const events = widgetEvents(element, result.prefix, !!extensionsOnly, notify);
				frame = {
					snapshot: (base) => {
						events.flush();
						extra?.flush();
						return readForm(element, result.prefix, base, idBase, lists);
					},
					get touched() {
						return touched || !!events.changed();
					},
					updated: events.updated,
				};
				bridge.current = frame;
				unsubscribe = () => {
					element.removeEventListener('input', notify);
					element.removeEventListener('change', notify);
					announce('widgetWillUnmount', element, widgetClass);
					events.unmount();
					extra?.remove();
				};
				events.mount();
				sync?.();
				element.addEventListener('input', notify);
				element.addEventListener('change', notify);
				wp.hooks?.doAction(
					'siteorigin.panels.widgetMounted',
					element,
					widgetClass,
					detached(initial.current),
				);
				if (supported) callbacks.current.controls?.(supported);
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
	}, [widgetClass, bridge, retry, postId, extensionsOnly]);
	const form = (
		<div
			ref={root}
			className={
				'sop-legacy-form panel-dialog widget-content' +
				(extensionsOnly ? ' sop-extra-fields' : '')
			}
			data-so-form={widgetClass}
		/>
	);
	return (
		<>
			{loading && <Busy>{wp.i18n.__('Loading widget settings…', 'siteorigin-panels')}</Busy>}
			{problem && (
				<Message error>
					{problem}{' '}
					<Button onClick={() => again((i) => i + 1)}>
						{wp.i18n.__('Retry', 'siteorigin-panels')}
					</Button>
				</Message>
			)}
			{extensionsOnly ? (
				form
			) : (
				<div className="sop-legacy-widget widget open">
					<div className="widget-inside">
						{form}
						<div data-so-identity hidden />
					</div>
				</div>
			)}
			{fields}
		</>
	);
}
