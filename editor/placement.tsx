import { changesAudience, type Piece, type OtherLayouts } from './exchange.ts';
import { widgetTitle } from './config.ts';
import { addresses, columnAt, sameColumn, type Page, type Target } from './layout.ts';
import { Button, ConfirmAudience, Dialog, Message, columnName, rowName } from './ui.tsx';

const { sprintf } = wp.i18n;
const { useState } = wp.element;

type Options = {
	kind: Piece;
	page: Page;
	from?: Target;
	allowNewRow: boolean;
	selected: Target;
	choose: (target: Target) => void;
};

// Use final insertion positions for both moves and clipboard review. Hidden
// positions in the source list must not introduce an off-by-one difference.
export function Placement({ kind, page, from, allowNewRow, selected, choose }: Options) {
	const label = (index: number) => rowName(index, page.rows[index]?.fields.label);
	const first = wp.i18n.__('At the start', 'siteorigin-panels');
	const after = (item: string) => sprintf(wp.i18n.__('After %s', 'siteorigin-panels'), item);
	if (kind === 'row')
		return (
			<label className="sop-field">
				<span>{wp.i18n.__('Position', 'siteorigin-panels')}</span>
				<select
					value={selected.row}
					onChange={(event) =>
						choose({ row: Number(event.currentTarget.value), column: 0, position: 0 })
					}
				>
					<option value={0}>{first}</option>
					{page.rows
						.map((row, i) => ({ key: row.key, text: label(i) }))
						.filter((_, i) => i !== from?.row)
						.map((row, index) => (
							<option key={row.key} value={index + 1}>
								{after(row.text)}
							</option>
						))}
				</select>
			</label>
		);
	const locations =
		kind === 'widget' ? addresses(page) : page.rows.map((_, row) => ({ row, column: 0 }));
	if (allowNewRow) locations.push({ row: page.rows.length, column: 0 });
	const current = locations.findIndex((at) =>
		kind === 'column' ? at.row === selected.row : sameColumn(at, selected),
	);
	const newRow = selected.row === page.rows.length;
	const position = kind === 'column' ? selected.column : selected.position;
	const remaining = newRow
		? []
		: kind === 'column'
			? page.rows[selected.row].columns
					.map((col, index) => ({ key: col.key, text: columnName(index) }))
					.filter((_, index) => from?.row !== selected.row || from.column !== index)
			: columnAt(page, selected)
					.widgets.map((widget, i) => ({
						key: widget.key,
						text: i + 1 + ' · ' + widgetTitle(widget),
					}))
					.filter(
						(_, index) =>
							!from || !sameColumn(from, selected) || index !== from.position,
					);
	function destination(index: number) {
		const target = locations[index];
		if (target.row === page.rows.length) choose({ ...target, position: 0 });
		else if (kind === 'column')
			choose(
				from?.row === target.row
					? from
					: { ...target, column: page.rows[target.row].columns.length, position: 0 },
			);
		else
			choose(
				from && sameColumn(from, target)
					? from
					: { ...target, position: columnAt(page, target).widgets.length },
			);
	}
	return (
		<>
			<label className="sop-field">
				<span>{wp.i18n.__('Destination', 'siteorigin-panels')}</span>
				<select
					value={current}
					onChange={(event) => destination(Number(event.currentTarget.value))}
				>
					{locations.map((item, index) => (
						<option key={index} value={index}>
							{item.row === page.rows.length
								? wp.i18n.__('New row at the end', 'siteorigin-panels')
								: kind === 'column'
									? label(item.row)
									: label(item.row) + ' · ' + columnName(item.column)}
						</option>
					))}
				</select>
			</label>
			<label className="sop-field">
				<span>{wp.i18n.__('Position', 'siteorigin-panels')}</span>
				<select
					value={position}
					disabled={!remaining.length}
					onChange={(event) => {
						const n = Number(event.currentTarget.value);
						choose(
							kind === 'column'
								? { ...selected, column: n }
								: { ...selected, position: n },
						);
					}}
				>
					<option value={0}>{first}</option>
					{remaining.map((item, index) => (
						<option key={item.key} value={index + 1}>
							{after(item.text)}
						</option>
					))}
				</select>
			</label>
			{kind === 'column' &&
				from &&
				from.row !== selected.row &&
				page.rows[from.row].columns.length === 1 && (
					<div className="sop-span">
						<Message>
							{sprintf(
								wp.i18n.__('%s will keep one empty column.', 'siteorigin-panels'),
								label(from.row),
							)}
						</Message>
					</div>
				)}
		</>
	);
}

