import { config, legacy, rowColor, rowColorKey } from './config.ts';
import { advanceLabel, ownsMovementKey } from './focus.ts';
import { useDialogChanges } from './unsaved.ts';
import { columnCounts, configuredPresets, initialRow } from './presets.ts';
import {
	fields,
	ratios,
	resizeRow,
	split,
	splitRange,
	string,
	weights,
	type Data,
	type Row,
} from './layout.ts';
import { Styles } from './styles.tsx';
import { mergeChangesAudience } from './exchange.ts';
import {
	Button,
	ConfirmAudience,
	Dialog,
	Icon,
	ItemActions,
	Message,
	Switch,
	Tool,
	columnName,
	type SavePreference,
} from './ui.tsx';
const { sprintf } = wp.i18n;
const { useState, useRef } = wp.element;
type RowInput = {
	row?: Row;
	audience?: () => unknown[];
	initialColumn?: number;
	close: () => void;
	apply: (row: Row) => void;
	duplicate?: (row: Row) => void;
	remove?: () => void;
	savePreference?: SavePreference;
	initialStyles?: boolean;
};

export function percentage(fraction: number) {
	return Math.round(10000 * fraction) / 100;
}
export function RatioPicture({ values }: { values: number[] }) {
	return (
		<span aria-hidden="true" className="sop-ratio">
			{values.map((width, i) => (
				<span key={i} style={{ flexGrow: width }} />
			))}
		</span>
	);
}
export function defaultPresets(count: number) {
	const options = [
		{
			label: wp.i18n.__('Equal', 'siteorigin-panels'),
			values: Array(count).fill(1),
			ratio: 1,
			reverse: false,
		},
	];
	if (count === 2)
		options.push(
			{ label: '⅓ · ⅔', values: ratios(2, 2, true), ratio: 2, reverse: true },
			{ label: '⅔ · ⅓', values: ratios(2, 2), ratio: 2, reverse: false },
			{ label: '¼ · ¾', values: ratios(2, 3, true), ratio: 3, reverse: true },
			{ label: '¾ · ¼', values: ratios(2, 3), ratio: 3, reverse: false },
		);
	if (count === 3)
		options.push(
			{ label: '1 · 2 · 1', values: [1, 2, 1], ratio: 0, reverse: false },
			{ label: '2 · 1 · 1', values: [2, 1, 1], ratio: 0, reverse: false },
			{ label: '1 · 1 · 2', values: [1, 1, 2], ratio: 0, reverse: false },
		);
	if (count === 4)
		options.push({ label: '1 · 2 · 2 · 1', values: [1, 2, 2, 1], ratio: 0, reverse: false });
	const { column_sizes, row_layouts } = legacy();
	return configuredPresets(count, column_sizes, row_layouts, options);
}

