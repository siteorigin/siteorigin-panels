import { blockName } from './config.ts';
import { useDialogEvents, type DialogKind, type DialogView } from './extensions.ts';
import { historyShortcut, keepDialog, useDialogFocus } from './focus.ts';
import { composing } from './locale.ts';
import { reportExtensionError } from './hooks.ts';
import type { ButtonHTMLAttributes, ReactNode } from 'react';
const { sprintf } = wp.i18n;
const { useRef } = wp.element;

const marks = {
	logo: 'M3 3h18v7H3zM3 14h6v7H3zM13 14h8v7h-8z',
	add: 'M12 4v16M4 12h16',
	plusCircle: 'M12 8v8m-4-4h8M3 12a9 9 0 1 0 18 0a9 9 0 1 0-18 0',
	up: 'M5 12l7-7 7 7m-7-7v14',
	down: 'M5 12l7 7 7-7m-7 7V5',
	left: 'M12 5l-7 7 7 7M5 12h14',
	right: 'M12 5l7 7-7 7m7-7H5',
	chevron: 'M9 5l7 7-7 7',
	drop: 'M5 9l7 7 7-7',
	more: 'M5 12h.01M12 12h.01M19 12h.01',
	drag: 'M9 5h.01M15 5h.01M9 12h.01M15 12h.01M9 19h.01M15 19h.01',
	row: 'M3 5h18v5H3zM3 14h9v5H3zM16 14h5v5h-5z',
	grid: 'M3 3h7v7H3zM14 3h7v7h-7zM3 14h7v7H3zM14 14h7v7h-7z',
	widget: 'M4 4h16v16H4zM8 9h8M8 13h5',
	columns: 'M3 4h18v16H3zM10 4v16',
	undo: 'M8 4L3 9l5 5M3 9h11a6 6 0 0 1 0 12h-3',
	redo: 'M16 4l5 5-5 5m5-5H10a6 6 0 0 0 0 12h3',
	history: 'M3 4v6h6M3 10a9 9 0 1 1 1.7 7M12 7v5l3 2',
	preview: 'M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7zm7 0a3 3 0 1 0 6 0 3 3 0 1 0-6 0',
	edit: 'M4 20l4-1L21 6l-3-3L5 16zM14 7l3 3',
	style: 'M3 7h5m4 0h9M3 17h10m4 0h4M8 4h4v6H8zM13 14h4v6h-4z',
	hidden: 'M3 3l18 18M9 5.5q7-2 13 6.5-1.6 2.5-3.5 4M15.5 18.5Q8 21 2 12q1-2 3.5-4M9.9 9.9a3 3 0 0 0 4.2 4.2',
	close: 'M5 5l14 14M5 19L19 5',
	search: 'M3 10a7 7 0 1 0 14 0 7 7 0 1 0-14 0m12 5 6 6',
	copy: 'M8 8h13v13H8zM16 5V3H3v13h2',
	paste: 'M8 5H4v16h16V5h-4m-8-2h8v4H8zM8 12h8M8 16h5',
	remove: 'M4 6h16M9 3h6M6 6l1 15h10l1-15M10 10v7M14 10v7',
	check: 'M4 12l5 5L20 6',
	fit: 'M3 5h18v14H3zM8 10l-2 2 2 2m8-4 2 2-2 2M6 12h12',
	expand: 'M3 9V3h6M15 3h6v6M21 15v6h-6M9 21H3v-6',
	desktop: 'M3 4h18v13H3zM8 21h8M12 17v4',
	tablet: 'M5 3h14v18H5zM11 18h2',
	mobile: 'M7 2h10v20H7zM11 19h2',
	download: 'M12 3v12M7 10l5 5 5-5M4 16v5h16v-5',
	upload: 'M12 15V3M7 8l5-5 5 5M4 16v5h16v-5',
	image: 'M3 4h18v16H3zM3 17l5-5 5 5 3-3 5 5M14 9h.01',
	lock: 'M5 10h14v11H5zM8 10V7a4 4 0 0 1 8 0v3M12 14v3',
	convert: 'M3 7h18l-4-4m4 14H3l4 4',
	save: 'M3 3h14l4 4v14H3zM8 3v6h8V3M8 21v-7h8v7',
	alert: 'M12 3l10 17H2zM12 9v4m0 3v.1',
	info: 'M12 11v6m0-10v.2M3 12a9 9 0 1 0 18 0a9 9 0 1 0-18 0',
	star: 'M12 2l3 6 7 1-5 5 1 7-6-3-6 3 1-7-5-5 7-1z',
};
export type Mark = keyof typeof marks;
export function Icon({ name, size = 18 }: { name: Mark; size?: number }) {
	return (
		<svg
			className="sop-icon"
			width={size}
			height={size}
			viewBox="0 0 24 24"
			fill="none"
			stroke="currentColor"
			strokeLinecap="round"
			strokeLinejoin="round"
			strokeWidth={name === 'drag' || name === 'more' ? 3.5 : 1.8}
			aria-hidden="true"
			focusable="false"
		>
			<path d={marks[name]} />
		</svg>
	);
}

