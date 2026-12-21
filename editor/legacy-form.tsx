import { mountForm } from './form-markup.ts';
import {
	className,
	config,
	failure,
	layoutClass,
	post,
	widgetDefinition,
	widgetEditor,
} from './config.ts';
import { usePostId } from './context.ts';
import { emptyFormMemory, listedControls, readForm } from './controls.ts';
import { bundleLists } from './bundle-form.ts';
import { useFieldPortals } from './field-portals.tsx';
import { announce } from './hooks.ts';
import { detached, type Data } from './layout.ts';
import { Busy, Button, Message } from './ui.tsx';
import { widgetOptions } from './widget-options.ts';
import { widgetEvents } from './widget-events.ts';
import { widgetConditions } from './widget-conditions.ts';
import { panePermissions, type Supports } from './supports.ts';

const { useLayoutEffect, useRef, useState } = wp.element;

type FormResult = {
	html: string;
	prefix: string;
	builderSupports?: unknown;
	missing?: boolean;
	provider?: string;
};
export type FormBridge = {
	readonly id?: string;
	snapshot: (base: Data) => Data;
	readonly touched: boolean;
	updated: () => void | Promise<void>;
};
type LegacyProps = {
	extensionsOnly?: boolean;
	probe?: boolean;
	widgetClass: string;
	value: Data;
	bridge: React.RefObject<FormBridge | null>;
	status: (ready: boolean) => void;
	provider?: (name: string | null) => void;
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
	const ajax: typeof config.widgetFormAjax =
		(extensionsOnly && config.widgetExtensionAjax) || config.widgetFormAjax;
	if (!ajax || (ajax.only && !ajax.only.includes(widgetClass)))
		return post<FormResult>(
			'form',
			{ postId, widgetClass, instance, extensionsOnly, allowMissing: true },
			signal,
		);
	// Some widget plugins only register their form hooks inside wp-admin.
	// Send the same input to the admin endpoint only when PHP requires it.
	const body = new FormData();
	body.set('action', 'so_panels_widget_input');
	body.set('_panelsnonce', ajax.nonce);
	body.set('postId', String(postId));
	body.set('widgetClass', widgetClass);
	body.set('extensionsOnly', extensionsOnly ? '1' : '0');
	body.set('allowMissing', '1');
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

const emptyForms = emptyFormMemory();
if (config.widgetExtensionAjax) {
	document.addEventListener('change', emptyForms.clear, true);
	document.addEventListener('visibilitychange', emptyForms.clear);
	window.addEventListener('pageshow', (event) => {
		if (event.persisted) emptyForms.clear();
	});
	window.addEventListener('popstate', emptyForms.clear);
	wp.hooks?.addAction?.(
		'siteorigin.panels.invalidateWidgetForms',
		'siteorigin-panels/editor',
		emptyForms.clear,
	);
}

export function LegacyForm({
	widgetClass,
	value,
	bridge,
	status,
	provider,
	dirty,
	controls,
	extensionsOnly,
	probe,
}: LegacyProps) {
	const postId = usePostId();
	const root = useRef<HTMLDivElement>(null);
	const fields = useFieldPortals(root);
	const initial = useRef(value);
	const [problem, setProblem] = useState('');
	const [loading, busy] = useState(true);
	const [retry, again] = useState(0);
	const callbacks = useRef({ status, dirty, controls, provider });
	callbacks.current = { status, dirty, controls, provider };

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
		element.replaceChildren();
		const remember = probe
			? emptyForms.request(postId, widgetClass, initial.current)
			: undefined;
		if (probe && !remember) {
			callbacks.current.status(true);
			busy(false);
			return;
		}
		callbacks.current.status(false);
		widgetForm(postId, className(widgetClass), initial.current, !!extensionsOnly, abort.signal)
			.then((result) => {
				if (abort.signal.aborted) return;
				if (typeof result?.html !== 'string' || !result.prefix) {
					// The server limits provider guidance to prose and links.
					// Never start form scripts, snapshots or updates for it.
					if (result?.missing === true && typeof result.html === 'string') {
						mountForm(element, result.html);
						callbacks.current.provider?.(null);
					}
					setProblem(
						wp.i18n.__(
							'This widget is unavailable. Its saved settings have been kept.',
							'siteorigin-panels',
						),
					);
					return;
				}
				const supported = callbacks.current.controls ? layoutControls(result) : undefined;
				if (remember && !result.html.trim()) {
					remember();
					callbacks.current.status(true);
					return;
				}
				mountForm(element, result.html);
				const idBase = widgetDefinition(widgetClass)?.id_base || '';
				widgetOptions(element, result.prefix, idBase);
				const lists = listedControls(element, result.prefix);
				const prepare = bundleLists(element, result.prefix);
				const sync = extensionsOnly
					? undefined
					: widgetConditions(element, widgetEditor(className(widgetClass)));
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
					id: /\[(\d+)\]$/.exec(result.prefix)?.[1],
					snapshot: (base) => {
						events.flush();
						extra?.flush();
						return readForm(element, result.prefix, prepare(base), idBase, lists);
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
				if (typeof result.provider === 'string')
					callbacks.current.provider?.(result.provider);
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
	}, [widgetClass, bridge, retry, postId, extensionsOnly, probe]);
	// Retry disappears while a request runs. Leave focus on the dialog so
	// the usual first-field behavior can take over. If the provider is
	// still absent, restore the button unless focus has since moved.
	useLayoutEffect(() => {
		if (!retry || !problem || loading) return;
		const body = root.current?.closest('.sop-widget-form');
		if (body && body.ownerDocument.activeElement === body.closest('.sop-modal'))
			body.querySelector<HTMLButtonElement>('[data-so-retry-form]')?.focus();
	}, [retry, problem, loading]);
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
					<Button
						data-so-retry-form
						onClick={(event) => {
							const button = event.currentTarget;
							if (button.ownerDocument.activeElement === button)
								button
									.closest<HTMLElement>('.sop-modal')
									?.focus({ preventScroll: true });
							setProblem('');
							again((i) => i + 1);
						}}
					>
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
						{/* Core's Customizer listener reads .form > .widget-id before
						    the provider can run its own widget-added handler. */}
						<div className="form" data-so-identity hidden />
					</div>
				</div>
			)}
			{fields}
		</>
	);
}