// Dividers preview a pair of columns during pointer capture. Only the final
// value is committed, so one drag produces one undo step in WordPress.
export function Divider({
	row,
	index,
	onDraft,
	onChange,
}: {
	row: Row;
	index: number;
	onDraft: (row: Row | null) => void;
	onChange: (row: Row) => void;
}) {
	const active = useRef<{
		pointer: number;
		source?: Row;
		start: number;
		full: number;
		next?: Row;
		detach: () => void;
	} | null>(null);
	wp.element.useLayoutEffect(() => () => active.current?.detach(), []);
	const styles = weights(row);
	const { total, min, max } = splitRange(styles, index);
	function move(position: number) {
		const next = split(row, index, position);
		if (next !== row) onChange(next);
	}
	function cancel() {
		if (!active.current) return;
		active.current.detach();
		active.current = null;
		onDraft(null);
	}
	return (
		<div
			role="separator"
			aria-label={sprintf(
				wp.i18n.__('Resize columns %1$d and %2$d', 'siteorigin-panels'),
				index + 1,
				index + 2,
			)}
			aria-orientation="vertical"
			aria-keyshortcuts="ArrowLeft ArrowRight Shift+ArrowLeft Shift+ArrowRight Home End"
			aria-valuenow={percentage(styles[index])}
			aria-valuemin={percentage(min)}
			aria-valuemax={percentage(max)}
			aria-valuetext={percentage(styles[index]) + '%'}
			tabIndex={0}
			className="sop-divider"
			onPointerDown={(event) => {
				if (event.button !== 0 || !event.isPrimary || active.current) return;
				const container = event.currentTarget.parentElement;
				if (!container) return;
				const rect = container.getBoundingClientRect();
				if (rect.width === 0) return;
				const computed = getComputedStyle(container);
				const full =
					container.scrollWidth -
					parseFloat(computed.paddingLeft) -
					parseFloat(computed.paddingRight) -
					(row.columns.length - 1) * event.currentTarget.offsetWidth;
				if (!Number.isFinite(full) || full <= 0) return;
				event.preventDefault();
				event.stopPropagation();
				event.currentTarget.focus({ preventScroll: true });
				event.currentTarget.setPointerCapture(event.pointerId);
				// Firefox can send Escape to Gutenberg's outer document even
				// when the divider has focus inside its editor iframe.
				const host =
					event.currentTarget.ownerDocument.defaultView?.frameElement?.ownerDocument;
				function escape(key: KeyboardEvent) {
					if (key.key !== 'Escape' || key.repeat || !ownsMovementKey(key)) return;
					key.preventDefault();
					key.stopPropagation();
					cancel();
				}
				host?.addEventListener('keydown', escape, true);
				active.current = {
					pointer: event.pointerId,
					start: event.clientX,
					full: full * (computed.direction === 'rtl' ? -1 : 1),
					detach: () => host?.removeEventListener('keydown', escape, true),
				};
			}}
			onPointerMove={(event) => {
				const drag = active.current;
				if (!drag || drag.pointer !== event.pointerId) return;
				event.preventDefault();
				event.stopPropagation();
				// Moving focus to the divider can commit an exact width.
				// Take that settled value as the origin for the entire drag.
				drag.source ??= row;
				const distance = event.clientX - drag.start;
				const fraction = weights(drag.source)[index];
				const width = Math.round((fraction + distance / drag.full) * 1000) / 1000;
				const next =
					Math.abs(distance) < 1 ? drag.source : split(drag.source, index, width);
				drag.next = next === drag.source ? undefined : next;
				onDraft(drag.next ?? null);
			}}
			onBlur={cancel}
			onPointerCancel={(event) => {
				if (active.current?.pointer === event.pointerId) cancel();
			}}
			onLostPointerCapture={(event) => {
				if (active.current?.pointer === event.pointerId) cancel();
			}}
			onPointerUp={(event) => {
				if (active.current?.pointer !== event.pointerId) return;
				event.preventDefault();
				event.stopPropagation();
				const next = active.current.next;
				cancel();
				if (next) onChange(next);
			}}
			onDoubleClick={() => move(total / 2)}
			onKeyDownCapture={(event) => {
				if (event.key === 'Escape' && active.current) {
					event.stopPropagation();
					if (event.repeat || !ownsMovementKey(event)) return;
					cancel();
					event.preventDefault();
					return;
				}
				if (
					!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key) ||
					!ownsMovementKey(event, event.key === 'ArrowLeft' || event.key === 'ArrowRight')
				)
					return;
				event.preventDefault();
				event.stopPropagation();
				if (active.current) return;
				const scale =
					(event.shiftKey ? 0.05 : 0.01) *
					(getComputedStyle(event.currentTarget).direction === 'rtl' ? -1 : 1);
				const position =
					event.key === 'Home'
						? min
						: event.key === 'End'
							? max
							: styles[index] + (event.key === 'ArrowLeft' ? -scale : scale);
				move(position);
			}}
		/>
	);
}

