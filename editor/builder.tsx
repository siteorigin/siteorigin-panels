import { announce } from './hooks.ts';
import { editorView, extensionScope, ExtensionContext, type Controller } from './extensions.ts';
import { useViewEvents } from './view-events.ts';
import { guardBackspace, historyFocus, ownsShortcut, useBoardFocus } from './focus.ts';
import type { LayoutOrder } from './collections.ts';
import {
	permissions,
	allowedChange,
	editable,
	recoveryPage,
	rowCommands,
	inMode,
	type Supports,
} from './supports.ts';
import { asChild, hiddenInRow, nestedView } from './nested.ts';
import {
	AudienceContext,
	EditingContext,
	useAudience,
	usePostId,
	useReviewUrl,
} from './context.ts';
import { fieldControls } from './legacy-form.tsx';
import { Canvas } from './canvas.tsx';
import {
	config,
	failure,
	layoutClass,
	legacy,
	libraryLabel,
	layoutTab,
	loopClass,
	type BuilderInput,
	type LayoutInput,
} from './config.ts';
import {
	commit,
	current,
	findSnapshot,
	jump,
	receiveOrder,
	restore,
	start,
	type History,
} from './history.ts';
import {
	addresses,
	encodedLike,
	bool,
	cloneRow,
	cloneColumn,
	columnInsert,
	columnMove,
	cloneWidget,
	columnAddress,
	columnAt,
	createWidget,
	detached,
	emptyPage,
	emptyPane,
	merge,
	newRow,
	readStored,
	recoveryLayout,
	replacement,
	rowDelete,
	rowEdit,
	rowInsert,
	rowMove,
	targets,
	widgetAt,
	widgetDelete,
	widgetDestination,
	widgetEdit,
	widgetInsert,
	widgetMove,
	write,
	type Address,
	type Column,
	type Layout,
	type Page,
	type Row,
	type Side,
	type Target,
	type Widget,
} from './layout.ts';
import { MoveDialog } from './placement.tsx';
import {
	changesAudience,
	copySource,
	type Piece,
	type OtherLayouts,
	type Subject,
} from './exchange.ts';
import { LayoutLibrary, HistoryDialog } from './library.tsx';
import { Devices, Preview, type Device } from './preview.tsx';
import { ColumnDialog, RowDialog } from './row.tsx';
import { ExistingContent } from './reconstruct.tsx';
import { attachmentIds, loadAttachments, type Attachments } from './block-media.ts';
import { clipboardLimit, copy } from './clipboard.ts';
import { download, downloadSource } from './transfer.ts';
import { DownloadBackup, useDownloadNotice } from './layout-download.tsx';
import { Busy, Button, Confirm, ConfirmAudience, Dialog, Icon, Message, Tool } from './ui.tsx';
import { Actions, MenuProvider, type MenuAction } from './menu.tsx';
import { placeLayout } from './legacy-model.ts';
import { rememberWidget, WidgetDialog, WidgetLibrary } from './widget.tsx';
import type { ValidationHost } from './validation.ts';

const { sprintf } = wp.i18n;
const { useEffect, useState, useMemo, useRef, useLayoutEffect } = wp.element;

type Modal =
	| { kind: 'row'; index: number; styles?: boolean }
	| { kind: 'row'; index?: never; styles?: never; at: number }
	| { kind: 'column'; where: Address }
	| { kind: 'pick'; to: Target }
	| { kind: 'widget'; to: Target; widget: Widget; create: boolean; styles?: boolean }
	| { kind: 'move'; from: Target; piece: Piece }
	| { kind: 'history' }
	| { kind: 'paste' | 'library'; to?: Target }
	| { kind: 'delete'; label: string; action: () => void }
	| { kind: 'audience'; action: () => void; clipboard?: boolean }
	| { kind: 'convert'; intent: 'block' | 'classic' }
	| { kind: 'existing'; content: string }
	| { kind: 'core' };

export type Commands = {
	getData: () => Layout;
	setData: (value: unknown, position?: Side) => void;
	restore: (value: Layout, order?: LayoutOrder) => boolean;
	addRow: () => void;
	addWidget: () => void;
	showHistory: () => void;
	showLibrary: () => void;
	openEditor: () => void;
	openLive: () => void;
	convert: () => void;
	undo: () => void;
	redo: () => void;
};
type Host = {
	layoutWidget?: boolean;
	owner?: Controller;
	recovery?: React.ReactNode;
	kind?: 'classic' | 'block' | 'field' | 'home';
	postLayout?: () => boolean;
	commands?: React.MutableRefObject<Commands | null>;
	preview?: boolean;
	edit?: () => void;
	convert?: (intent: 'block' | 'classic' | 'cancel', layout: Layout) => void;
	backToClassic?: () => void;
	source?: () => string;
	exportName?: () => string | undefined;
	toBlocks?: (layout: Page, images?: Attachments) => void;
	otherLayouts?: OtherLayouts;
	audience?: () => unknown[];
	save?: () => void | Promise<void>;
	validationHost?: ValidationHost;
	toggleSelection?: (enabled: boolean) => void;
	live?: boolean;
};
export type BuilderProps = Omit<BuilderInput, 'onChange'> &
	Host & { onChange: (layout: Layout, merged?: boolean) => void };
function input(value: unknown, layoutOrder?: unknown): History | null {
	try {
		return start(readStored(value, layoutOrder));
	} catch {
		return null;
	}
}

function downloadable(value: unknown): string {
	try {
		return typeof value === 'string' ? value : JSON.stringify(value);
	} catch {
		return '';
	}
}

