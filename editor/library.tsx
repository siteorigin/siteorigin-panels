import { failure, label, layoutTab, post } from './config.ts';
import { AudienceContext, usePostId } from './context.ts';
import { copySource } from './exchange.ts';
import { editorLocale } from './locale.ts';
import { Catalog, localView } from './catalog.tsx';
import { useLibraryFocus } from './library-focus.ts';
import { current, type History } from './history.ts';
import {
	decode,
	detached,
	hasLayoutSettings,
	portable,
	record,
	targets,
	widgetAt,
	write,
	type Layout,
	type Page,
	type Side,
	type Target,
} from './layout.ts';
import { Placement } from './placement.tsx';
import { useDownloadNotice } from './layout-download.tsx';
import { Preview } from './preview.tsx';
import { clipboardLimit, copied, discardCopied, previousCopy } from './clipboard.ts';
import { MAX_BYTES, pasteDestination, unpack, type Transfer } from './transfer.ts';
import {
	Busy,
	Button,
	Dialog,
	ExtensionGuard,
	ExtensionNotice,
	Icon,
	Message,
	Switch,
} from './ui.tsx';
import { editorFilter } from './hooks.ts';

const { sprintf } = wp.i18n;
const { useEffect, useLayoutEffect, useState, useRef } = wp.element;

function incomplete() {
	return wp.i18n.__(
		'This is not a complete Page Builder layout. Check the file or clipboard contents. Your layout is unchanged.',
		'siteorigin-panels',
	);
}

/** Check the local file before sending anything to WordPress. Pass the
 * original text so PHP can read the order of numbered cells and widgets
 * before JavaScript sorts them. Clipboard fragments stay local. */
async function reviewFile(file: File, postId: number, signal: AbortSignal) {
	let source = await file.text();
	if (signal.aborted) return;
	try {
		const data = decode(source);
		if (!record(data)) throw Error();
		const item = unpack(data);
		if (item.kind !== 'layout') return data;
		if (!item.page.rows.length) throw Error();
		// A layout copied from the clipboard includes a versioned envelope.
		if (!('grids' in data)) source = JSON.stringify(write(item.page));
	} catch {
		throw Error(incomplete());
	}
	const result = await post<{ panelsData: Layout }>('library/import', { postId, source }, signal);
	return result.panelsData;
}

function LibraryActions({ page, pick }: { page: Page; pick: (value: unknown) => void }) {
	// A provider can finish loading after the author switches tabs or
	// starts reviewing a different import. Only the visible picker owns it.
	const active = useRef(false);
	useLayoutEffect(() => {
		active.current = true;
		return () => {
			active.current = false;
		};
	}, []);
	const audience = wp.element.useContext(AudienceContext);
	const custom = editorFilter<React.ReactNode>('libraryActions', null, {
		layout: detached(portable(page)),
		losesInheritedVisibility: copySource(page, undefined, audience).losesInheritedVisibility,
		onImport: (value: unknown) => {
			if (active.current) pick(value);
		},
	});
	if (!custom.ok) return <ExtensionNotice />;
	return <ExtensionGuard name="libraryActions">{custom.value}</ExtensionGuard>;
}

function summary(page: Page) {
	const rows = page.rows.length;
	const widgets = targets(page).length;
	return (
		sprintf(wp.i18n._n('%d row', '%d rows', rows, 'siteorigin-panels'), rows) +
		' · ' +
		sprintf(wp.i18n._n('%d widget', '%d widgets', widgets, 'siteorigin-panels'), widgets)
	);
}

type LibraryInput = {
	page: Page;
	exportLayout: () => number;
	close: () => void;
	receive: (item: Transfer, side: Side, to: Target) => void;
	defaultTarget: Target;
	focused?: Target;
	allowNewRow: boolean;
	paste?: boolean;
};
type Section = 'layouts' | 'file' | 'clipboard';
let reviewNumber = 0;

