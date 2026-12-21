import type { ButtonHTMLAttributes, ReactNode } from 'react';
const { __, sprintf } = wp.i18n;
const { useState, useRef, useEffect } = wp.element;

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
	close: 'M5 5l14 14M5 19L19 5',
	search: 'M3 10a7 7 0 1 0 14 0 7 7 0 1 0-14 0m12 5 6 6',
	copy: 'M8 8h13v13H8zM16 5V3H3v13h2',
	paste: 'M8 5H4v16h16V5h-4m-8-2h8v4H8zM8 12h8M8 16h5',
	remove: 'M4 6h16M9 3h6M6 6l1 15h10l1-15M10 10v7M14 10v7',
	check: 'M4 12l5 5L20 6',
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

type ModalProps = {
	title: string;
	close: () => void;
	children: ReactNode;
	actions?: ReactNode;
	aside?: ReactNode;
	size?: 'small' | 'large' | 'wide' | 'fullscreen';
	busy?: boolean;
	classname?: string;
};
export function Dialog({
	title,
	close,
	children,
	actions,
	aside,
	size = 'large',
	busy = false,
	classname = '',
}: ModalProps) {
	const Modal = wp.components.Modal;
	const pending = useRef(busy);
	pending.current = busy;
	return (
		<Modal
			className={'sop-modal sop-modal--' + size + ' ' + classname}
			title={title}
			shouldCloseOnClickOutside={false}
			onRequestClose={() => {
				if (!pending.current) close();
			}}
		>
			<div className="sop sop-dialog" data-so-dialog="">
				<div className="sop-dialog__body" aria-busy={busy}>
					{children}
				</div>
				{(actions || aside) && (
					<div className="sop-dialog__bar">
						<div className="sop-actions">{aside}</div>
						<div className="sop-actions sop-main-actions">{actions}</div>
					</div>
				)}
			</div>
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
				<Tool icon="close" label={__('Dismiss', 'siteorigin-panels')} onClick={onClose} />
			)}
		</div>
	);
}

export function Busy({ children }: { children?: ReactNode }) {
	return (
		<div className="sop-busy" role="status">
			<span aria-hidden="true" />
			{children || __('Loading…', 'siteorigin-panels')}
		</div>
	);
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
				autoFocus
			/>
		</div>
	);
}

export type MenuAction = {
	label: string;
	icon: Mark;
	disabled?: boolean;
	run: () => void;
	destructive?: boolean;
};
export function Actions({
	actions,
	label,
	align = 'right',
}: {
	actions: MenuAction[];
	label: string;
	align?: 'right' | 'left';
}) {
	const [open, set] = useState(false);
	const wrap = useRef<HTMLDivElement>(null);
	const buttons = () =>
		Array.from(
			wrap.current?.querySelectorAll<HTMLButtonElement>('[role="menuitem"]:enabled') || [],
		);
	function focusTrigger() {
		wrap.current?.querySelector<HTMLButtonElement>('[aria-haspopup]')?.focus();
	}
	useEffect(() => {
		if (!open || !wrap.current) return;
		const doc = wrap.current.ownerDocument;
		const outside = (e: Event) => {
			if (!wrap.current?.contains(e.target as Node)) set(false);
		};
		doc.addEventListener('pointerdown', outside, true);
		doc.addEventListener('focusin', outside, true);
		buttons()[0]?.focus({ preventScroll: true });
		return () => {
			doc.removeEventListener('pointerdown', outside, true);
			doc.removeEventListener('focusin', outside, true);
		};
	}, [open]);
	return (
		<div className="sop-actions-menu" ref={wrap}>
			<Tool
				icon="more"
				label={label}
				aria-haspopup="menu"
				aria-expanded={open}
				onClick={() => set(!open)}
			/>
			{open && (
				<div
					className={'sop-menu sop-menu--' + align}
					role="menu"
					aria-label={label}
					onKeyDown={(e) => {
						if (!['ArrowUp', 'ArrowDown', 'Home', 'End', 'Escape'].includes(e.key))
							return;
						e.preventDefault();
						e.stopPropagation();
						if (e.key === 'Escape') {
							set(false);
							focusTrigger();
							return;
						}
						const items = buttons();
						const i = items.indexOf(e.target as HTMLButtonElement);
						const next =
							e.key === 'Home'
								? 0
								: e.key === 'End'
									? items.length - 1
									: (i + (e.key === 'ArrowUp' ? -1 : 1) + items.length) %
										items.length;
						items[next]?.focus();
					}}
				>
					{actions.map((action, i) => (
						<Button
							key={i}
							role="menuitem"
							icon={action.icon}
							tone={action.destructive ? 'warning' : 'plain'}
							disabled={action.disabled}
							onClick={() => {
								set(false);
								focusTrigger();
								action.run();
							}}
						>
							{action.label}
						</Button>
					))}
				</div>
			)}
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
}: {
	title: string;
	children: ReactNode;
	accept: string;
	ok: () => void;
	cancel: () => void;
	warning?: boolean;
}) {
	return (
		<Dialog
			title={title}
			close={cancel}
			size="small"
			actions={
				<>
					<Button tone="plain" onClick={cancel}>
						{__('Cancel', 'siteorigin-panels')}
					</Button>
					<Button tone={warning ? 'warning' : 'primary'} onClick={ok}>
						{accept}
					</Button>
				</>
			}
		>
			<div className="sop-inset">{children}</div>
		</Dialog>
	);
}

export function rowName(index: number, label?: unknown) {
	return (
		(typeof label === 'string' && label.trim()) ||
		sprintf(__('Row %d', 'siteorigin-panels'), index + 1)
	);
}
export function columnName(index: number) {
	return sprintf(__('Column %d', 'siteorigin-panels'), index + 1);
}
