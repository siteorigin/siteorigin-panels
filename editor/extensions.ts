import type { Commands } from './builder.tsx';
import { eventHub, type EventHub } from './events.ts';
import { reportExtensionError as report } from './hooks.ts';
import {
	decode,
	detached,
	record,
	type Data,
	type Page,
	type Side,
	type Target,
} from './layout.ts';
import { concatPanelsData, isValidLayoutPosition, layoutPosition } from './legacy-model.ts';
import { permissions, supportsFeature, type Feature, type Supports } from './supports.ts';

export const subscriptions = () => eventHub(report);
export const hub = subscriptions();

export type Controller = EventHub & {
	config?: { builderType?: string };
	el?: HTMLElement;
	$el?: unknown;
	getData: () => unknown;
	setData: (layout: unknown, position?: Side) => void;
};

export function builderModel(
	events: EventHub,
	getData: () => unknown,
	setData: (value: unknown, position?: Side) => void,
	locked = false,
	paneValue?: unknown,
) {
	// Earlier pane serializers read the model even when an unrelated control
	// was edited. Return the original object on a failed initial load, never
	// an empty replacement, partially mounted rows or a mutable reference.
	let original: unknown;
	if (locked && paneValue !== undefined) {
		try {
			original = decode(paneValue, 1);
		} catch {
			// There is no model value for an unreadable field. Keep its bytes.
		}
	}
	let failed = locked;
	const recover = () => {
		failed = locked;
	};
	events.on('load_panels_data_failed', () => {
		failed = true;
		events.off('change:data load_panels_data_recovered', recover);
		events.once('change:data load_panels_data_recovered', recover);
	});
	const snapshot = () => {
		if (!failed) return getData();
		return original && typeof original === 'object' ? detached(original) : null;
	};
	return {
		...events,
		get loadFailed() {
			return failed;
		},
		get trustedData() {
			return !failed || original !== undefined;
		},
		getPanelsData: snapshot,
		loadPanelsData: setData,
		concatPanelsData,
		isValidLayoutPosition,
		layoutPosition,
		get: (key: string) =>
			key === 'data' ? snapshot() : key === 'loadFailed' ? failed : undefined,
		set(key: string | Data, value?: unknown) {
			if (key === 'data') setData(value);
			else if (record(key) && Object.prototype.hasOwnProperty.call(key, 'data'))
				setData(key.data);
			return this;
		},
		toJSON: () => ({ data: snapshot() }),
		refreshPanelsData: (args?: unknown) =>
			failed ? events : events.trigger('refresh_panels_data', snapshot(), args),
	};
}

export function editorView(
	clientId: string,
	api: React.MutableRefObject<Commands | null>,
	controls: Supports = permissions(),
	builderType = 'standalone',
) {
	const events = subscriptions();
	const getData = () => api.current?.getData();
	const setData = (value: unknown, position?: Side) => api.current?.setData(value, position);
	return {
		...events,
		clientId,
		supports: (feature: Feature) => supportsFeature(controls, feature),
		config: { supports: controls, builderType },
		getData,
		setData,
		model: builderModel(events, getData, setData),
		$: (target: unknown) => window.jQuery?.(target),
		displayAddRowDialog: () => api.current?.addRow(),
		displayAddWidgetDialog: () => api.current?.addWidget(),
		displayAddPrebuiltDialog: () => api.current?.showLibrary(),
		displayLiveEditor: () => api.current?.openLive(),
		displayHistoryDialog: () => api.current?.showHistory(),
		undo: () => api.current?.undo(),
		redo: () => api.current?.redo(),
		contentPreview: '',
		layoutPreview: '',
	};
}

const action = (name: string) =>
	'siteorigin.panels.' + name.replace(/_([a-z])/g, (_, letter: string) => letter.toUpperCase());