export function LayoutLibrary({
	page,
	exportLayout,
	close,
	receive,
	paste,
	defaultTarget,
	focused,
	allowNewRow,
}: LibraryInput) {
	const postId = usePostId();
	const [view, changeView] = useState(localView);
	const focus = useLibraryFocus();
	const [summaryId] = useState(() => 'sop-layout-review-' + ++reviewNumber);
	const fileLabel = layoutTab('import', wp.i18n.__('Import file', 'siteorigin-panels'));
	const occupied = page.rows.length > 0 || hasLayoutSettings(page);
	const [section, setSection] = useState<Section>(paste ? 'clipboard' : 'layouts');
	const [selected, choose] = useState<Transfer | null>(null);
	const [target, destination] = useState(defaultTarget);
	const [side, position] = useState<Side>(occupied ? 'after' : 'replace');
	const [text, change] = useState('');
	const [saved, savedCopy] = useState('');
	const [old, oldCopy] = useState('');
	useEffect(() => {
		if (section === 'clipboard') {
			savedCopy(copied());
			oldCopy(previousCopy());
		}
	}, [section]);

	const [error, fail] = useState('');
	const [pending, busy] = useState(false);
	const [highlight, light] = useState(false);
	const [confirmed, confirm] = useState(false);
	const pendingLoad = useRef<AbortController | null>(null);
	const file = useRef<HTMLInputElement>(null);
	const exported = useDownloadNotice();
	useEffect(() => () => pendingLoad.current?.abort(), []);
	function pick(value: unknown) {
		confirm(false);
		try {
			const item = unpack(detached(value));
			if (!item.page.rows.length) throw Error();
			const point = pasteDestination(page, item.kind, defaultTarget, focused);
			if (item.kind === 'widget' && point.row === page.rows.length && !allowNewRow) {
				choose(null);
				fail(
					wp.i18n.__(
						'This change is restricted by the layout template.',
						'siteorigin-panels',
					),
				);
				return;
			}
			destination(point);
			choose(item);
			fail('');
		} catch (reason) {
			choose(null);
			fail(clipboardLimit(reason) || incomplete());
		}
	}
	function clear() {
		pendingLoad.current?.abort();
		busy(false);
		choose(null);
		fail('');
		confirm(false);
		light(false);
	}
	async function load(task: (signal: AbortSignal) => Promise<unknown>) {
		pendingLoad.current?.abort();
		const controller = new AbortController();
		pendingLoad.current = controller;
		const { signal } = controller;
		busy(true);
		fail('');
		try {
			const value = await task(signal);
			if (!signal.aborted) pick(value);
		} catch (reason) {
			if (!signal.aborted) fail(failure(reason));
		} finally {
			if (!signal.aborted) {
				pendingLoad.current = null;
				busy(false);
			}
		}
	}
	async function loadFile(value?: File) {
		if (!value) return;
		if (value.size > MAX_BYTES) {
			fail(wp.i18n.__('Choose a JSON file up to 16 MiB.', 'siteorigin-panels'));
			return;
		}
		await load((signal) => reviewFile(value, postId, signal));
	}
	const replace = side === 'replace' && occupied && selected?.kind === 'layout';
	return (
		<Dialog
			type="prebuilt"
			title={
				paste
					? wp.i18n.__('Paste', 'siteorigin-panels')
					: wp.i18n.__('Layouts', 'siteorigin-panels')
			}
			close={close}
			size="large"
			classname="sop-modal--library"
			aside={
				fileLabel && (
					<Button
						icon="download"
						tone="plain"
						disabled={!page.rows.length}
						onClick={() => exported.check(exportLayout())}
					>
						{wp.i18n.__('Export layout', 'siteorigin-panels')}
					</Button>
				)
			}
			actions={
				<>
					<Button tone="plain" onClick={close}>
						{wp.i18n.__('Cancel', 'siteorigin-panels')}
					</Button>
					{selected && (
						<Button
							tone="primary"
							icon="check"
							disabled={replace && !confirmed}
							onClick={() => receive(selected, side, target)}
						>
							{replace
								? wp.i18n.__('Replace layout', 'siteorigin-panels')
								: wp.i18n.__('Insert', 'siteorigin-panels')}
						</Button>
					)}
				</>
			}
		>
			<div className="sop-tabbar">
				<Switch<Section>
					label={wp.i18n.__('Layout source', 'siteorigin-panels')}
					choices={[
						{
							id: 'layouts',
							label: wp.i18n.__('Library', 'siteorigin-panels'),
							icon: 'grid',
						},
						...(fileLabel
							? ([{ id: 'file', label: fileLabel, icon: 'upload' }] as const)
							: []),
						{
							id: 'clipboard',
							label: wp.i18n.__('Clipboard', 'siteorigin-panels'),
							icon: 'paste',
						},
					]}
					value={section}
					onChange={(next) => {
						clear();
						setSection(next);
					}}
				/>
			</div>
			<div className="sop-inset sop-stack" {...focus.body}>
				{exported.notice}
				{error && (
					<Message error onClose={() => fail('')}>
						{error}
					</Message>
				)}
				{pending ? (
					<Busy />
				) : selected ? (
					<>
						<div className="sop-section-head">
							<Button
								icon="left"
								tone="plain"
								aria-describedby={summaryId}
								data-so-browse="return"
								onClick={clear}
							>
								{wp.i18n.__('Choose another', 'siteorigin-panels')}
							</Button>
							<strong id={summaryId}>
								{selected.kind === 'widget'
									? label(
											widgetAt(selected.page, {
												row: 0,
												column: 0,
												position: 0,
											}).info.class,
										)
									: selected.kind === 'column'
										? sprintf(
												wp.i18n._n(
													'Column with %d widget',
													'Column with %d widgets',
													targets(selected.page).length,
													'siteorigin-panels',
												),
												targets(selected.page).length,
											)
										: summary(selected.page)}
							</strong>
						</div>
						{selected.kind !== 'layout' && !!page.rows.length && (
							<div className="sop-fields">
								<Placement
									kind={selected.kind}
									page={page}
									allowNewRow={allowNewRow}
									selected={target}
									choose={destination}
								/>
							</div>
						)}
						{selected.kind === 'layout' && occupied && (
							<Switch
								label={wp.i18n.__('Insertion position', 'siteorigin-panels')}
								value={side}
								onChange={(next) => {
									position(next);
									confirm(false);
								}}
								choices={[
									{
										id: 'before',
										label: wp.i18n.__('Insert before', 'siteorigin-panels'),
									},
									{
										id: 'after',
										label: wp.i18n.__('Insert after', 'siteorigin-panels'),
									},
									{
										id: 'replace',
										label: wp.i18n.__('Replace', 'siteorigin-panels'),
									},
								]}
							/>
						)}
						{selected.kind === 'layout' &&
							side !== 'replace' &&
							hasLayoutSettings(selected.page) && (
								<Message>
									{wp.i18n.__(
										'Inserting rows keeps the current layout settings. Choose Replace to use the imported layout settings.',
										'siteorigin-panels',
									)}
								</Message>
							)}
						{replace && (
							<label className="sop-check">
								<input
									type="checkbox"
									checked={confirmed}
									onChange={(e) => confirm(e.target.checked)}
								/>
								{wp.i18n.__(
									'Replace the current layout, including all rows and widgets.',
									'siteorigin-panels',
								)}
							</label>
						)}
						<Preview page={selected.page} />
					</>
				) : section === 'layouts' ? (
					<>
						<LibraryActions page={page} pick={pick} />
						<Catalog
							view={view}
							change={changeView}
							load={load}
							pick={pick}
							restore={focus.restore}
						/>
					</>
				) : section === 'file' ? (
					<div
						className={'sop-drop' + (highlight ? ' sop-drop--active' : '')}
						onDragEnter={(e) => {
							e.preventDefault();
							light(true);
						}}
						onDragOver={(e) => {
							e.preventDefault();
							e.stopPropagation();
						}}
						onDragLeave={() => light(false)}
						onDrop={(event) => {
							event.preventDefault();
							event.stopPropagation();
							light(false);
							loadFile(event.dataTransfer.files[0]);
						}}
					>
						<Icon name="upload" size={30} />
						<h2 className="sop-heading">
							{wp.i18n.__('Drop a Page Builder JSON file here', 'siteorigin-panels')}
						</h2>
						<Button data-so-choice="file" onClick={() => file.current?.click()}>
							{wp.i18n.__('Choose file', 'siteorigin-panels')}
						</Button>
						<input
							type="file"
							ref={file}
							accept=".json,application/json"
							hidden
							onChange={(event) => {
								loadFile(event.target.files?.[0]);
								event.target.value = '';
							}}
						/>
					</div>
				) : (
					<>
						<div className="sop-actions">
							{saved && (
								<>
									<Button
										icon="paste"
										data-so-choice="saved"
										onClick={() => pick(saved)}
									>
										{wp.i18n.__(
											'Use the last item copied in this editor',
											'siteorigin-panels',
										)}
									</Button>
									<Button
										tone="plain"
										data-so-browse="forget"
										onClick={() => {
											discardCopied();
											savedCopy('');
										}}
									>
										{wp.i18n.__('Clear saved copy', 'siteorigin-panels')}
									</Button>
								</>
							)}
							{old && old !== saved && (
								<Button
									icon="history"
									data-so-choice="legacy"
									onClick={() => pick(old)}
								>
									{wp.i18n.__(
										'Review the Page Builder 2 clipboard',
										'siteorigin-panels',
									)}
								</Button>
							)}
							{typeof navigator.clipboard?.readText === 'function' && (
								<Button
									icon="paste"
									data-so-choice="device"
									onClick={() =>
										load(async () => {
											try {
												return await navigator.clipboard.readText();
											} catch {
												throw Error(
													wp.i18n.__(
														'Clipboard access is unavailable. Paste the data into the field below.',
														'siteorigin-panels',
													),
												);
											}
										})
									}
								>
									{wp.i18n.__('Read device clipboard', 'siteorigin-panels')}
								</Button>
							)}
						</div>
						<label className="sop-field">
							<span>
								{wp.i18n.__(
									'Paste a copied row, column, widget or layout',
									'siteorigin-panels',
								)}
							</span>
							<textarea
								data-so-paste=""
								rows={7}
								value={text}
								onChange={(e) => change(e.target.value)}
								spellCheck={false}
								className="sop-code"
							/>
						</label>
						<div className="sop-actions">
							<Button
								data-so-choice="pasted"
								disabled={!text.trim()}
								onClick={() => pick(text)}
							>
								{wp.i18n.__('Review before inserting', 'siteorigin-panels')}
							</Button>
						</div>
					</>
				)}
			</div>
		</Dialog>
	);
}