function WidthInput({ row, index, apply }: { row: Row; index: number; apply: (row: Row) => void }) {
	const [pending, draft] = useState<string | null>(null);
	const values = weights(row);
	// Compare to the displayed percentage so re-entering a rounded value
	// keeps the row's full precision and original ratio.
	const changed =
		pending !== null &&
		pending.trim() !== '' &&
		Number.isFinite(Number(pending)) &&
		Number(pending) !== percentage(values[index]);
	useDialogChanges(changed);
	function commit() {
		draft(null);
		if (!changed) return;
		const fraction = Math.max(0.01, Math.min(0.99, Number(pending) / 100));
		const remaining = 1 - values[index];
		if (remaining > 0)
			apply(
				resizeRow(
					row,
					values.map((n, i) =>
						i === index ? fraction : (n * (1 - fraction)) / remaining,
					),
				),
			);
	}
	return (
		<label className="sop-width">
			<span>{columnName(index)}</span>
			<div>
				<input
					type="number"
					min="1"
					max="99"
					step="any"
					disabled={values.length === 1}
					value={pending ?? percentage(values[index])}
					onChange={(event) => draft(event.target.value)}
					onBlur={commit}
					onKeyDown={(event) => {
						if (event.repeat || !ownsMovementKey(event)) {
							if (event.key === 'Escape') event.stopPropagation();
							return;
						}
						if (event.key === 'Enter') {
							event.preventDefault();
							event.stopPropagation();
							commit();
						} else if (event.key === 'Escape' && pending !== null) {
							event.preventDefault();
							event.stopPropagation();
							draft(null);
						}
					}}
				/>
				%
			</div>
		</label>
	);
}