export function extensionScope(owner: Controller) {
	function emit(name: string, ...args: unknown[]) {
		owner.trigger(name, ...args);
		hub.trigger(name, ...args, owner);
		try {
			wp.hooks?.doAction(action(name), ...args, owner);
		} catch (error) {
			report(error, name);
		}
	}
	function interested(name: string) {
		return (
			owner.hasListeners(name) ||
			hub.hasListeners(name) ||
			!!wp.hooks?.hasAction?.(action(name))
		);
	}
	function documentEvent(name: string, ...args: unknown[]) {
		try {
			window.jQuery?.(document).trigger(name, args);
		} catch (reason) {
			report(reason, name);
		}
	}
	return {
		owner,
		emit,
		interested,
		documentEvent,
		loading: false,
		grid: { current: null as HTMLDivElement | null },
		root: { current: null as HTMLDivElement | null },
		inserted: new Set<string>(),
		resolve: null as ((key: string) => { page: Page; address: Target } | undefined) | null,
		update: null as ((key: string, changes: Data) => void) | null,
	};
}
export type Scope = ReturnType<typeof extensionScope>;
export const ExtensionContext = wp.element.createContext<Scope | null>(null);

export function extensionModel(data: Data | (() => Data), save?: (changes: Data) => void) {
	const source = typeof data === 'function' ? data : () => data;
	return {
		get attributes() {
			return detached(source());
		},
		get: (key: string) => detached(source()[key]),
		has: (key: string) => Object.prototype.hasOwnProperty.call(source(), key),
		toJSON: () => detached(source()),
		set(key: string | Data, value?: unknown) {
			const changes = typeof key === 'string' ? { [key]: value } : key;
			if (record(changes) && save) save(detached(changes));
			return this;
		},
	};
}

export class DialogView {
	readonly $el;
	readonly events = subscriptions();
	readonly on = this.events.on;
	readonly once = this.events.once;
	readonly off = this.events.off;
	readonly trigger = this.events.trigger;
	constructor(
		readonly el: HTMLElement,
		readonly builder: Controller,
		readonly title: string,
		readonly closeDialog: () => void,
	) {
		this.$el = window.jQuery?.(el);
	}
	$(selector: string) {
		return window.jQuery?.(this.el)?.find(selector);
	}
}

// Earlier integrations identify an open dialog with instanceof checks. The
// adapter exposes the actual mounted element, never a second copy of a form.
export const dialog = {
	widgets: class extends DialogView {},
	widget: class extends DialogView {},
	row: class extends DialogView {},
	cell: class extends DialogView {},
	prebuilt: class extends DialogView {},
	history: class extends DialogView {},
	builder: class extends DialogView {},
	confirm: class extends DialogView {},
	move: class extends DialogView {},
};
export type DialogKind = keyof typeof dialog;

export function useDialogEvents(
	type: DialogKind,
	title: string,
	close: () => void,
	current?: React.RefObject<DialogView | null>,
) {
	const scope = wp.element.useContext(ExtensionContext);
	const element = wp.element.useRef<HTMLDivElement>(null);
	const latest = wp.element.useRef(close);
	latest.current = close;
	wp.element.useLayoutEffect(() => {
		const body = element.current;
		if (!body || !scope) return;
		const frame = body.closest<HTMLElement>('.sop-modal') || body;
		let active = true;
		const view = new dialog[type](frame, scope.owner, title, () => {
			if (active) latest.current();
		});
		if (current) current.current = view;
		scope.emit('add_dialog', view);
		scope.documentEvent('add_dialog', view, scope.owner);
		view.trigger('open_dialog');
		view.trigger('open_dialog_complete');
		scope.emit('open_dialog', view);
		scope.documentEvent('open_dialog', view);
		return () => {
			active = false;
			if (current?.current === view) current.current = null;
			view.trigger('close_dialog');
			view.trigger('close_dialog_complete');
			scope.emit('close_dialog', view);
			view.off();
		};
	}, [scope, type, current]);
	return element;
}