type ProtectedLayout = { value: unknown; kind: Host['kind'] };
function InvalidLayout({ value, kind }: ProtectedLayout) {
	const original = downloadable(value);
	const review = useReviewUrl();
	const file = useDownloadNotice();
	return (
		<div
			className="sop sop-protected so-panels-load-failed-notice"
			onKeyDownCapture={guardBackspace}
		>
			<Message error>
				<strong>
					{wp.i18n.__('This layout could not be opened safely.', 'siteorigin-panels')}
				</strong>
				<p>
					{wp.i18n.__(
						'The saved layout is unchanged. Download a copy before repairing any missing rows, columns or widget references.',
						'siteorigin-panels',
					)}
				</p>
				<div className="sop-actions">
					{original && (
						<Button
							icon="download"
							onClick={() =>
								file.check(downloadSource(original, 'siteorigin-original'))
							}
						>
							{wp.i18n.__('Download original data', 'siteorigin-panels')}
						</Button>
					)}
					{(kind === 'classic' || kind === 'block') && review && (
						<a href={review} target="_blank" rel="noopener noreferrer">
							{wp.i18n.__('Review recovery options', 'siteorigin-panels')}
						</a>
					)}
				</div>
			</Message>
			{file.notice}
		</div>
	);
}
class Guard extends wp.element.Component<
	ProtectedLayout & { children: React.ReactNode },
	{ failed: boolean }
> {
	state = { failed: false };
	static getDerivedStateFromError() {
		return { failed: true };
	}
	componentDidCatch(error: Error) {
		announce('editorError', error);
	}
	render() {
		return this.state.failed ? (
			<InvalidLayout value={this.props.value} kind={this.props.kind} />
		) : (
			this.props.children
		);
	}
}
export function Builder(props: BuilderProps) {
	const audience = useAudience(props.audience);
	return (
		<Guard value={props.value} kind={props.kind}>
			<AudienceContext.Provider value={audience}>
				<Editor {...props} audience={audience} />
			</AudienceContext.Provider>
		</Guard>
	);
}

function FilteredField({ value, onChange, layoutOrder, layoutWidget, builderType }: LayoutInput) {
	const postId = usePostId();
	const fingerprint = downloadable(value);
	const [result, resolved] = useState<{
		postId: number;
		fingerprint: string;
		controls: Supports;
	}>();
	const [problem, failed] = useState('');
	const [retry, again] = useState(0);
	const local = useRef<string | null>(null);
	const current =
		result?.postId === postId &&
		(result.fingerprint === fingerprint || local.current === fingerprint);
	// The same component can receive a different repeater item after a move.
	// Keep local edits and their history mounted, but check every new item.
	useEffect(() => {
		if (current) return;
		const request = new AbortController();
		local.current = null;
		failed('');
		fieldControls(postId, value, request.signal)
			.then((controls) => {
				if (!request.signal.aborted) resolved({ postId, fingerprint, controls });
			})
			.catch((reason) => {
				if (!request.signal.aborted) failed(failure(reason));
			});
		return () => request.abort();
	}, [current, postId, fingerprint, retry]);
	if (current)
		return (
			<LayoutField
				value={value}
				builderType={builderType}
				layoutWidget={layoutWidget}
				layoutOrder={layoutOrder}
				supports={result.controls}
				onChange={(next) => {
					local.current = downloadable(next);
					onChange(next);
				}}
			/>
		);
	if (problem)
		return (
			<Message error>
				{problem}{' '}
				<Button onClick={() => again((i) => i + 1)}>
					{wp.i18n.__('Retry', 'siteorigin-panels')}
				</Button>
			</Message>
		);
	return <Busy>{wp.i18n.__('Loading widget settings…', 'siteorigin-panels')}</Busy>;
}

export function LayoutField({
	value,
	onChange,
	supports,
	layoutOrder,
	layoutWidget,
	builderType,
}: LayoutInput) {
	if (config.layoutBuilderSupports && !supports)
		return (
			<FilteredField
				value={value}
				builderType={builderType}
				onChange={onChange}
				layoutOrder={layoutOrder}
				layoutWidget={layoutWidget}
			/>
		);
	// Empty strings represent a new, unconfigured *nested* field only.
	const empty = emptyPane(value);
	return (
		<Builder
			kind="field"
			builderType={builderType}
			layoutWidget={layoutWidget}
			layoutOrder={layoutOrder}
			supports={supports}
			value={empty ? false : value}
			onChange={(layout) => onChange(encodedLike(value, layout))}
		/>
	);
}

function HiddenWidgets({ locked }: { locked: boolean }) {
	const review = useReviewUrl();
	return (
		<Message>
			{wp.i18n.__(
				'This layout includes nested widgets that were hidden in older versions. Their data is preserved.',
				'siteorigin-panels',
			)}{' '}
			{locked &&
				wp.i18n.__(
					'The structure of this nested layout is locked.',
					'siteorigin-panels',
				)}{' '}
			{review && (
				<a href={review} target="_blank" rel="noopener noreferrer">
					{wp.i18n.__(
						'Recover hidden widgets in a separate draft under Tools → Page Builder.',
						'siteorigin-panels',
					)}
				</a>
			)}
		</Message>
	);
}

