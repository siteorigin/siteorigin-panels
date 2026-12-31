import { config, failure, post, type StyleContext, type StyleField } from './config.ts';
import { usePostId } from './context.ts';
import { listedControls, readForm } from './controls.ts';
import { ExtensionContext, extensionModel } from './extensions.ts';
import { mountForm } from './form-markup.ts';
import { reportExtensionError } from './hooks.ts';
import { detached, record, string, type Data } from './layout.ts';
import { Button, Busy, Message, Tool } from './ui.tsx';
import { focusMedia, Picker } from './media.tsx';

const { useContext, useEffect, useLayoutEffect, useRef, useState } = wp.element;

type Update = (style: Data) => void;
type Response = { fields: Record<string, string> };
type Result = { version: number; data?: Response; error?: string };

/** Premium 1.x attaches a calendar and time list to the body, outside the
 * WordPress modal. Limit positioning and disposal to the controls owned
 * by the pane that created them. */
function bindPickers(root: HTMLElement) {
	const dispose: (() => void)[] = [];
	for (const input of root.querySelectorAll<HTMLInputElement>('[data-so-style-input]')) {
		const field = window.jQuery?.(input);
		const date = field?.data('pikaday');
		if (date?.el?.style && typeof date.destroy === 'function') {
			date.el.style.zIndex = '540000';
			dispose.push(() => date.destroy());
		}
		if (field?.data('soTimepickerInitialized') && field.data('timepicker-obj'))
			dispose.push(() => field.timepicker('remove'));
	}
	return () => {
		for (const destroy of dispose) {
			try {
				destroy();
			} catch (error) {
				reportExtensionError(error, 'styleFieldsUnmounted');
			}
		}
	};
}

/** Earlier Retina Background Images versions check the second image only
 * once, then listen for the first field's names inside the second field. */
function bindImageSize(root: HTMLElement) {
	const base = root.querySelector('.so-field-background_image_attachment');
	const image = root.querySelector('.so-field-retina_background_image');
	const size = root.querySelector<HTMLElement>('.so-field-retina_background_image_size');
	if (!base || !image || !size || !window.jQuery) return;
	const present = (element: Element) =>
		Array.from(element.querySelectorAll<HTMLInputElement>('input[type="hidden"]')).some(
			(input) => input.value && input.value !== '0',
		);
	const sync = () => {
		size.style.display = present(base) && present(image) ? '' : 'none';
	};
	const fields = window.jQuery([base, image]);
	fields.on('change.soPanelsRetina', 'input[type="hidden"]', sync);
	sync();
	return () => fields.off('.soPanelsRetina');
}

export function supplied(spec: StyleField) {
	return spec.type !== 'video_background' && !!config.styleFormTypes?.includes(spec.type);
}
function needsForm(fields: Record<string, StyleField>): boolean {
	return Object.values(fields).some(
		(spec) =>
			spec &&
			spec.type !== 'hidden' &&
			(supplied(spec) || (!!spec.fields && needsForm(spec.fields))),
	);
}

/** Load registered field renderers once for the current settings pane.
 * Native and React controls are always available. Never replace the user's
 * ongoing draft with a server copy of other settings. */