export function MoveDialog({
	kind,
	page,
	from,
	allowNewRow,
	otherLayouts,
	audience,
	close,
	apply,
}: {
	kind: Piece;
	page: Page;
	from: Target;
	allowNewRow: boolean;
	otherLayouts?: OtherLayouts;
	audience?: () => unknown[];
	close: () => void;
	apply: (to: Target) => void;
}) {
	const [selected, choose] = useState(from);
	const [options] = useState(() => otherLayouts?.(page, kind, from) ?? []);
	const [id, open] = useState('');
	const [copy, keep] = useState(false);
	const [failed, fail] = useState(false);
	const [review, warn] = useState(false);
	const other = options.find((layout) => layout.id === id);
	function selectLayout(next: string) {
		const layout = options.find((item) => item.id === next)?.page;
		open(next);
		keep(false);
		fail(false);
		if (!layout) return choose(from);
		if (kind === 'row') return choose({ row: layout.rows.length, column: 0, position: 0 });
		if (kind === 'column')
			return choose({ row: 0, column: layout.rows[0]?.columns.length || 0, position: 0 });
		const first = addresses(layout)[0];
		choose(
			first
				? { ...first, position: columnAt(layout, first).widgets.length }
				: { row: layout.rows.length, column: 0, position: 0 },
		);
	}
	function confirm() {
		if (!other) return apply(selected);
		try {
			if (other.place(selected, copy)) return close();
		} catch {
			// Leave the original positions visible if another editor changed them.
		}
		fail(true);
	}
	function submit() {
		if (
			other
				? other.requiresReview(selected)
				: changesAudience(page, kind, from, selected, audience?.())
		)
			warn(true);
		else confirm();
	}

	const title =
		kind === 'row'
			? wp.i18n.__('Move row', 'siteorigin-panels')
			: kind === 'column'
				? wp.i18n.__('Move column', 'siteorigin-panels')
				: wp.i18n.__('Move widget', 'siteorigin-panels');
	return (
		<Dialog
			type="move"
			title={title}
			size="small"
			close={close}
			actions={
				<>
					<Button tone="plain" onClick={close}>
						{wp.i18n.__('Cancel', 'siteorigin-panels')}
					</Button>
					<Button
						tone="primary"
						icon="check"
						disabled={
							failed ||
							(!other &&
								sameColumn(from, selected) &&
								selected.position === from.position)
						}
						onClick={submit}
					>
						{copy
							? wp.i18n.__('Copy', 'siteorigin-panels')
							: wp.i18n.__('Move', 'siteorigin-panels')}
					</Button>
				</>
			}
		>
			<div className="sop-inset sop-stack">
				{options.length > 0 && (
					<label className="sop-field">
						<span>{wp.i18n.__('Layout block', 'siteorigin-panels')}</span>
						<select
							value={id}
							onChange={(event) => selectLayout(event.currentTarget.value)}
						>
							<option value="">
								{wp.i18n.__('This layout', 'siteorigin-panels')}
							</option>
							{options.map((item) => (
								<option key={item.id} value={item.id}>
									{item.title}
								</option>
							))}
						</select>
					</label>
				)}
				<Placement
					kind={kind}
					page={other?.page ?? page}
					from={other ? undefined : from}
					allowNewRow={allowNewRow}
					selected={selected}
					choose={choose}
				/>
				{other && (
					<>
						<label className="sop-check">
							<input
								type="checkbox"
								checked={copy}
								onChange={(event) => keep(event.currentTarget.checked)}
							/>
							{wp.i18n.__('Keep a copy in this layout', 'siteorigin-panels')}
						</label>
						{!copy && kind === 'column' && page.rows[from.row].columns.length === 1 && (
							<Message>
								{wp.i18n.__(
									'The original row will keep one empty column.',
									'siteorigin-panels',
								)}
							</Message>
						)}
						{!failed && (
							<Message>
								{wp.i18n.__(
									'Use WordPress Undo to restore both layouts together.',
									'siteorigin-panels',
								)}
							</Message>
						)}
					</>
				)}
				{failed && (
					<Message error>
						{wp.i18n.__(
							'The layouts could not be updated together. Check both layouts and try again.',
							'siteorigin-panels',
						)}
					</Message>
				)}
			</div>
			{review && (
				<ConfirmAudience
					copy={copy}
					cancel={() => warn(false)}
					ok={() => {
						warn(false);
						confirm();
					}}
				/>
			)}
		</Dialog>
	);
}
