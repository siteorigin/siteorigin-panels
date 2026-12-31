import { accountId, config, endpoint } from './config.ts';
import { editorLocale } from './locale.ts';
import { readStored, recoveryLayout, write, type Layout } from './layout.ts';
import type { LayoutOrder } from './collections.ts';
import { postLockDialog } from './session.ts';
import type { Commands } from './builder.tsx';
import { Recovery, type Receipt, type Copy, type RecoveryView } from './recovery.ts';
import { downloadSource } from './transfer.ts';
import { staysOpen } from './unsaved.ts';
import { Button, Confirm, Icon, Message } from './ui.tsx';

const { useEffect, useRef, useState } = wp.element;
const { sprintf } = wp.i18n;

function tokenField(container: HTMLElement, token: string) {
	let input = container.querySelector<HTMLInputElement>(
		':scope > input[name="so_panels_autosave_token"]',
	);
	if (!token) {
		input?.remove();
		return;
	}
	if (!input) {
		input = document.createElement('input');
		input.type = 'hidden';
		input.name = 'so_panels_autosave_token';
		container.append(input);
	}
	input.value = token;
}

/** Do not install recovery in an embedded layout, on block editors, or on
 * the theme home page. Those surfaces have separate save lifecycles. */
export function useRecovery(
	container: HTMLElement,
	enabled: boolean,
	original: unknown,
	paused: boolean,
	taken: boolean,
) {
	const [view, update] = useState<RecoveryView>({ kind: 'idle' });
	const [late, offer] = useState(false);
	const latest = useRef<Layout | undefined>(undefined);
	const order = useRef<LayoutOrder | undefined>(undefined);
	const session = useRef<Recovery | null>(null);
	useEffect(() => {
		const form = container.closest('form');
		const { postId, documentVersion: base } = config;
		if (!enabled || !form || !postId || !base) return;
		const editorUser = accountId() || undefined;
		const query = '?postId=' + postId + (editorUser ? '&editorUser=' + editorUser : '');
		let request: AbortController | undefined;
		async function send<T extends Receipt | null>(
			method: 'GET' | 'DELETE' | 'POST',
			data?: object,
		): Promise<T> {
			const controller = new AbortController();
			request = controller;
			const timeout = window.setTimeout(() => controller.abort(), 20000);
			try {
				const result = await wp.apiFetch<{ draft: T }>({
					path: endpoint + 'autosave' + (method === 'GET' ? query : ''),
					method,
					data: data ? { postId, editorUser, ...data } : undefined,
					signal: controller.signal,
				});
				if (
					result?.draft !== null &&
					(!result?.draft?.token || !Number.isFinite(result.draft.modified))
				)
					throw Error('Invalid recovery response');
				return result.draft;
			} finally {
				window.clearTimeout(timeout);
				request = undefined;
			}
		}
		const saved = readStored(original, container.dataset.soOrder);
		order.current = saved.order;
		const worker = new Recovery(
			{
				load: () => send<Copy | null>('GET'),
				save: async (panelsData, token) => {
					const receipt = await send<Receipt>('POST', { base, panelsData, token });
					if (!receipt) throw Error('Missing recovery token');
					return receipt;
				},
				remove: async (token) => {
					await send<null>('DELETE', { token });
				},
				update,
				setToken: (token) => tokenField(container, token),
			},
			write(saved),
		);
		session.current = worker;
		void worker.load();
		function stop() {
			worker.stop();
			request?.abort();
		}
		let outgoing: SubmitEvent | undefined;
		const resume = () => {
			outgoing = undefined;
			worker.pause(false, 'submission');
		};
		const submit = (event: SubmitEvent) => {
			if (event.defaultPrevented || staysOpen(form, event)) return;
			outgoing = event;
			worker.pause(true, 'submission');
			// A microtask can run before a later document or window listener
			// gets the chance to cancel a real click on Save Draft.
			window.setTimeout(() => {
				if (outgoing === event && event.defaultPrevented) resume();
			}, 0);
		};
		const leave = (event: PageTransitionEvent) => {
			if (!event.persisted) stop();
		};
		form.addEventListener('submit', submit);
		window.addEventListener('pagehide', leave);
		window.addEventListener('pageshow', resume);
		return () => {
			stop();
			form.removeEventListener('submit', submit);
			window.removeEventListener('pagehide', leave);
			window.removeEventListener('pageshow', resume);
			tokenField(container, '');
			session.current = null;
		};
	}, []);
	useEffect(() => session.current?.pause(paused), [paused]);
	useEffect(() => {
		if (!taken) offer(false);
		else if (session.current?.expedite()) offer(true);
	}, [taken]);
	return {
		view,
		late,
		source: () => latest.current,
		order: order.current,
		change: (value: Layout) => {
			const worker = session.current;
			if (!worker) return;
			latest.current = value;
			worker.change(value);
			if ((taken || postLockDialog(container)) && worker.expedite()) offer(true);
		},
		use: (copy: Copy, restore: Commands['restore']) =>
			session.current?.accept(copy, (data) => restore(data, copy.order)),
		discard: (copy: Copy) => session.current?.discard(copy),
		retry: () => session.current?.load(),
	};
}