export function HistoryDialog({
	history,
	close,
	restore,
}: {
	history: History;
	close: () => void;
	restore: (index: number) => void;
}) {
	const [index, select] = useState(history.cursor);
	const selected = history.entries[index];
	return (
		<Dialog
			type="history"
			title={wp.i18n.__('History', 'siteorigin-panels')}
			size="wide"
			close={close}
			actions={
				<>
					<Button tone="plain" onClick={close}>
						{wp.i18n.__('Close', 'siteorigin-panels')}
					</Button>
					<Button
						tone="primary"
						icon="history"
						disabled={selected.page === current(history)}
						onClick={() => restore(index)}
					>
						{wp.i18n.__('Restore', 'siteorigin-panels')}
					</Button>
				</>
			}
		>
			<div className="sop-history">
				<div className="sop-history__list">
					{history.entries
						.map((item, i) => (
							<Button key={i} aria-pressed={i === index} onClick={() => select(i)}>
								<span>
									{i === 0
										? history.entries.length === 1
											? wp.i18n.__('Current', 'siteorigin-panels')
											: wp.i18n.__('Original', 'siteorigin-panels')
										: item.label}
								</span>
								<small>
									{i === history.cursor && history.entries.length > 1
										? wp.i18n.__('Current', 'siteorigin-panels')
										: new Date(item.when).toLocaleTimeString(editorLocale(), {
												hour: '2-digit',
												minute: '2-digit',
											})}
								</small>
							</Button>
						))
						.reverse()}
				</div>
				<div className="sop-inset sop-stack">
					<div className="sop-section-head">
						<strong>{summary(selected.page)}</strong>
					</div>
					{selected.page.rows.length ? (
						<Preview page={selected.page} />
					) : (
						<Message>
							{wp.i18n.__('The layout was empty at this point.', 'siteorigin-panels')}
						</Message>
					)}
				</div>
			</div>
		</Dialog>
	);
}
