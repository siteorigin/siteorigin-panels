import { failure, label } from './config.ts';
import { Catalog, localView } from './catalog.tsx';
import { current, type History } from './history.ts';
import {
	addresses,
	columnAt,
	detached,
	sameColumn,
	targets,
	widgetAt,
	write,
	type Page,
	type Side,
	type Target,
} from './layout.ts';
import { Preview } from './preview.tsx';
import { copied, discardCopied, previousCopy } from './clipboard.ts';
import { download, MAX_BYTES, unpack, type Transfer } from './transfer.ts';
import { Busy, Button, Dialog, Icon, Message, Switch, columnName, rowName } from './ui.tsx';

const { __, _n, sprintf } = wp.i18n;
const { useEffect, useState, useRef } = wp.element;

function summary(page: Page) {
	const rows = page.rows.length;
	const widgets = targets(page).length;
	return (
		sprintf(_n('%d row', '%d rows', rows, 'siteorigin-panels'), rows) +
		' · ' +
		sprintf(_n('%d widget', '%d widgets', widgets, 'siteorigin-panels'), widgets)
	);
}

type LibraryInput = {
	page: Page;
	close: () => void;
	receive: (item: Transfer, side: Side) => void;
	paste?: boolean;
};
type Section = 'layouts' | 'file' | 'clipboard';
export function LayoutLibrary({ page, close, receive, paste }: LibraryInput) {
	const [view, changeView] = useState(localView);
	const libraryActions = wp.hooks?.applyFilters('siteorigin.panels.libraryActions', null, {
		layout: detached(write(page)),
		onImport: pick,
	}) as React.ReactNode;
	const [section, setSection] = useState<Section>(paste ? 'clipboard' : 'layouts');
	const [selected, choose] = useState<Transfer | null>(null);
	const [side, position] = useState<Side>(page.rows.length ? 'after' : 'replace');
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
	const serial = useRef(0);
	const file = useRef<HTMLInputElement>(null);
	useEffect(
		() => () => {
			++serial.current;
		},
		[],
	);
	function pick(value: unknown) {
		try {
			const item = unpack(value);
			if (!item.page.rows.length) throw Error();
			choose(item);
			fail('');
		} catch {
			choose(null);
			fail(
				__(
					'This is not a complete Page Builder layout. Check the file or clipboard contents. Your layout is unchanged.',
					'siteorigin-panels',
				),
			);
		}
	}
	function clear() {
		++serial.current;
		busy(false);
		choose(null);
		fail('');
		confirm(false);
		light(false);
	}
	async function load(task: () => Promise<unknown>) {
		const token = ++serial.current;
		busy(true);
		fail('');
		try {
			const value = await task();
			if (serial.current === token) pick(value);
		} catch (reason) {
			if (serial.current === token) fail(failure(reason));
		} finally {
			if (serial.current === token) busy(false);
		}
	}
	async function loadFile(value?: File) {
		if (!value) return;
		if (value.size > MAX_BYTES) {
			fail(__('Choose a JSON file smaller than 16 MB.', 'siteorigin-panels'));
			return;
		}
		await load(() => value.text());
	}
	const replace = side === 'replace' && !!page.rows.length && selected?.kind === 'layout';
	return (
		<Dialog
			type="prebuilt"
			title={paste ? __('Paste', 'siteorigin-panels') : __('Layouts', 'siteorigin-panels')}
			close={close}
			size="large"
			aside={
				<Button
					icon="download"
					tone="plain"
					disabled={!page.rows.length}
					onClick={() => download(page)}
				>
					{__('Export layout', 'siteorigin-panels')}
				</Button>
			}
			actions={
				<>
					<Button tone="plain" onClick={close}>
						{__('Cancel', 'siteorigin-panels')}
					</Button>
					{selected && (
						<Button
							tone="primary"
							icon="check"
							disabled={replace && !confirmed}
							onClick={() => receive(selected, side)}
						>
							{replace
								? __('Replace layout', 'siteorigin-panels')
								: __('Insert', 'siteorigin-panels')}
						</Button>
					)}
				</>
			}
		>
			<div className="sop-tabbar">
				<Switch<Section>
					label={__('Layout source', 'siteorigin-panels')}
					choices={[
						{
							id: 'layouts',
							label: __('Library', 'siteorigin-panels'),
							icon: 'grid',
						},
						{
							id: 'file',
							label: __('Import file', 'siteorigin-panels'),
							icon: 'upload',
						},
						{
							id: 'clipboard',
							label: __('Clipboard', 'siteorigin-panels'),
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
			<div className="sop-inset sop-stack">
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
							<Button icon="left" tone="plain" onClick={clear}>
								{__('Choose another', 'siteorigin-panels')}
							</Button>
							<strong>
								{selected.kind === 'widget'
									? label(
											widgetAt(selected.page, {
												row: 0,
												column: 0,
												position: 0,
											}).info.class,
										)
									: summary(selected.page)}
							</strong>
						</div>
						{selected.kind === 'layout' && !!page.rows.length && (
							<Switch
								label={__('Insertion position', 'siteorigin-panels')}
								value={side}
								onChange={(next) => {
									position(next);
									confirm(false);
								}}
								choices={[
									{
										id: 'before',
										label: __('Insert before', 'siteorigin-panels'),
									},
									{ id: 'after', label: __('Insert after', 'siteorigin-panels') },
									{ id: 'replace', label: __('Replace', 'siteorigin-panels') },
								]}
							/>
						)}
						{replace && (
							<label className="sop-check">
								<input
									type="checkbox"
									checked={confirmed}
									onChange={(e) => confirm(e.target.checked)}
								/>
								{__(
									'Replace the current layout, including all rows and widgets.',
									'siteorigin-panels',
								)}
							</label>
						)}
						<Preview page={selected.page} />
					</>
				) : section === 'layouts' ? (
					<>
						{libraryActions}
						<Catalog view={view} change={changeView} load={load} pick={pick} />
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
						<h3>{__('Drop a Page Builder JSON file here', 'siteorigin-panels')}</h3>
						<Button onClick={() => file.current?.click()}>
							{__('Choose file', 'siteorigin-panels')}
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
									<Button icon="paste" onClick={() => pick(saved)}>
										{__(
											'Use the last item copied in this editor',
											'siteorigin-panels',
										)}
									</Button>
									<Button
										tone="plain"
										onClick={() => {
											discardCopied();
											savedCopy('');
										}}
									>
										{__('Clear saved copy', 'siteorigin-panels')}
									</Button>
								</>
							)}
							{old && old !== saved && (
								<Button icon="history" onClick={() => pick(old)}>
									{__('Review the Page Builder 2 clipboard', 'siteorigin-panels')}
								</Button>
							)}
							{typeof navigator.clipboard?.readText === 'function' && (
								<Button
									icon="paste"
									onClick={() =>
										load(async () => {
											try {
												return await navigator.clipboard.readText();
											} catch {
												throw Error(
													__(
														'Clipboard access is unavailable. Paste the data into the field below.',
														'siteorigin-panels',
													),
												);
											}
										})
									}
								>
									{__('Read device clipboard', 'siteorigin-panels')}
								</Button>
							)}
						</div>
						<label className="sop-field">
							<span>
								{__('Paste a copied row, widget or layout', 'siteorigin-panels')}
							</span>
							<textarea
								rows={7}
								value={text}
								onChange={(e) => change(e.target.value)}
								spellCheck={false}
								className="sop-code"
							/>
						</label>
						<div className="sop-actions">
							<Button disabled={!text.trim()} onClick={() => pick(text)}>
								{__('Review before inserting', 'siteorigin-panels')}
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
			title={__('History', 'siteorigin-panels')}
			size="wide"
			close={close}
			actions={
				<>
					<Button tone="plain" onClick={close}>
						{__('Close', 'siteorigin-panels')}
					</Button>
					<Button
						tone="primary"
						icon="history"
						disabled={index === history.cursor}
						onClick={() => restore(index)}
					>
						{__('Restore', 'siteorigin-panels')}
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
											? __('Current', 'siteorigin-panels')
											: __('Original', 'siteorigin-panels')
										: item.label}
								</span>
								<small>
									{i === history.cursor && history.entries.length > 1
										? __('Current', 'siteorigin-panels')
										: new Date(item.when).toLocaleTimeString(undefined, {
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
							{__('The layout was empty at this point.', 'siteorigin-panels')}
						</Message>
					)}
				</div>
			</div>
		</Dialog>
	);
}

export function MoveDialog({
	page,
	from,
	close,
	apply,
}: {
	page: Page;
	from: Target;
	close: () => void;
	apply: (to: Target) => void;
}) {
	const columns = addresses(page);
	const [selected, choose] = useState(columns.findIndex((x) => sameColumn(from, x)));
	const target = columns[selected];
	const [index, move] = useState(from.position);
	const count = columnAt(page, target).widgets.length - (sameColumn(from, target) ? 1 : 0);
	return (
		<Dialog
			type="move"
			title={__('Move widget', 'siteorigin-panels')}
			size="small"
			close={close}
			actions={
				<>
					<Button tone="plain" onClick={close}>
						{__('Cancel', 'siteorigin-panels')}
					</Button>
					<Button
						tone="primary"
						icon="check"
						disabled={sameColumn(from, target) && index === from.position}
						onClick={() => apply({ ...target, position: index })}
					>
						{__('Move', 'siteorigin-panels')}
					</Button>
				</>
			}
		>
			<div className="sop-inset sop-stack">
				<label className="sop-field">
					<span>{__('Destination', 'siteorigin-panels')}</span>
					<select
						value={selected}
						onChange={(e) => {
							const i = Number(e.target.value);
							choose(i);
							move(
								sameColumn(from, columns[i])
									? from.position
									: columnAt(page, columns[i]).widgets.length,
							);
						}}
					>
						{columns.map((entry, i) => (
							<option key={i} value={i}>
								{rowName(entry.row, page.rows[entry.row].fields.label) +
									' · ' +
									columnName(entry.column)}
							</option>
						))}
					</select>
				</label>
				<label className="sop-field">
					<span>{__('Position', 'siteorigin-panels')}</span>
					<select value={index} onChange={(e) => move(Number(e.target.value))}>
						{Array.from({ length: count + 1 }, (_, i) => (
							<option key={i} value={i}>
								{i + 1}
							</option>
						))}
					</select>
				</label>
			</div>
		</Dialog>
	);
}