type ButtonProps = ButtonHTMLAttributes<HTMLButtonElement> & {
	icon?: Mark;
	label?: string;
	tone?: 'primary' | 'subtle' | 'warning' | 'icon' | 'plain';
};
export function Button({ icon, label, tone, children, className = '', ...rest }: ButtonProps) {
	return (
		<button
			type="button"
			className={['sop-btn', tone ? 'sop-' + tone : '', className].join(' ')}
			title={label}
			aria-label={label}
			{...rest}
		>
			{icon && <Icon name={icon} />}
			{children}
		</button>
	);
}
export function Tool({ icon, label, ...props }: ButtonProps & { icon: Mark; label: string }) {
	return <Button tone="icon" icon={icon} label={label} {...props} />;
}

export type SavePreference = {
	checked: boolean;
	change: (value: boolean) => void;
	busy: boolean;
};
type ModalProps = {
	type?: DialogKind;
	ready?: boolean;
	savePreference?: SavePreference;
	title: string;
	close: () => void;
	children: ReactNode;
	actions?: ReactNode;
	aside?: ReactNode;
	size?: 'small' | 'large' | 'wide' | 'fullscreen';
	busy?: boolean;
	classname?: string;
	view?: React.RefObject<DialogView | null>;
};
function DialogBody({
	type = 'confirm',
	title,
	close,
	view,
	children,
}: Pick<ModalProps, 'type' | 'title' | 'close' | 'view' | 'children'>) {
	const ref = useDialogEvents(type, title, close, view);
	return (
		<div
			className={
				'sop sop-dialog wp-core-ui so-panels-dialog so-panels-dialog-' +
				(type === 'widget' ? 'edit-widget' : type)
			}
			data-so-dialog={type}
			ref={ref}
			onKeyDown={(event) => {
				// Older WordPress modals treat an IME's Escape as a request
				// to dismiss the entire dialog. Keep the native input event.
				if (composing(event.nativeEvent)) event.stopPropagation();
				// Gutenberg also listens on the document. A field can use the
				// browser's own Undo without rolling back the surrounding post.
				if (type !== 'builder' && historyShortcut(event)) event.stopPropagation();
			}}
		>
			{children}
		</div>
	);
}

/** Core can decide to offer a starting pattern on an empty page, then mount
 * its modal after a layout has been inserted. A new WordPress modal asks its
 * siblings to close without a user event. Let core dismiss the obsolete
 * chooser and return focus, without discarding the open widget or changing
 * the user's preference for future pages. */
function closeLatePatterns(dialog: HTMLElement | null) {
	if (!dialog?.closest('.sop-screen-overlay[aria-hidden="true"]')) return false;
	const chooser = dialog.ownerDocument.querySelector(
		'.components-modal__screen-overlay:not([aria-hidden="true"]) .editor-start-page-options__modal',
	);
	if (!chooser || !wp.data.select('core/block-editor')?.getBlocksByName?.(blockName)?.length)
		return false;
	const buttons = chooser.querySelectorAll<HTMLButtonElement>('.components-modal__header button');
	if (buttons.length !== 1 || buttons[0].disabled) return false;
	buttons[0].click();
	return true;
}