export function useStyleForm(
	fields: Record<string, StyleField>,
	context: StyleContext,
	onChange: Update,
) {
	const postId = usePostId();
	const scope = useContext(ExtensionContext);
	const root = useRef<HTMLDivElement>(null);
	const current = useRef({ context, onChange });
	current.current = { context, onChange };
	// Multiple programmatic changes from one add-on can be batched by
	// React. Update the draft synchronously so each sees earlier values.
	function apply(style: Data) {
		current.current.context = { ...current.current.context, style };
		current.current.onChange(detached(style));
	}
	function patch(changes: Data) {
		const next = { ...current.current.context.style };
		for (const [name, value] of Object.entries(changes)) {
			if (value === undefined) delete next[name];
			else next[name] = value;
		}
		apply(next);
	}
	const { type, widgetClass, cellIndex, builderType } = context;
	const remote = !!config.styleFormTypes?.length && needsForm(fields);
	const [version, refresh] = useState(0);
	const [result, set] = useState<Result>();
	const response = remote && version === result?.version ? result : undefined;
	useEffect(() => {
		if (!remote) return;
		const abort = new AbortController();
		post<Response>(
			'style-fields',
			{ postId, scope: type, widgetClass, cellIndex, style: current.current.context.style },
			abort.signal,
		)
			.then((data) => {
				if (abort.signal.aborted) return;
				if (!record(data?.fields))
					throw Error(
						wp.i18n.__('The style controls could not be loaded.', 'siteorigin-panels'),
					);
				set({ version, data });
			})
			.catch((reason) => {
				if (!abort.signal.aborted) set({ version, error: failure(reason) });
			});
		return () => abort.abort();
	}, [remote, postId, type, widgetClass, cellIndex, version]);
	const ready = !remote || !!response?.data;
	useLayoutEffect(() => {
		const el = root.current;
		if (!el || !scope || !ready) return;
		const $el = window.jQuery?.(el);
		let active = true;
		const read = () => detached(current.current.context.style);
		const view = {
			el,
			$el,
			isReact: true,
			$: (selector: string) => $el?.find(selector),
			builder: scope.owner,
			builderType,
			section: type,
			type,
			widgetClass,
			cellIndex,
			getValues: read,
			model: extensionModel(
				() => ({ style: read() }),
				(input) => {
					if (active && record(input.style)) apply(detached(input.style));
				},
			),
		};
		// Older calendars change a text input through jQuery. Time pickers
		// dispatch a non-bubbling change event, so bind to each input.
		const inputs = $el?.find('[data-so-style-input]');
		inputs?.on(
			'change.soPanelsStyle',
			function (this: HTMLInputElement, event: { originalEvent?: Event }) {
				const key = this.dataset.soStyleInput;
				if (!active || !key || event.originalEvent?.isTrusted) return;
				if (this.value !== string(current.current.context.style[key]))
					patch({ [key]: this.value });
			},
		);
		scope.documentEvent('setup_style_fields', view);
		scope.emit('setup_style_fields', view);
		const release = bindPickers(el);
		const detach = bindImageSize(el);
		return () => {
			active = false;
			inputs?.off('.soPanelsStyle');
			detach?.();
			release();
			scope.emit('style_fields_unmounted', view);
		};
	}, [scope, type, widgetClass, cellIndex, builderType, ready, version]);
	return {
		root,
		patch,
		version,
		ready,
		markup: response?.data?.fields,
		error: response?.error,
		refresh: () => refresh((t) => t + 1),
	};
}

export type StyleForm = ReturnType<typeof useStyleForm>;

/** Reset editable companions advertised by the active form. Prefix matching
 * against stored keys alone would discard unavailable extension settings. */
export function resetCompanions(remaining: Data, form: StyleForm) {
	const root = form.root.current;
	if (!root || !form.markup) return remaining;
	const next = { ...remaining };
	for (const owner of root.querySelectorAll<HTMLElement>('[data-so-custom-style]')) {
		const controls = owner.querySelectorAll<HTMLInputElement>(
			'input[name]:not([type=hidden]), select[name], textarea[name]',
		);
		for (const control of controls) {
			const key = /^style\[([^\]]+)\]/.exec(control.name)?.[1];
			if (!control.disabled && key?.startsWith(owner.dataset.soCustomStyle + '_'))
				delete next[key];
		}
	}
	return next;
}

export function FormStatus({ form }: { form: StyleForm }) {
	if (form.ready) return null;
	if (form.error)
		return (
			<Message error>
				{form.error}{' '}
				<Button onClick={form.refresh}>{wp.i18n.__('Retry', 'siteorigin-panels')}</Button>
			</Message>
		);
	return <Busy>{wp.i18n.__('Loading style controls…', 'siteorigin-panels')}</Busy>;
}

type Field = { name: string; label: string; style: Data; onChange: Update };

/** The returned controls are owned by their provider. Observe native input
 * and jQuery changes. Only changed values of this field or its companion
 * fields can enter the style draft. */