function downloadCopy(copy: Copy) {
	let data = copy.panelsData;
	try {
		data = recoveryLayout(data, copy.order);
	} catch {
		// An unreadable recovery point is still worth retaining verbatim.
	}
	downloadSource(JSON.stringify(data, null, 2), 'siteorigin-recovery');
}

function when(seconds: number) {
	const date = new Date(seconds * 1000);
	try {
		return date.toLocaleString(editorLocale(), {
			dateStyle: 'medium',
			timeStyle: 'short',
		});
	} catch {
		// A custom language slug may not be an Intl locale identifier.
		return date.toLocaleString();
	}
}

type NoticeProps = {
	worker: ReturnType<typeof useRecovery>;
	starting?: boolean;
	restore: (copy: Copy) => void;
};

export function RecoveryNotice({ worker, starting, restore }: NoticeProps) {
	const { view } = worker;
	const [confirm, ask] = useState<'restore' | 'discard' | null>(null);
	const [visible, show] = useState(true);
	useEffect(() => {
		show(true);
		if (view.kind !== 'saved') return;
		const timer = window.setTimeout(() => show(false), 3500);
		return () => window.clearTimeout(timer);
	}, [view]);
	if (view.kind === 'idle') return null;
	if (view.kind === 'saved')
		return visible ? (
			<div className="sop-feedback sop-recovery-status" role="status">
				<Icon name="check" size={14} />
				{sprintf(
					wp.i18n.__('Recovery copy saved at %s', 'siteorigin-panels'),
					when(view.modified),
				)}
			</div>
		) : null;
	if (view.kind === 'error')
		return (
			<Message error>
				{view.conflict
					? wp.i18n.__(
							'The page or its recovery copy changed elsewhere. Download your layout before reloading this page.',
							'siteorigin-panels',
						)
					: wp.i18n.__(
							'Page Builder could not save a recovery copy. Save this page to keep your work.',
							'siteorigin-panels',
						)}{' '}
				<Button tone="plain" onClick={worker.retry}>
					{wp.i18n.__('Check again', 'siteorigin-panels')}
				</Button>
			</Message>
		);
	const { copy, edited, deleting, failed } = view;
	const warning = copy.stale || edited || starting;
	return (
		<div className="sop-recovery" aria-busy={deleting}>
			<Message error={failed}>
				<strong>
					{sprintf(
						wp.i18n.__('An unsaved layout is available from %s.', 'siteorigin-panels'),
						when(copy.modified),
					)}
				</strong>
				{copy.stale && (
					<> {wp.i18n.__('This page has changed since then.', 'siteorigin-panels')}</>
				)}
				{edited && (
					<>
						{' '}
						{wp.i18n.__(
							'Recovery is paused until you restore or discard this copy.',
							'siteorigin-panels',
						)}
					</>
				)}
				{failed && (
					<>
						{' '}
						{wp.i18n.__(
							'The copy could not be discarded. Please try again.',
							'siteorigin-panels',
						)}
					</>
				)}
				<div className="sop-actions">
					<Button
						tone="primary"
						disabled={deleting}
						onClick={() => (warning ? ask('restore') : restore(copy))}
					>
						{wp.i18n.__('Restore layout', 'siteorigin-panels')}
					</Button>
					<Button disabled={deleting} onClick={() => downloadCopy(copy)}>
						{wp.i18n.__('Download copy', 'siteorigin-panels')}
					</Button>
					<Button tone="plain" disabled={deleting} onClick={() => ask('discard')}>
						{wp.i18n.__('Discard copy', 'siteorigin-panels')}
					</Button>
				</div>
			</Message>
			{confirm === 'restore' && (
				<Confirm
					title={wp.i18n.__('Replace the current layout?', 'siteorigin-panels')}
					accept={wp.i18n.__('Restore layout', 'siteorigin-panels')}
					warning
					ok={() => {
						ask(null);
						restore(copy);
					}}
					cancel={() => ask(null)}
				>
					{copy.stale
						? wp.i18n.__(
								'The page changed after this copy was saved. Restoring it replaces the layout in the editor and may undo newer edits.',
								'siteorigin-panels',
							)
						: wp.i18n.__(
								'Restoring this copy replaces the content currently in the editor.',
								'siteorigin-panels',
							)}{' '}
					{wp.i18n.__('Review the result before saving the page.', 'siteorigin-panels')}
				</Confirm>
			)}
			{confirm === 'discard' && (
				<Confirm
					title={wp.i18n.__('Discard the recovery copy?', 'siteorigin-panels')}
					accept={wp.i18n.__('Discard copy', 'siteorigin-panels')}
					warning
					ok={() => {
						ask(null);
						void worker.discard(copy);
					}}
					cancel={() => ask(null)}
				>
					{wp.i18n.__(
						'This permanently deletes the recovery copy. The content in the editor stays as it is.',
						'siteorigin-panels',
					)}
				</Confirm>
			)}
		</div>
	);
}