export function Dialog({
	type,
	ready = true,
	title,
	close,
	children,
	actions,
	aside,
	size = 'large',
	busy = false,
	classname = '',
	view,
	savePreference,
}: ModalProps) {
	const Modal = wp.components.Modal;
	const pending = useRef(busy);
	const body = useRef<HTMLDivElement>(null);
	useDialogFocus(type, body, ready);
	wp.element.useLayoutEffect(() => {
		// Keep edits made after a validation request from being replaced by
		// its earlier snapshot. The cancel action stays outside this region.
		body.current?.toggleAttribute('inert', busy);
	}, [busy]);
	pending.current = busy;
	const dismiss = () => {
		if (!pending.current) close();
	};
	return (
		<Modal
			overlayClassName="sop-screen-overlay"
			className={'sop-modal sop-modal--' + size + ' ' + classname}
			title={title}
			{...(type === 'builder' && { __experimentalHideHeader: true, contentLabel: title })}
			shouldCloseOnClickOutside={false}
			onRequestClose={(event?: unknown) => {
				if (event === undefined && closeLatePatterns(body.current)) return;
				dismiss();
			}}
			onKeyDown={keepDialog}
		>
			<DialogBody type={type} title={title} close={dismiss} view={view}>
				<div ref={body} className="sop-dialog__body" aria-busy={busy}>
					{children}
				</div>
				{(actions || aside) && (
					<div className="sop-dialog__bar">
						<div className="sop-actions">
							{aside}
							{savePreference && (
								<label
									className="sop-check"
									title={wp.i18n.__(
										'Save all changes to this page when you apply.',
										'siteorigin-panels',
									)}
								>
									<input
										type="checkbox"
										checked={savePreference.checked}
										disabled={busy || savePreference.busy}
										onChange={(event) =>
											savePreference.change(event.target.checked)
										}
									/>
									{wp.i18n.__('Save all changes now', 'siteorigin-panels')}
								</label>
							)}
						</div>
						<div className="sop-actions sop-main-actions">{actions}</div>
					</div>
				)}
			</DialogBody>
		</Modal>
	);
}

type Choice<T extends string> = { id: T; label: string; icon?: Mark; disabled?: boolean };
export function Switch<T extends string>({
	choices,
	value,
	onChange,
	label,
	compact = false,
}: {
	choices: Choice<T>[];
	value: T;
	onChange: (next: T) => void;
	label: string;
	compact?: boolean;
}) {
	return (
		<div role="group" aria-label={label} className="sop-switch">
			{choices.map((choice) => (
				<Button
					key={choice.id}
					icon={choice.icon}
					tone="subtle"
					aria-pressed={value === choice.id}
					onClick={() => onChange(choice.id)}
					disabled={choice.disabled}
					label={compact ? choice.label : undefined}
				>
					{!compact && choice.label}
				</Button>
			))}
		</div>
	);
}

export function Message({
	children,
	error = false,
	onClose,
}: {
	children: ReactNode;
	error?: boolean;
	onClose?: () => void;
}) {
	return (
		<div
			className={'sop-message' + (error ? ' sop-message--error' : '')}
			role={error ? 'alert' : 'status'}
		>
			<Icon name={error ? 'alert' : 'info'} />
			<div>{children}</div>
			{onClose && (
				<Tool
					icon="close"
					label={wp.i18n.__('Dismiss', 'siteorigin-panels')}
					onClick={onClose}
				/>
			)}
		</div>
	);
}

export function Busy({ children }: { children?: ReactNode }) {
	return (
		<div className="sop-busy" role="status">
			<span aria-hidden="true" />
			{children || wp.i18n.__('Loading…', 'siteorigin-panels')}
		</div>
	);
}

export function ExtensionNotice() {
	return (
		<Message error>
			{wp.i18n.__(
				'An extension could not load its controls. Your layout is unchanged.',
				'siteorigin-panels',
			)}
		</Message>
	);
}

/** A supplied React control can fail later than the filter that created it.
 * Isolate it from the editor and its unsaved history. */
export class ExtensionGuard extends wp.element.Component<
	{ name: string; children: ReactNode },
	{ failed: boolean }
> {
	state = { failed: false };
	static getDerivedStateFromError() {
		return { failed: true };
	}
	componentDidCatch(error: Error) {
		reportExtensionError(error, this.props.name);
	}
	render() {
		return this.state.failed ? <ExtensionNotice /> : this.props.children;
	}
}