export function ServerStyle({
	name,
	label,
	patch,
	markup,
}: Pick<Field, 'name' | 'label'> & { patch: Update; markup: string }) {
	const ref = useRef<HTMLDivElement>(null);
	const current = useRef(patch);
	current.current = patch;
	useLayoutEffect(() => {
		const node = ref.current;
		if (!node) return;
		mountForm(node, markup);
		const lists = listedControls(node, 'style');
		const snapshot = () => readForm(node, 'style', {}, '', lists);
		let previous = snapshot();
		function receive() {
			const values = snapshot();
			const changes: Data = {};
			for (const key of new Set([...Object.keys(previous), ...Object.keys(values)])) {
				if (key !== name && !key.startsWith(name + '_')) continue;
				if (JSON.stringify(previous[key]) === JSON.stringify(values[key])) continue;
				changes[key] = values[key];
			}
			previous = values;
			if (Object.keys(changes).length) current.current(changes);
		}
		const fields = window.jQuery?.(node);
		function capture(event: Event) {
			if (!event.bubbles) receive();
		}
		node.addEventListener('change', capture, true);
		if (fields) fields.on('change.soPanelsStyle input.soPanelsStyle', receive);
		else {
			node.addEventListener('input', receive);
			node.addEventListener('change', receive);
		}
		return () => {
			fields?.off('.soPanelsStyle');
			node.removeEventListener('change', capture, true);
			node.removeEventListener('input', receive);
			node.removeEventListener('change', receive);
			if (fields) fields.empty();
			else node.replaceChildren();
		};
	}, [name, markup]);
	return (
		<fieldset className="sop-field">
			<legend>{label}</legend>
			<div ref={ref} data-so-custom-style={name} />
		</fieldset>
	);
}

/** The original image and video controls expose a media ID and an
 * independent external URL to style extensions. */
export function MediaValues({
	name,
	id,
	url,
	video = false,
}: {
	name: string;
	id: unknown;
	url: unknown;
	video?: boolean;
}) {
	const source = useRef<HTMLInputElement>(null);
	useLayoutEffect(() => {
		if (source.current) window.jQuery?.(source.current)?.trigger('change');
	}, [id, url]);
	return (
		<>
			<input
				ref={source}
				type="hidden"
				name={'style[' + name + ']'}
				value={string(id) || '0'}
				readOnly
			/>
			<input
				type="hidden"
				className={video ? 'video-fallback' : undefined}
				name={'style[' + name + '_fallback]'}
				value={string(url)}
				readOnly
			/>
		</>
	);
}

/** Older providers register a video field in PHP without a React control.
 * An attachment takes precedence while selected. The independent URL is
 * still useful if that attachment is removed on this site. */
export function VideoStyle({ name, label, style, onChange }: Field) {
	const actions = useRef<HTMLDivElement>(null);
	const address = useRef<HTMLInputElement>(null);
	const raw = string(style[name]);
	const linked = Number(raw);
	const id = Number.isSafeInteger(linked) && linked > 0 ? linked : 0;
	const fallback = name + '_fallback';
	const url = raw && !/^\d+$/.test(raw) ? raw : string(style[fallback]);
	function choose(id: number, link: string) {
		const next = { ...style };
		if (id || link) next[name] = id || '0';
		else delete next[name];
		if (link) next[fallback] = link;
		else delete next[fallback];
		onChange(next);
	}
	return (
		<fieldset className="sop-field sop-image-field">
			<legend>{label}</legend>
			<MediaValues name={name} id={id} url={url} video />
			<div className="sop-actions" ref={actions}>
				<Picker
					showAttachment
					kind="video"
					ids={[id]}
					label={
						id
							? wp.i18n.__('Replace video', 'siteorigin-panels')
							: wp.i18n.__('Choose video', 'siteorigin-panels')
					}
					pick={([file]) => choose(file.id, url)}
				/>
				{!!id && (
					<Tool
						icon="remove"
						label={wp.i18n.__('Remove selected video', 'siteorigin-panels')}
						onClick={() => {
							focusMedia(actions.current, address.current);
							choose(0, url);
						}}
					/>
				)}
			</div>
			<label className="sop-url">
				<span>{wp.i18n.__('External video URL', 'siteorigin-panels')}</span>
				<input
					ref={address}
					type="url"
					placeholder="https://"
					value={url}
					onChange={(e) => choose(id, e.target.value)}
				/>
			</label>
		</fieldset>
	);
}