function Editor({
	value: supplied,
	layoutOrder: order,
	layoutWidget = false,
	builderType = layoutWidget ? 'layout_widget' : 'standalone',
	recovery,
	onChange,
	commands: suppliedCommands,
	owner,
	kind = 'field',
	postLayout,
	preview = false,
	edit,
	convert,
	backToClassic,
	source,
	exportName,
	toBlocks,
	otherLayouts,
	audience,
	save,
	validationHost,
	supports: controls,
	toggleSelection,
	live: initialLive = false,
}: BuilderProps) {
	const preserved = useMemo(
		() => (layoutWidget ? nestedView(supplied, order) : undefined),
		[layoutWidget, supplied, order],
	);
	const value = preserved?.value ?? supplied;
	const layoutOrder = preserved?.order ?? order;
	const locked = !!preserved;
	const mode = wp.element.useContext(EditingContext);
	const localCommands = useRef<Commands | null>(null);
	const commands = suppliedCommands ?? localCommands;
	const supports = useMemo(() => {
		const settings = permissions(kind === 'field' ? controls : config.builderSupports);
		return inMode(settings, locked && mode === 'default' ? 'contentOnly' : mode);
	}, [kind, controls, config.builderSupports, locked, mode]);
	const scope = useMemo(
		() => extensionScope(owner ?? editorView('', commands, supports, builderType)),
		[owner, commands, supports, builderType],
	);
	const previewWidth = useRef(0);
	const [history, render] = useState<History | null>(() => input(value, layoutOrder));
	const hasHiddenWidgets = useMemo(
		() => locked || (!!history && current(history).rows.some(hiddenInRow)),
		[locked, history],
	);
	const [modal, open] = useState<Modal | null>(null);
	const [selectedColumn, choose] = useState<string>();
	const active = useMemo(
		() => (history ? columnAddress(current(history), selectedColumn) : undefined),
		[history, selectedColumn],
	);
	const [live, expand] = useState(initialLive && supports.liveEditor);
	const rememberFocus = useBoardFocus(scope.root, live, !!preview, !!modal);
	const [device, setDevice] = useState<Device>(() =>
		window.matchMedia('(max-width: 520px) and (pointer: coarse)').matches
			? 'mobile'
			: 'desktop',
	);
	const [fit, fitFrame] = useState(true);
	const [dimensions, measure] = useState('');
	const [info, say] = useState('');
	const [error, fail] = useState('');
	const file = useDownloadNotice();
	const [rejected, reject] = useState(false);
	const [saving, busy] = useState(false);
	// Save Now is local to this editor session. It is never inherited by
	// nested layout fields or a different post.
	const [saveNow, chooseSave] = useState(false);
	const savePreference = save
		? { checked: saveNow, change: chooseSave, busy: saving }
		: undefined;
	const [intent, plan] = useState<'classic' | 'block' | null>(null);
	const [collapsed, collapse] = useState(false);
	const hostState = useRef(history);
	// Keys live only as long as the host keeps these payloads. An entry ID
	// lets Gutenberg return to the right occurrence of repeated content
	// without retaining old layouts beyond the builder's history limit.
	const [published] = useState(() => {
		const ids = new WeakMap<object, symbol>();
		if (history && value && typeof value === 'object')
			ids.set(value, history.entries[history.cursor].id);
		return ids;
	});
	const changed = useRef<string | null>(null);
	const fingerprint = useMemo(() => downloadable(value), [value]);
	const incoming = useRef(fingerprint);
	const orderKey = useMemo(() => (layoutOrder ? downloadable(layoutOrder) : ''), [layoutOrder]);
	const appliedOrder = useRef(orderKey);
	const pendingOrder = useRef<{ source: unknown; hint: unknown } | null>(null);
	const liveLock = useRef(false);

	function close() {
		open(null);
	}
	function invalid(message: string) {
		fail(message);
	}

	// The block or a parent can be hidden or locked while the conversion
	// dialog is waiting for image data. Dismiss it and cancel the lookup.
	const lostConversion = modal?.kind === 'core' && (!toBlocks || !supports.revertToEditor);
	useLayoutEffect(() => {
		if (!lostConversion) return;
		close();
		invalid(
			wp.i18n.__(
				'Conversion stopped. Check the layout’s visibility and editing permissions.',
				'siteorigin-panels',
			),
		);
	}, [lostConversion]);

	function ordered(history: History) {
		const pending = pendingOrder.current;
		if (!pending || !hostState.current) return history;
		pendingOrder.current = null;
		return receiveOrder(history, pending.source, pending.hint, current(hostState.current));
	}

	// An undo, pattern update, or form reset outside this editor can replace
	// the complete document. Acknowledge our own controlled writes without a
	// second change. Other writes invalidate dialogs based on stale addresses.
	useLayoutEffect(() => {
		if (fingerprint === incoming.current) {
			// A second entity response can supply the same JSON with a key
			// order for the first time. Keep a dialog's original addresses
			// until it applies or cancels the outstanding changes.
			if (orderKey && orderKey !== appliedOrder.current) {
				appliedOrder.current = orderKey;
				pendingOrder.current = { source: value, hint: layoutOrder };
			}
			if (!modal && pendingOrder.current && hostState.current) {
				const next = ordered(hostState.current);
				if (next !== hostState.current) {
					hostState.current = next;
					render(next);
					choose(undefined);
				}
			}
			return;
		}
		pendingOrder.current = null;
		appliedOrder.current = orderKey;
		incoming.current = fingerprint;
		if (fingerprint === changed.current) {
			// A host may store an immutable copy of the submitted settings.
			const saved = hostState.current;
			if (saved && value && typeof value === 'object')
				published.set(value, saved.entries[saved.cursor].id);
			return;
		}
		changed.current = null;
		const fresh = input(value, layoutOrder);
		const previous = hostState.current;
		let next = fresh;
		if (previous && fresh) {
			// An untouched block can omit panelsData, and old blocks can hold
			// a JSON string or omit widgets. Compare their validated layouts
			// with the same representation used for local history entries.
			const incomingLayout =
				value &&
				typeof value === 'object' &&
				Object.prototype.hasOwnProperty.call(value, 'widgets')
					? fingerprint
					: downloadable(write(current(fresh)));
			const found = findSnapshot(
				previous,
				(page) => downloadable(write(page)) === incomingLayout,
				value && typeof value === 'object' ? published.get(value) : undefined,
			);
			if (found !== -1) next = jump(previous, found);
		}
		if (next && value && typeof value === 'object')
			published.set(value, next.entries[next.cursor].id);
		hostState.current = next;
		render(next);
		choose(undefined);
		close();
		say('');
	}, [fingerprint, value, layoutOrder, orderKey, modal, published]);

	useEffect(() => {
		if (!info) return;
		const timer = window.setTimeout(() => say(''), live ? 2300 : 4500);
		return () => window.clearTimeout(timer);
	}, [info, live]);

	function documentData(page: Page) {
		const data = write(page);
		return layoutWidget && !preserved ? asChild(data) : data;
	}
	function publish(next: History, label: string) {
		if (!hostState.current || hostState.current === next) return;
		next = ordered(next);
		const data = documentData(current(next));
		changed.current = downloadable(data);
		hostState.current = next;
		render(next);
		say(label);
		fail('');
		reject(false);
		close();
		// A widget or old event listener may edit the object it receives in
		// place. Changes must only enter the timeline through a real command.
		const serialized = preserved ? downloadable(preserved.restore(data)) : changed.current;
		const payload = JSON.parse(serialized);
		published.set(payload, next.entries[next.cursor].id);
		if (kind === 'block' && next.merged) onChange(payload, true);
		else onChange(payload);
		if (scope.interested('content_change'))
			scope.emit('content_change', JSON.parse(serialized));
		if (scope.owner.hasListeners('change:data'))
			scope.owner.trigger('change:data', JSON.parse(serialized));
		if (scope.owner.hasListeners('change')) scope.owner.trigger('change');
		if (scope.interested('refresh_panels_data'))
			scope.emit('refresh_panels_data', JSON.parse(serialized), { kind, label });
		if (wp.hooks?.hasAction?.('siteorigin.panels.changed') !== false)
			announce('changed', JSON.parse(serialized), {
				kind,
				label,
			});
	}
	function apply(
		next: Page,
		label: string,
		group?: string,
		origin: 'board' | 'dialog' | 'navigate' = 'board',
	) {
		if (!history || hostState.current !== history) {
			invalid(
				wp.i18n.__(
					'The layout changed. Reopen the settings to continue.',
					'siteorigin-panels',
				),
			);
			close();
			return;
		}
		if (!allowedChange(current(history), next, supports)) {
			invalid(
				wp.i18n.__(
					'This change is restricted by the layout template.',
					'siteorigin-panels',
				),
			);
			close();
			return;
		}
		// Reviewing an existing item leaves the saved metadata, history and
		// autosave untouched. An explicit host save can still proceed.
		if (origin !== 'board' && next === current(history)) close();
		else publish(commit(history, next, label, group), label);
		// Previous and Next commit to this layout. Only the explicit Apply
		// and save action should save the entire WordPress document.
		if (origin === 'dialog' && save && saveNow) void saveHost();
		return true;
	}
	function step(delta: number) {
		if (!supports.history) return;
		const timeline = hostState.current;
		if (!timeline) return;
		publish(
			jump(timeline, timeline.cursor + delta),
			delta > 0
				? wp.i18n.__('Redo', 'siteorigin-panels')
				: wp.i18n.__('Undo', 'siteorigin-panels'),
		);
	}
	function addRow(at = active ? active.row + 1 : page.rows.length) {
		if (!supports.addRow) return;
		edit?.();
		open({ kind: 'row', at });
	}
	function openRow(index: number, styles = false) {
		if (!supports.editRow) return;
		edit?.();
		open({ kind: 'row', index, styles });
	}
	function begin(target?: Target, name?: string) {
		if (!supports.addWidget || !history) return;
		edit?.();
		const to = target || widgetDestination(current(history), active);
		if (!name) {
			open({ kind: 'pick', to });
			return;
		}
		const widget = createWidget(
			name,
			name === loopClass && config.postLoop
				? { template: config.postLoop.defaultTemplate || '' }
				: {},
		);
		const instant = legacy().instant_open ?? config.settings['instant-open-widgets'] ?? true;
		if (!bool(instant) && name !== layoutClass) {
			insertWidget(to, widget);
			rememberWidget(name);
		} else open({ kind: 'widget', to, widget, create: true });
	}
	function editWidget(to: Target, styles = false) {
		if (!history || !hostState.current) return;
		const source = current(history);
		const active = current(hostState.current);
		if (source !== active) {
			const key = widgetAt(source, to).key;
			const updated = targets(active).find((target) => widgetAt(active, target).key === key);
			if (!updated) return;
			to = updated;
		}
		const widget = widgetAt(active, to);
		if (!editable(widget, supports)) return;
		open({ kind: 'widget', to, widget, create: false, styles: styles && supports.addWidget });
	}
	function openLive() {
		if (!supports.liveEditor) return;
		say('');
		collapse(false);
		expand(true);
	}
	useLayoutEffect(() => {
		if (!commands || !history) return;
		commands.current = {
			getData: () => {
				const data = documentData(current(hostState.current || history));
				return detached(preserved ? preserved.restore(data) : data);
			},
			setData: (data, position) => {
				let next: Page;
				try {
					next = placeLayout(current(history), data, position);
				} catch (reason) {
					scope.emit('load_panels_data_failed', reason);
					reject(true);
					return;
				}
				scope.loading = true;
				apply(next, wp.i18n.__('Change layout', 'siteorigin-panels'));
				if (hostState.current === history) scope.loading = false;
			},
			restore: (data, order) => {
				try {
					const prior = current(history);
					const next = recoveryPage(
						prior,
						replacement(prior, recoveryLayout(data, order, prior), false),
						supports,
					);
					if (next && hostState.current === history) {
						apply(next, wp.i18n.__('Restore recovery copy', 'siteorigin-panels'));
						return true;
					}
				} catch {
					// Always keep the original and offer to download unrecognized data.
				}
				invalid(
					wp.i18n.__(
						'The copy does not match this layout. Download it to keep a copy of your work.',
						'siteorigin-panels',
					),
				);
				return false;
			},
			addRow,
			addWidget: () => begin(),
			showHistory: () => supports.history && open({ kind: 'history' }),
			showLibrary: () => supports.prebuilt && open({ kind: 'library' }),
			openEditor: () => edit?.(),
			openLive,
			convert: () => toBlocks && supports.revertToEditor && open({ kind: 'core' }),
			undo: () => step(-1),
			redo: () => step(1),
		};
		return () => {
			commands.current = null;
		};
	});
	useViewEvents(scope, history, supports, apply);
	useEffect(() => {
		if (!live || !toggleSelection) return;
		toggleSelection(false);
		return () => toggleSelection(true);
	}, [live, toggleSelection]);
	if (!history) return <InvalidLayout value={value} kind={kind} />;
	const page = current(history);
	const positions = targets(page);
	const count = positions.length;
	function adjacent(widget: Widget) {
		// Storage order may differ from the order of cards on the board.
		const available = positions.filter((to) => editable(widgetAt(page, to), supports));
		const index = available.findIndex((to) => widgetAt(page, to).key === widget.key);
		if (index < 0 || available.length < 2) return;
		return { previous: available[index - 1], next: available[index + 1] };
	}
	function insertWidget(to: Target, widget: Widget, fromDialog = false, pasted = false) {
		if (!supports.addWidget) return;
		if (!pasted) {
			scope.emit('before_user_adds_widget');
			scope.inserted.add(widget.key);
		}
		let updated = page;
		if (to.row === page.rows.length) updated = rowInsert(page, page.rows.length, newRow());
		choose(columnAt(updated, to).key);
		return apply(
			widgetInsert(updated, to, widget),
			pasted
				? wp.i18n.__('Widget pasted', 'siteorigin-panels')
				: wp.i18n.__('Add widget', 'siteorigin-panels'),
			undefined,
			fromDialog ? 'dialog' : 'board',
		);
	}
	function requestCopy(subject?: Subject) {
		const { item, losesInheritedVisibility } = copySource(page, subject, audience);
		if (!losesInheritedVisibility()) return void copyItem(item);
		open({
			kind: 'audience',
			clipboard: true,
			action: () => {
				close();
				void copyItem(item);
			},
		});
	}
	async function copyItem(item: Widget | Row | Column | Page) {
		try {
			const where = await copy(item);
			say(
				where === 'system'
					? wp.i18n.__('Copied to the clipboard.', 'siteorigin-panels')
					: where === 'tab'
						? wp.i18n.__(
								'Copied for this tab. Choose Paste on another page to use it.',
								'siteorigin-panels',
							)
						: wp.i18n.__(
								'Copied in this editor. Choose Paste to use it.',
								'siteorigin-panels',
							),
			);
		} catch (reason) {
			fail(clipboardLimit(reason) || failure(reason));
		}
	}
	function addExisting() {
		const content = source?.() || '';
		if (!content.trim()) {
			fail(wp.i18n.__('The WordPress editor is empty.', 'siteorigin-panels'));
			return;
		}
		open({ kind: 'existing', content });
	}

	function saveRow(index: number, row: Row, label: string) {
		const next = row === page.rows[index] ? page : rowEdit(page, index, row);
		apply(next, label, undefined, 'dialog');
	}
	function renderModal(state: Modal, timeline: History) {
		switch (state.kind) {
			case 'row': {
				const index = state.index;
				const existing = index === undefined ? undefined : page.rows[index];
				const commands = existing && rowCommands(existing, supports);
				return (
					<RowDialog
						audience={audience}
						savePreference={savePreference}
						row={existing}
						initialStyles={state.styles}
						close={close}
						duplicate={
							index !== undefined && commands?.duplicate
								? (row) =>
										apply(
											rowInsert(page, index + 1, cloneRow(row)),
											wp.i18n.__('Duplicate row', 'siteorigin-panels'),
										)
								: undefined
						}
						remove={
							index !== undefined && commands?.remove
								? () =>
										apply(
											rowDelete(page, index),
											wp.i18n.__('Delete row', 'siteorigin-panels'),
										)
								: undefined
						}
						apply={(row) => {
							if (index === undefined) {
								choose(row.columns[0]?.key);
								apply(
									rowInsert(page, state.at, row),
									wp.i18n.__('Add row', 'siteorigin-panels'),
									undefined,
									'dialog',
								);
							} else saveRow(index, row, wp.i18n.__('Edit row', 'siteorigin-panels'));
						}}
					/>
				);
			}
			case 'column':
				return (
					<ColumnDialog
						savePreference={savePreference}
						row={page.rows[state.where.row]}
						index={state.where.column}
						close={close}
						apply={(row) =>
							saveRow(
								state.where.row,
								row,
								wp.i18n.__('Style column', 'siteorigin-panels'),
							)
						}
					/>
				);
			case 'pick':
				return <WidgetLibrary close={close} pick={(name) => begin(state.to, name)} />;
			case 'widget':
				return (
					<WidgetDialog
						parents={[
							page.rows[state.to.row]?.fields.style,
							page.rows[state.to.row]?.columns[state.to.column]?.fields.style,
						]}
						validationHost={validationHost}
						savePreference={savePreference}
						key={state.widget.key}
						Nested={LayoutField}
						contentOnly={!supports.addWidget}
						widget={state.widget}
						create={state.create}
						adjacent={state.create ? undefined : adjacent(state.widget)}
						close={close}
						initialStyles={state.styles}
						back={state.create ? () => begin(state.to) : undefined}
						remove={
							!state.create && supports.deleteWidget
								? () =>
										apply(
											widgetDelete(page, state.to),
											wp.i18n.__('Delete widget', 'siteorigin-panels'),
										)
								: undefined
						}
						apply={(widget, requested, destination) => {
							const copy = destination === 'duplicate';
							const navigate = !requested && !copy && destination;
							let accepted;
							if (state.create) accepted = insertWidget(state.to, widget, true);
							else if (copy)
								accepted = apply(
									widgetInsert(
										page,
										{ ...state.to, position: state.to.position + 1 },
										cloneWidget(widget),
									),
									wp.i18n.__('Duplicate widget', 'siteorigin-panels'),
								);
							else
								accepted = apply(
									JSON.stringify(widget) === JSON.stringify(state.widget)
										? page
										: widgetEdit(page, state.to, widget),
									wp.i18n.__('Edit widget', 'siteorigin-panels'),
									undefined,
									navigate ? 'navigate' : 'dialog',
								);
							if (accepted && navigate) editWidget(navigate);
							if (requested && accepted && (copy || !(save && saveNow))) {
								if (validationHost?.save) void saveHost(validationHost.save);
								else
									say(
										wp.i18n.__(
											'Widget applied. Use WordPress to finish saving.',
											'siteorigin-panels',
										),
									);
							}
						}}
					/>
				);
			case 'move':
				return (
					<MoveDialog
						audience={audience}
						otherLayouts={otherLayouts}
						page={page}
						from={state.from}
						kind={state.piece}
						allowNewRow={supports.addRow}
						close={close}
						apply={(to) => {
							if (state.piece === 'row') {
								if (active?.row !== state.from.row)
									choose(page.rows[state.from.row].columns[0]?.key);
								apply(
									rowMove(page, state.from.row, to.row),
									wp.i18n.__('Move row', 'siteorigin-panels'),
								);
							} else if (state.piece === 'column') {
								choose(columnAt(page, state.from).key);
								apply(
									columnMove(page, state.from, to),
									wp.i18n.__('Move column', 'siteorigin-panels'),
								);
							} else {
								const target =
									to.row === page.rows.length
										? rowInsert(page, to.row, newRow())
										: page;
								choose(columnAt(target, to).key);
								apply(
									widgetMove(target, state.from, to),
									wp.i18n.__('Move widget', 'siteorigin-panels'),
								);
							}
						}}
					/>
				);
			case 'history':
				return (
					<HistoryDialog
						history={timeline}
						close={close}
						restore={(i) =>
							publish(
								restore(
									timeline,
									i,
									wp.i18n.__('Restore layout', 'siteorigin-panels'),
								),
								wp.i18n.__('Restored the selected layout.', 'siteorigin-panels'),
							)
						}
					/>
				);
			case 'library':
			case 'paste':
				return (
					<LayoutLibrary
						page={page}
						exportLayout={() => download(page, exportName?.())}
						paste={state.kind === 'paste'}
						close={close}
						defaultTarget={widgetDestination(page, active)}
						focused={state.to}
						allowNewRow={supports.addRow}
						receive={(item, side, point) => {
							if (item.kind === 'widget')
								insertWidget(
									point,
									cloneWidget(
										widgetAt(item.page, { row: 0, column: 0, position: 0 }),
									),
									false,
									true,
								);
							else if (item.kind === 'row')
								apply(
									rowInsert(page, point.row, cloneRow(item.page.rows[0])),
									wp.i18n.__('Paste row', 'siteorigin-panels'),
								);
							else if (item.kind === 'column') {
								const column = cloneColumn(item.page.rows[0].columns[0]);
								choose(column.key);
								apply(
									columnInsert(page, point, column),
									wp.i18n.__('Paste column', 'siteorigin-panels'),
								);
							} else
								apply(
									merge(page, item.page, side),
									wp.i18n.__('Import layout', 'siteorigin-panels'),
								);
						}}
					/>
				);
			case 'audience':
				return (
					<ConfirmAudience
						copy={state.clipboard && 'clipboard'}
						cancel={close}
						ok={state.action}
					/>
				);
			case 'delete':
				return (
					<Confirm
						warning
						title={sprintf(wp.i18n.__('Delete %s?', 'siteorigin-panels'), state.label)}
						ok={state.action}
						cancel={close}
						accept={wp.i18n.__('Delete', 'siteorigin-panels')}
					>
						<p>
							{wp.i18n.__(
								'Use Undo or History to restore the deleted content.',
								'siteorigin-panels',
							)}
						</p>
					</Confirm>
				);
			case 'existing':
				return (
					<ExistingContent
						content={state.content}
						accept={(page) =>
							apply(page, wp.i18n.__('Import existing content', 'siteorigin-panels'))
						}
						cancel={close}
					/>
				);
			case 'convert':
				return (
					<Confirm
						title={
							state.intent === 'block'
								? wp.i18n.__('Convert to a Layout block?', 'siteorigin-panels')
								: wp.i18n.__('Return to the classic editor?', 'siteorigin-panels')
						}
						ok={() => {
							convert?.(state.intent, write(page));
							plan(state.intent);
							close();
						}}
						cancel={close}
						accept={wp.i18n.__('Prepare conversion', 'siteorigin-panels')}
					>
						<p>
							{state.intent === 'block'
								? wp.i18n.__(
										'Your next page save will move this layout into the WordPress block editor. The original will be backed up.',
										'siteorigin-panels',
									)
								: wp.i18n.__(
										'Your next page save will replace the layout with a readable HTML copy. Dynamic features and some styles will no longer be editable.',
										'siteorigin-panels',
									)}
						</p>
						<DownloadBackup page={page} />
					</Confirm>
				);
			case 'core':
				return (
					<ConvertBlocks
						page={page}
						ok={(images) => {
							close();
							expand(false);
							toBlocks?.(page, images);
						}}
						cancel={close}
					/>
				);
		}
	}
	const actions: MenuAction[] = [
		{
			label: libraryLabel(),
			hidden: !supports.prebuilt,
			icon: 'grid',
			run: () => open({ kind: 'library' }),
		},
		{
			label: wp.i18n.__('Export layout', 'siteorigin-panels'),
			hidden: !layoutTab('import', wp.i18n.__('Import file', 'siteorigin-panels')),
			icon: 'download',
			run: () => file.check(download(page, exportName?.())),
			disabled: !page.rows.length,
		},
		{
			label: wp.i18n.__('Copy layout', 'siteorigin-panels'),
			icon: 'copy',
			run: () => requestCopy(),
			disabled: !page.rows.length,
		},
		{
			label: wp.i18n.__('Paste', 'siteorigin-panels'),
			hidden: !supports.addWidget && !supports.addRow && !supports.prebuilt,
			icon: 'paste',
			run: () => open({ kind: 'paste' }),
		},
	];
	if (convert && supports.revertToEditor && page.rows.length)
		actions.push(
			{
				label: wp.i18n.__('Convert to Layout block', 'siteorigin-panels'),
				icon: 'convert',
				run: () => open({ kind: 'convert', intent: 'block' }),
			},
			{
				label: wp.i18n.__('Return to classic editor', 'siteorigin-panels'),
				icon: 'left',
				run: () => open({ kind: 'convert', intent: 'classic' }),
			},
		);
	if (toBlocks && supports.revertToEditor)
		actions.push({
			label: wp.i18n.__('Convert to WordPress blocks', 'siteorigin-panels'),
			icon: 'convert',
			run: () => open({ kind: 'core' }),
			disabled: !count,
		});
	function tools(timeline: History, compact = false) {
		const addWidgetLabel = wp.i18n.__('Add widget', 'siteorigin-panels');
		const addRowLabel = wp.i18n.__('Add row', 'siteorigin-panels');
		const layoutsLabel = wp.i18n.__('Layouts', 'siteorigin-panels');
		const historyLabel = wp.i18n.__('History', 'siteorigin-panels');
		const liveLabel = wp.i18n.__('Live editor', 'siteorigin-panels');
		return (
			<div
				className="sop-toolbar so-builder-toolbar"
				role="group"
				aria-label={wp.i18n.__('Layout tools', 'siteorigin-panels')}
			>
				<div className="sop-actions sop-toolbar__insert">
					{supports.addWidget && (supports.addRow || !!addresses(page).length) && (
						<Button icon="add" onClick={() => begin()} label={addWidgetLabel}>
							<span>{addWidgetLabel}</span>
						</Button>
					)}
					{supports.addRow && (
						<Button icon="row" onClick={() => addRow()} label={addRowLabel}>
							<span>{addRowLabel}</span>
						</Button>
					)}
					{supports.prebuilt && (
						<Button
							icon="grid"
							label={layoutsLabel}
							className="sop-toolbar__layouts"
							onClick={() => open({ kind: 'library' })}
						>
							<span>{layoutsLabel}</span>
						</Button>
					)}
				</div>
				{compact && <output className="sop-dimensions">{dimensions}</output>}
				<div className="sop-actions sop-toolbar__edit">
					{supports.history && (
						<>
							<Tool
								icon="undo"
								data-so-history="undo"
								label={wp.i18n.__('Undo', 'siteorigin-panels')}
								disabled={timeline.cursor === 0}
								onClick={(event) => {
									historyFocus(event.currentTarget);
									step(-1);
								}}
							/>
							<Tool
								icon="redo"
								data-so-history="redo"
								label={wp.i18n.__('Redo', 'siteorigin-panels')}
								disabled={timeline.cursor === timeline.entries.length - 1}
								onClick={(event) => {
									historyFocus(event.currentTarget);
									step(1);
								}}
							/>
							<Tool
								icon="history"
								label={historyLabel}
								onClick={() => open({ kind: 'history' })}
							>
								<span>{historyLabel}</span>
							</Tool>
						</>
					)}
					{supports.liveEditor && !compact && (
						<Tool
							icon="preview"
							data-so-live=""
							label={liveLabel}
							onClick={openLive}
							disabled={!page.rows.length}
						>
							<span>{liveLabel}</span>
						</Tool>
					)}
					<Actions
						label={wp.i18n.__('More layout actions', 'siteorigin-panels')}
						actions={actions}
					/>
				</div>
			</div>
		);
	}
	const canvas = (
		<Canvas
			compactColumns={live || kind === 'classic'}
			previewWidth={previewWidth}
			hasOtherLayouts={!!otherLayouts}
			siblings={
				!live && otherLayouts
					? {
							list: otherLayouts,
							drop: (layout, to) => {
								const action = () => {
									close();
									try {
										if (layout.place(to, false)) return;
									} catch {
										// A target can change during the drag or while reviewing it.
									}
									fail(
										wp.i18n.__(
											'The layouts could not be updated together. Check both layouts and try again.',
											'siteorigin-panels',
										),
									);
								};
								if (layout.requiresReview(to)) open({ kind: 'audience', action });
								else action();
							},
						}
					: undefined
			}
			container={scope.grid}
			supports={supports}
			page={page}
			apply={apply}
			addRow={addRow}
			editRow={openRow}
			editColumn={(where) => open({ kind: 'column', where })}
			addWidget={begin}
			editWidget={editWidget}
			moveWidget={(from, to) => {
				if (!to) return open({ kind: 'move', piece: 'widget', from });
				const action = () =>
					apply(
						widgetMove(page, from, to),
						wp.i18n.__('Move widget', 'siteorigin-panels'),
					);
				if (changesAudience(page, 'widget', from, to, audience?.()))
					open({ kind: 'audience', action });
				else action();
			}}
			moveColumn={(from) =>
				open({ kind: 'move', piece: 'column', from: { ...from, position: 0 } })
			}
			moveRow={(row) =>
				open({ kind: 'move', piece: 'row', from: { row, column: 0, position: 0 } })
			}
			copy={requestCopy}
			paste={(to) => open({ kind: 'paste', to })}
			remove={(label, action) => open({ kind: 'delete', label, action })}
			active={active}
			choose={choose}
			toggleSelection={live ? undefined : toggleSelection}
			fromContent={source && supports.addRow && supports.addWidget ? addExisting : undefined}
			backToClassic={!live && !intent && supports.revertToEditor ? backToClassic : undefined}
		/>
	);

	const notifications = (
		<>
			{recovery}
			{file.notice}
			{hasHiddenWidgets && <HiddenWidgets locked={locked} />}
			{rejected && (
				<div className="so-panels-load-failed-notice">
					<Message
						error
						onClose={() => {
							reject(false);
							scope.emit('load_panels_data_recovered');
						}}
					>
						{wp.i18n.__(
							'This layout could not be read. Your existing layout has not changed.',
							'siteorigin-panels',
						)}
					</Message>
				</div>
			)}
			{error && (
				<Message error onClose={() => fail('')}>
					{error}
				</Message>
			)}
			{intent && (
				<Message>
					{intent === 'block'
						? wp.i18n.__(
								'Save this page to open it in the block editor.',
								'siteorigin-panels',
							)
						: wp.i18n.__('Save this page to switch to HTML.', 'siteorigin-panels')}{' '}
					<Button
						tone="plain"
						onClick={() => {
							convert?.('cancel', write(page));
							plan(null);
						}}
					>
						{wp.i18n.__('Cancel conversion', 'siteorigin-panels')}
					</Button>
				</Message>
			)}
			{/* The live region must exist before the first keyboard move. */}
			<div role="status" aria-atomic="true" className={info ? 'sop-feedback' : 'sop-sr-only'}>
				{info && <Icon name="check" size={14} />}
				{info}
			</div>
		</>
	);
	async function saveHost(store = save) {
		if (!store || liveLock.current) return;
		liveLock.current = true;
		if (kind === 'block' && store === save) {
			// A previous success does not confirm this request. A repeated
			// failure should also re-enter the alert region after a retry.
			say('');
			fail('');
		}
		busy(true);
		try {
			// Let WordPress finish propagating the newly applied attributes.
			await new Promise<void>((done) => requestAnimationFrame(() => done()));
			await store();
			fail('');
			if (kind === 'block' && store === save)
				say(wp.i18n.__('Changes saved.', 'siteorigin-panels'));
		} catch (reason) {
			say('');
			fail(failure(reason));
		} finally {
			busy(false);
			liveLock.current = false;
		}
	}
	return (
		<ExtensionContext.Provider value={scope}>
			<div
				ref={scope.root}
				className={'sop sop-builder sop-host--' + kind + (preview ? ' is-preview' : '')}
				data-so-editor={kind}
				onFocusCapture={rememberFocus}
				onKeyDownCapture={guardBackspace}
				onKeyDown={(event) => {
					if (
						modal ||
						kind === 'block' ||
						event.key.toLowerCase() !== 'z' ||
						!ownsShortcut(event, live) ||
						(event.target as Element).closest(
							'input,textarea,select,[contenteditable]:not([contenteditable="false"]),[role="textbox"],[role="combobox"]',
						)
					)
						return;
					event.preventDefault();
					event.stopPropagation();
					step(event.shiftKey ? 1 : -1);
				}}
			>
				{!live &&
					(preview && (page.rows.length || !edit) ? (
						<div className="sop-block-preview">
							{notifications}
							{page.rows.length ? (
								<Preview
									inline={kind === 'block'}
									editing={!!modal}
									supports={supports}
									page={page}
									edit={edit && supports.editWidget ? editWidget : undefined}
									device={device}
								/>
							) : (
								<p>
									{wp.i18n.__('No rows in this template.', 'siteorigin-panels')}
								</p>
							)}
							{edit && (
								<Button
									icon="edit"
									className="sop-preview-edit"
									onClick={() => {
										previewWidth.current = scope.root.current?.clientWidth ?? 0;
										edit();
									}}
								>
									{wp.i18n.__('Edit layout', 'siteorigin-panels')}
								</Button>
							)}
						</div>
					) : (
						<div className="sop-board" data-so-menu="builder">
							<MenuProvider page={page} apply={apply} supports={supports}>
								{tools(history)}
								{notifications}
								{canvas}
							</MenuProvider>
						</div>
					))}
				{live && (
					<Dialog
						type="builder"
						size="fullscreen"
						title={wp.i18n.__('Live editor', 'siteorigin-panels')}
						close={() => expand(false)}
					>
						<div className={'sop-live' + (collapsed ? ' sop-live--full' : '')}>
							<header className="sop-dialog__bar">
								<div className="sop-actions">
									<Tool
										icon="columns"
										label={wp.i18n.__(
											'Toggle editing panel',
											'siteorigin-panels',
										)}
										aria-pressed={!collapsed}
										onClick={() => collapse(!collapsed)}
									/>
									<Devices device={device} set={setDevice} />
									<Tool
										icon="fit"
										label={wp.i18n.__(
											'Fit preview to window',
											'siteorigin-panels',
										)}
										aria-pressed={fit}
										onClick={() => fitFrame(!fit)}
									/>
									{collapsed && (
										<output className="sop-dimensions">{dimensions}</output>
									)}
								</div>
								<div className="sop-actions sop-main-actions">
									<Button onClick={() => expand(false)}>
										{wp.i18n.__('Close', 'siteorigin-panels')}
									</Button>
									{save && (
										<Button
											icon="save"
											tone="primary"
											disabled={saving}
											onClick={() => void saveHost()}
										>
											{saving
												? wp.i18n.__('Saving…', 'siteorigin-panels')
												: wp.i18n.__('Save changes', 'siteorigin-panels')}
										</Button>
									)}
								</div>
							</header>
							{!collapsed && (
								<aside
									className="sop-live-editor sop-builder"
									data-so-menu="builder"
								>
									<MenuProvider page={page} apply={apply} supports={supports}>
										{tools(history, true)}
										{notifications}
										{canvas}
									</MenuProvider>
								</aside>
							)}
							<div className="sop-live-preview">
								{collapsed && notifications}
								<Preview
									supports={supports}
									page={page}
									device={device}
									fit={fit}
									measured={measure}
									dismiss={() => expand(false)}
									live
									postLayout={kind === 'classic' || postLayout?.()}
									editing={!!modal}
									edit={editWidget}
								/>
							</div>
						</div>
						{/* WordPress opens nested dialogs inside the parent modal context.
					    Sibling modals dismiss each other. */}
						{modal && renderModal(modal, history)}
					</Dialog>
				)}
				{!live && modal && renderModal(modal, history)}
			</div>
		</ExtensionContext.Provider>
	);
}