export function Search({
	value,
	set,
	placeholder,
}: {
	value: string;
	set: (next: string) => void;
	placeholder: string;
}) {
	return (
		<div className="sop-search">
			<Icon name="search" size={20} />
			<input
				type="search"
				aria-label={placeholder}
				placeholder={placeholder}
				value={value}
				onChange={(e) => set(e.target.value)}
			/>
		</div>
	);
}

export function Confirm({
	title,
	children,
	accept,
	ok,
	cancel,
	warning = false,
	disabled = false,
}: {
	title: string;
	children: ReactNode;
	accept: string;
	ok: () => void;
	cancel: () => void;
	warning?: boolean;
	disabled?: boolean;
}) {
	return (
		<Dialog
			title={title}
			close={cancel}
			size="small"
			actions={
				<>
					<Button tone="plain" onClick={cancel}>
						{wp.i18n.__('Cancel', 'siteorigin-panels')}
					</Button>
					<Button tone={warning ? 'warning' : 'primary'} onClick={ok} disabled={disabled}>
						{accept}
					</Button>
				</>
			}
		>
			<div className="sop-inset">{children}</div>
		</Dialog>
	);
}

/** Keep the settings form mounted while asking about a deletion. Cancel
 * must return to the same controls, including any uncommitted edits. */
export function ItemActions({
	kind,
	duplicate,
	remove,
	disabled,
}: {
	kind: 'widget' | 'row';
	duplicate?: () => void;
	remove?: () => void;
	disabled?: boolean;
}) {
	const [confirming, ask] = wp.element.useState(false);
	const widget = kind === 'widget';
	return (
		<>
			{duplicate && (
				<Tool
					icon="copy"
					label={
						widget
							? wp.i18n.__('Duplicate widget', 'siteorigin-panels')
							: wp.i18n.__('Duplicate row', 'siteorigin-panels')
					}
					title={wp.i18n.__(
						'Create a copy with these settings. The original stays unchanged.',
						'siteorigin-panels',
					)}
					disabled={disabled}
					onClick={duplicate}
				/>
			)}
			{remove && (
				<Tool
					icon="remove"
					label={
						widget
							? wp.i18n.__('Delete widget', 'siteorigin-panels')
							: wp.i18n.__('Delete row', 'siteorigin-panels')
					}
					disabled={disabled}
					onClick={() => ask(true)}
				/>
			)}
			{remove && confirming && (
				<Confirm
					warning
					title={
						widget
							? wp.i18n.__('Delete this widget?', 'siteorigin-panels')
							: wp.i18n.__(
									'Delete this row and all its widgets?',
									'siteorigin-panels',
								)
					}
					accept={wp.i18n.__('Delete', 'siteorigin-panels')}
					disabled={disabled}
					cancel={() => ask(false)}
					ok={remove}
				>
					<p>
						{wp.i18n.__(
							'Any changes in this dialog will be discarded.',
							'siteorigin-panels',
						)}
					</p>
				</Confirm>
			)}
		</>
	);
}

export function ConfirmAudience({
	copy,
	ok,
	cancel,
}: {
	copy?: boolean | 'clipboard';
	ok: () => void;
	cancel: () => void;
}) {
	return (
		<Confirm
			warning
			title={wp.i18n.__('Change who can see this content?', 'siteorigin-panels')}
			accept={
				copy
					? wp.i18n.__('Copy anyway', 'siteorigin-panels')
					: wp.i18n.__('Move anyway', 'siteorigin-panels')
			}
			ok={ok}
			cancel={cancel}
		>
			<p>
				{copy === 'clipboard'
					? wp.i18n.__(
							'This copy leaves out visibility rules inherited from its parents. Pasting it elsewhere could make this content visible to more people.',
							'siteorigin-panels',
						)
					: wp.i18n.__(
							'The destination does not have the same visibility rules. More people may be able to see this content after you save.',
							'siteorigin-panels',
						)}
			</p>
		</Confirm>
	);
}
export function rowName(index: number, label?: unknown) {
	return (
		(typeof label === 'string' && label.trim()) ||
		sprintf(wp.i18n.__('Row %d', 'siteorigin-panels'), index + 1)
	);
}
export function columnName(index: number) {
	return sprintf(wp.i18n.__('Column %d', 'siteorigin-panels'), index + 1);
}