export function RowDialog({
	row,
	audience,
	initialColumn = 0,
	savePreference,
	initialStyles = false,
	close,
	apply,
	duplicate,
	remove,
}: RowInput) {
	const limits = config.columnCount;
	const [base, setBase] = useState<Row>(
		() => row || initialRow(legacy().default_columns, limits),
	);
	const [draft, setDraft] = useState<Row | null>(null);
	const pool = useRef(base.columns);
	const current = draft || base;
	const count = current.columns.length;
	const counts = columnCounts(limits, row?.columns.length);
	const previous = counts.filter((n) => n < count).pop();
	const next = counts.find((n) => n > count);
	const fixed = !!limits?.disabled || (counts.length === 1 && counts[0] === count);
	const [tab, setTab] = useState<'layout' | 'row' | 'column'>(initialStyles ? 'row' : 'layout');
	const [selected, select] = useState(initialColumn);
	const [customRatio, ratio] = useState(string(base.fields.ratio) || '1.618');
	const [reverse, flip] = useState(base.fields.ratio_direction === 'right');
	const [dirty, touched] = useState(false);
	useDialogChanges(dirty);
	const [confirmExit, setExit] = useState(false);
	const [review, warn] = useState<{ copy: boolean; accept: () => void } | null>(null);
	const values = weights(current);
	const labelColor = rowColorKey(current.fields.color_label);
	const column = current.columns[selected];
	function update(next: Row) {
		touched(true);
		setBase(next);
	}
	function editMeta(data: Data) {
		update({ ...base, fields: { ...base.fields, ...data } });
	}
	function preset(next: number[], value: number, reverse: boolean) {
		const changed = resizeRow(base, next);
		update({
			...changed,
			fields: {
				...changed.fields,
				ratio: value || '',
				ratio_direction: reverse ? 'right' : 'left',
			},
		});
	}
	function countChange(total: number) {
		if (fixed || !counts.includes(total)) return;
		select(Math.min(selected, total - 1));
		// Remember every original column separately. Trying several different
		// counts must not move or merge widgets until Apply is pressed.
		const stored = pool.current.slice();
		base.columns.forEach((column, i) => {
			stored[i] = { ...column, widgets: stored[i]?.widgets ?? column.widgets };
		});
		const source = { ...base, columns: stored };
		const next = resizeRow(
			source,
			total === row?.columns.length ? weights(row) : Array(total).fill(1),
		);
		pool.current = stored;
		update({ ...next, fields: { ...next.fields, ratio: '', ratio_direction: '' } });
	}
	function changeWeights(next: Row) {
		update({ ...next, fields: { ...next.fields, ratio: '', ratio_direction: '' } });
	}
	function softClose() {
		dirty ? setExit(true) : close();
	}
	const narrowed = !!row && row.columns.length > count;
	const validFactor = Number(customRatio) >= 1 && Number(customRatio) <= 5;
	function submit(action: (row: Row) => void) {
		if (row && narrowed && mergeChangesAudience(row, base, audience?.()))
			warn({ copy: action === duplicate, accept: () => action(base) });
		else action(base);
	}
	return (
		<Dialog
			type="row"
			savePreference={savePreference}
			title={
				row
					? wp.i18n.__('Edit row', 'siteorigin-panels')
					: wp.i18n.__('Add row', 'siteorigin-panels')
			}
			size="large"
			close={softClose}
			actions={
				<>
					<Button tone="plain" onClick={softClose}>
						{wp.i18n.__('Cancel', 'siteorigin-panels')}
					</Button>
					<Button
						icon={row ? 'check' : 'add'}
						tone="primary"
						onClick={() => submit(apply)}
						disabled={count === 0 || savePreference?.busy}
					>
						{savePreference?.checked
							? wp.i18n.__('Apply and save', 'siteorigin-panels')
							: row
								? wp.i18n.__('Apply changes', 'siteorigin-panels')
								: wp.i18n.__('Add row', 'siteorigin-panels')}
					</Button>
				</>
			}
		>
			<div className="sop-tabbar">
				<Switch
					value={tab}
					onChange={setTab}
					label={wp.i18n.__('Row settings', 'siteorigin-panels')}
					choices={[
						{
							id: 'layout',
							icon: 'columns',
							label: wp.i18n.__('Layout', 'siteorigin-panels'),
						},
						{
							id: 'row',
							icon: 'style',
							label: wp.i18n.__('Row styles', 'siteorigin-panels'),
						},
						{
							id: 'column',
							icon: 'grid',
							label: wp.i18n.__('Column styles', 'siteorigin-panels'),
							disabled: !count,
						},
					]}
				/>
				{row && (duplicate || remove) && (
					<div className="sop-actions">
						<ItemActions
							kind="row"
							disabled={count === 0 || savePreference?.busy}
							duplicate={duplicate && (() => submit(duplicate))}
							remove={remove}
						/>
					</div>
				)}
			</div>
			<div className="sop-inset">
				{tab === 'layout' && (
					<>
						<div className="sop-section-head">
							<h2 className="sop-heading">
								{wp.i18n.__('Columns', 'siteorigin-panels')}
							</h2>
							<div className="sop-actions">
								<Tool
									icon="left"
									label={wp.i18n.__('Remove a column', 'siteorigin-panels')}
									disabled={fixed || !previous}
									onClick={() => previous && countChange(previous)}
								/>
								<select
									aria-label={wp.i18n.__(
										'Number of columns',
										'siteorigin-panels',
									)}
									value={count}
									disabled={fixed}
									onChange={(e) => countChange(Number(e.target.value))}
								>
									{!counts.includes(count) && (
										<option value={count} disabled>
											{count}
										</option>
									)}
									{counts.map((n) => (
										<option value={n} key={n}>
											{n}
										</option>
									))}
								</select>
								<Tool
									icon="add"
									label={wp.i18n.__('Add a column', 'siteorigin-panels')}
									disabled={fixed || !next}
									onClick={() => next && countChange(next)}
								/>
							</div>
						</div>
						{narrowed && (
							<Message>
								{wp.i18n.__(
									'Widgets in removed columns move to the last remaining column. Styles on removed columns will be discarded.',
									'siteorigin-panels',
								)}
							</Message>
						)}
						<div
							className="sop-row-config"
							style={{
								gridTemplateColumns: values
									.map((w) => 'minmax(62px,' + w + 'fr)')
									.join(' 12px '),
							}}
						>
							{current.columns.map((col, i) => (
								<wp.element.Fragment key={col.key}>
									<button
										type="button"
										aria-label={sprintf(
											wp.i18n.__(
												'Edit %1$s styles, %2$s%%',
												'siteorigin-panels',
											),
											columnName(i),
											percentage(values[i]),
										)}
										title={wp.i18n.__(
											'Edit column styles',
											'siteorigin-panels',
										)}
										onClick={() => {
											select(i);
											setTab('column');
										}}
									>
										<span>{percentage(values[i])}%</span>
									</button>
									{i < count - 1 && (
										<Divider
											row={current}
											index={i}
											onDraft={setDraft}
											onChange={changeWeights}
										/>
									)}
								</wp.element.Fragment>
							))}
						</div>
						{count > 1 && (
							<>
								<p className="sop-help">
									{wp.i18n.__(
										'Drag a divider or use its arrow keys. Select a column to change its styles.',
										'siteorigin-panels',
									)}
								</p>
								<div className="sop-presets">
									{defaultPresets(count).map((item) => (
										<Button
											key={item.values.join('/')}
											aria-pressed={item.values.every(
												(weight, i) =>
													Math.abs(
														values[i] -
															weight /
																item.values.reduce(
																	(t, v) => t + v,
																	0,
																),
													) < 0.001,
											)}
											onClick={() =>
												preset(item.values, item.ratio, item.reverse)
											}
										>
											<RatioPicture values={item.values} />
											{item.label}
										</Button>
									))}
								</div>
								<details className="sop-section">
									<summary>
										<Icon name="chevron" />
										{wp.i18n.__('Exact widths and ratios', 'siteorigin-panels')}
									</summary>
									<div className="sop-widths">
										{current.columns.map((col, i) => (
											<WidthInput
												key={col.key}
												row={current}
												index={i}
												apply={changeWeights}
											/>
										))}
									</div>
									<div className="sop-actions sop-ratios">
										<label>
											{wp.i18n.__('Ratio', 'siteorigin-panels')}{' '}
											<input
												type="number"
												value={customRatio}
												min="1"
												max="5"
												step=".001"
												onChange={(e) => ratio(e.target.value)}
											/>
										</label>
										<Tool
											icon="convert"
											label={wp.i18n.__('Reverse ratio', 'siteorigin-panels')}
											aria-pressed={reverse}
											onClick={() => flip(!reverse)}
										/>
										<Button
											onClick={() =>
												preset(
													ratios(count, Number(customRatio), reverse),
													Number(customRatio),
													reverse,
												)
											}
											disabled={!validFactor || count > 32}
										>
											{wp.i18n.__('Apply ratio', 'siteorigin-panels')}
										</Button>
									</div>
								</details>
							</>
						)}
						<div className="sop-meta">
							<label className="sop-field">
								<span>{wp.i18n.__('Row label', 'siteorigin-panels')}</span>
								<input
									type="text"
									placeholder={wp.i18n.__('Optional', 'siteorigin-panels')}
									value={string(current.fields.label)}
									onKeyDown={advanceLabel}
									onChange={(e) => editMeta({ label: e.target.value })}
								/>
							</label>
							{Object.keys(config.rowColors).length > 0 && (
								<fieldset className="sop-field">
									<legend>
										{wp.i18n.__('Label color', 'siteorigin-panels')}
									</legend>
									<div className="sop-actions sop-swatches">
										<Tool
											icon="close"
											label={wp.i18n.__('No color', 'siteorigin-panels')}
											aria-pressed={!labelColor}
											onClick={() => editMeta({ color_label: '' })}
										/>
										{Object.entries(config.rowColors).map(([id, entry]) => (
											<Button
												key={id}
												style={{
													backgroundColor:
														rowColor(id)?.['--sop-row-active'],
												}}
												label={
													typeof entry === 'string' ? entry : entry.name
												}
												aria-pressed={id === labelColor}
												onClick={() => editMeta({ color_label: id })}
											>
												<Icon name="check" size={15} />
											</Button>
										))}
									</div>
								</fieldset>
							)}
						</div>
					</>
				)}
				{tab === 'row' && (
					<Styles
						key="row"
						type="row"
						style={fields(current.fields.style)}
						onChange={(style) => editMeta({ style })}
					/>
				)}
				{tab === 'column' && column && (
					<>
						{count > 1 && (
							<div className="sop-column-tabs">
								{count > 5 ? (
									<label className="sop-field">
										<span>
											{wp.i18n.__('Choose column', 'siteorigin-panels')}
										</span>
										<select
											value={selected}
											onChange={(e) => select(Number(e.target.value))}
										>
											{current.columns.map((column, i) => (
												<option key={column.key} value={i}>
													{columnName(i)}
												</option>
											))}
										</select>
									</label>
								) : (
									<Switch
										choices={current.columns.map((_, i) => ({
											id: String(i),
											label: columnName(i),
										}))}
										label={wp.i18n.__('Choose column', 'siteorigin-panels')}
										value={String(selected)}
										onChange={(next) => select(Number(next))}
									/>
								)}
							</div>
						)}
						<Styles
							type="cell"
							key={column.key}
							cellIndex={selected}
							style={fields(column.fields.style)}
							onChange={(style) =>
								update({
									...base,
									columns: base.columns.map((col, i) =>
										i === selected
											? { ...col, fields: { ...col.fields, style } }
											: col,
									),
								})
							}
						/>
					</>
				)}
			</div>
			{review && (
				<ConfirmAudience copy={review.copy} cancel={() => warn(null)} ok={review.accept} />
			)}
			{confirmExit && (
				<DiscardDialog
					title={wp.i18n.__('Discard changes to this row?', 'siteorigin-panels')}
					cancel={() => setExit(false)}
					discard={close}
				/>
			)}
		</Dialog>
	);
}