function ConvertBlocks({
	page,
	ok,
	cancel,
}: {
	page: Page;
	ok: (images?: Attachments) => void;
	cancel: () => void;
}) {
	const ids = useMemo(() => attachmentIds(page), [page]);
	const [found, ready] = useState<{ ids: number[]; images: Attachments }>();
	useEffect(() => {
		if (!ids.length) return;
		const controller = new AbortController();
		const timeout = window.setTimeout(() => {
			// A custom API middleware may not observe an abort signal.
			controller.abort();
			ready({ ids, images: new Map() });
		}, 6000);
		loadAttachments(ids, controller.signal).then((images) => {
			window.clearTimeout(timeout);
			if (!controller.signal.aborted) ready({ ids, images });
		});
		return () => {
			window.clearTimeout(timeout);
			controller.abort();
		};
	}, [ids]);
	const images = found?.ids === ids ? found.images : undefined;
	const waiting = ids.length > 0 && !images;
	return (
		<Confirm
			title={wp.i18n.__('Convert to WordPress blocks?', 'siteorigin-panels')}
			ok={() => ok(images)}
			cancel={cancel}
			disabled={waiting}
			accept={wp.i18n.__('Convert to blocks', 'siteorigin-panels')}
		>
			<p>
				{wp.i18n.__(
					'Convert rows to Columns and use native blocks where possible. Complex widgets may stay in SiteOrigin blocks. Some styles may change. Review the result and use Undo to return.',
					'siteorigin-panels',
				)}
			</p>
			{waiting && (
				<Busy>
					{wp.i18n.__('Checking image sizes in the Media Library…', 'siteorigin-panels')}
				</Busy>
			)}
			{images && images.size < ids.length && (
				<Message>
					{wp.i18n.__(
						'Some images could not be found in the Media Library. Their widgets will stay in SiteOrigin blocks.',
						'siteorigin-panels',
					)}
				</Message>
			)}
			<DownloadBackup page={page} />
		</Confirm>
	);
}
