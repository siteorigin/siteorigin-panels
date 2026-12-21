import { widgetTitle } from './config.ts';
import { addresses, columnAt, sameColumn, type Page, type Target } from './layout.ts';
import { Button, Dialog, Message, columnName, rowName } from './ui.tsx';

const { __, sprintf } = wp.i18n;
const { useState } = wp.element;
export type Piece = 'widget' | 'row' | 'column';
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
	const first = __('At the start', 'siteorigin-panels');
	const after = (item: string) => sprintf(__('After %s', 'siteorigin-panels'), item);
	if (kind === 'row')
		return (
			<label className="sop-field">
				<span>{__('Position', 'siteorigin-panels')}</span>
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
				<span>{__('Destination', 'siteorigin-panels')}</span>
				<select
					value={current}
					onChange={(event) => destination(Number(event.currentTarget.value))}
				>
					{locations.map((item, index) => (
						<option key={index} value={index}>
							{item.row === page.rows.length
								? __('New row at the end', 'siteorigin-panels')
								: kind === 'column'
									? label(item.row)
									: label(item.row) + ' · ' + columnName(item.column)}
						</option>
					))}
				</select>
			</label>
			<label className="sop-field">
				<span>{__('Position', 'siteorigin-panels')}</span>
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
								__('%s will keep one empty column.', 'siteorigin-panels'),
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
	close,
	apply,
}: {
	kind: Piece;
	page: Page;
	from: Target;
	allowNewRow: boolean;
	close: () => void;
	apply: (to: Target) => void;
}) {
	const [selected, choose] = useState(from);
	const title =
		kind === 'row'
			? __('Move row', 'siteorigin-panels')
			: kind === 'column'
				? __('Move column', 'siteorigin-panels')
				: __('Move widget', 'siteorigin-panels');
	return (
		<Dialog
			type="move"
			title={title}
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
						disabled={sameColumn(from, selected) && selected.position === from.position}
						onClick={() => apply(selected)}
					>
						{__('Move', 'siteorigin-panels')}
					</Button>
				</>
			}
		>
			<div className="sop-inset sop-stack">
				<Placement {...{ kind, page, from, allowNewRow, selected, choose }} />
			</div>
		</Dialog>
	);
}