function DiscardDialog({
	title,
	cancel,
	discard,
}: {
	title: string;
	cancel: () => void;
	discard: () => void;
}) {
	return (
		<Dialog
			type="confirm"
			title={title}
			close={cancel}
			size="small"
			actions={
				<>
					<Button onClick={cancel}>
						{wp.i18n.__('Keep editing', 'siteorigin-panels')}
					</Button>
					<Button tone="warning" onClick={discard}>
						{wp.i18n.__('Discard changes', 'siteorigin-panels')}
					</Button>
				</>
			}
		>
			<p className="sop-inset">
				{wp.i18n.__(
					'Changes made in this dialog have not been applied yet.',
					'siteorigin-panels',
				)}
			</p>
		</Dialog>
	);
}

export function ColumnDialog({
	row,
	index,
	close,
	apply,
	savePreference,
}: {
	row: Row;
	index: number;
	close: () => void;
	apply: (row: Row) => void;
	savePreference?: SavePreference;
}) {
	const column = row.columns[index];
	const initial = fields(column.fields.style);
	const [draft, set] = useState<Data>();
	const [confirmExit, setExit] = useState(false);
	const style = draft ?? initial;
	const changed = !!draft && JSON.stringify(style) !== JSON.stringify(initial);
	useDialogChanges(changed);
	function softClose() {
		changed ? setExit(true) : close();
	}
	function submit() {
		if (!changed) return apply(row);
		const columns = row.columns.slice();
		columns[index] = { ...column, fields: { ...column.fields, style } };
		apply({ ...row, columns });
	}
	return (
		<Dialog
			type="cell"
			savePreference={savePreference}
			title={sprintf(wp.i18n.__('Column %d styles', 'siteorigin-panels'), index + 1)}
			close={softClose}
			actions={
				<>
					<Button tone="plain" onClick={softClose}>
						{wp.i18n.__('Cancel', 'siteorigin-panels')}
					</Button>
					<Button
						icon="check"
						tone="primary"
						disabled={savePreference?.busy}
						onClick={submit}
					>
						{savePreference?.checked
							? wp.i18n.__('Apply and save', 'siteorigin-panels')
							: wp.i18n.__('Apply changes', 'siteorigin-panels')}
					</Button>
				</>
			}
		>
			<div className="sop-inset">
				<Styles type="cell" cellIndex={index} style={style} onChange={set} />
			</div>
			{confirmExit && (
				<DiscardDialog
					title={wp.i18n.__('Discard changes to this column?', 'siteorigin-panels')}
					cancel={() => setExit(false)}
					discard={close}
				/>
			)}
		</Dialog>
	);
}
