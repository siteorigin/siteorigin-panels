import { editable, rowCommands, type Supports } from './supports.ts';
import { visibility } from './audience.ts';
import type { Subject } from './exchange.ts';
import { columnCounts, initialRow } from './presets.ts';
import {
	config,
	legacy,
	rowColor,
	providerRevision,
	widgetUnavailable,
	widgetSubtitle,
	widgetTitle,
} from './config.ts';
import { useReorder, type SiblingDrag } from './drag.ts';
import { ownsMovementKey, revealFocus } from './focus.ts';
import {
	bool,
	cloneColumn,
	cloneRow,
	cloneWidget,
	columnDelete,
	columnInsert,
	newRow,
	rowDelete,
	rowEdit,
	rowInsert,
	rowMove,
	weights,
	widgetDelete,
	widgetInsert,
	widgetMove,
	type Address,
	type Page,
	type Row,
	type Target,
} from './layout.ts';
import { Divider, percentage, RatioPicture } from './row.tsx';
import { Button, Icon, Tool, columnName, rowName } from './ui.tsx';
import { Actions, type MenuAction } from './menu.tsx';
const { useState, useLayoutEffect } = wp.element;
const { sprintf } = wp.i18n;

let boardSequence = 0;
function indicator(id: string, ...sources: unknown[]) {
	const rules = visibility(...sources);
	if (!rules.size) return null;
	const labels = {
		all: wp.i18n.__('Hide on all devices', 'siteorigin-panels'),
		desktop: wp.i18n.__('Hide on desktop', 'siteorigin-panels'),
		tablet: wp.i18n.__('Hide on tablets', 'siteorigin-panels'),
		mobile: wp.i18n.__('Hide on phones', 'siteorigin-panels'),
		in: wp.i18n.__('Hide for signed-in visitors', 'siteorigin-panels'),
		out: wp.i18n.__('Hide for signed-out visitors', 'siteorigin-panels'),
		roles: wp.i18n.__('User role rules', 'siteorigin-panels'),
		schedule: wp.i18n.__('Schedule', 'siteorigin-panels'),
	};
	const text = [
		wp.i18n.__('Visibility settings', 'siteorigin-panels'),
		...Array.from(rules, (key) => labels[key]),
	].join(' · ');
	return {
		id,
		title: (action: string) => [action, text].join(' · '),
		description: (
			<span id={id} hidden>
				{text}
			</span>
		),
		icon: (
			<span className="sop-visibility">
				<Icon name="hidden" size={15} />
			</span>
		),
	};
}

type Props = {
	compactColumns: boolean;
	container: React.MutableRefObject<HTMLDivElement | null>;
	previewWidth: React.MutableRefObject<number>;
	supports: Supports;
	hasOtherLayouts: boolean;
	siblings?: SiblingDrag;
	page: Page;
	apply: (page: Page, label: string, group?: string) => void;
	addRow: (at: number) => void;
	editRow: (index: number, styles?: boolean) => void;
	editColumn: (target: Address) => void;
	editWidget: (target: Target, styles?: boolean) => void;
	addWidget: (target?: Target, name?: string) => void;
	moveWidget: (target: Target, to?: Target) => void;
	moveColumn: (target: Address) => void;
	moveRow: (index: number) => void;
	copy: (subject: Subject) => void;
	paste: (destination: Target) => void;
	remove: (text: string, action: () => void) => void;
	active?: Address;
	choose: (column: string) => void;
	toggleSelection?: (enabled: boolean) => void;
	fromContent?: () => void;
	backToClassic?: () => void;
};

type BoardCommands = React.RefObject<Props & { reorder: ReturnType<typeof useReorder> }>;
// Gutenberg's writing flow listens for native bubbling arrow keys. Capture
// them on our handles so the next arrow moves the same item again.
function moveKey(event: React.KeyboardEvent, move: (direction: number) => void) {
	if ((event.key !== 'ArrowUp' && event.key !== 'ArrowDown') || !ownsMovementKey(event)) return;
	event.preventDefault();
	event.stopPropagation();
	const handle = event.currentTarget;
	move(event.key === 'ArrowUp' ? -1 : 1);
	// The keyed control retains focus when React moves it, but browsers
	// don't scroll for a control that was already focused. Follow it after
	// layout in the owning canvas, only while it still has keyboard focus.
	handle.ownerDocument.defaultView?.requestAnimationFrame(() => revealFocus(handle));
}

/** An estimated height changes the scroll position when a distant row is
 * revealed. Observe the first natural layout before deferring offscreen work.
 * A changed row or board width gets a fresh measurement. */
function useRowSizes(enabled: boolean) {
	const observer = wp.element.useMemo(() => {
		if (
			!enabled ||
			!window.CSS?.supports('content-visibility', 'auto') ||
			!window.CSS.supports('contain-intrinsic-block-size', 'auto 1px')
		)
			return;
		return new ResizeObserver((entries, watcher) => {
			for (const { target, contentRect } of entries) {
				if (contentRect.height <= 0 || contentRect.width <= 0) continue;
				watcher.unobserve(target);
				const row = target as HTMLElement;
				row.style.setProperty('--sop-row-height', contentRect.height + 'px');
				row.setAttribute('data-so-sized', '');
			}
		});
	}, [enabled]);
	useLayoutEffect(() => () => observer?.disconnect(), [observer]);
	return observer;
}

const dividerWidth = 12;
function minimumColumnWidth(compactColumns: boolean) {
	return compactColumns ? 96 : 122;
}
// Keep dividers mounted while dragging. Check individual column widths
// again after the new proportions settle.
function wrapColumns(
	source: Row,
	width: number | undefined,
	resizing: boolean,
	compactColumns: boolean,
) {
	const count = source.columns.length;
	if (count < 2 || width === undefined) return false;
	if (!compactColumns && width < 430) return true;
	const minimum = minimumColumnWidth(compactColumns);
	const available = width - dividerWidth * (count - 1);
	return (
		available < minimum * count ||
		(!resizing && weights(source).some((value) => value * available < minimum))
	);
}

export function Canvas(props: Props) {
	const {
		container,
		previewWidth,
		supports,
		hasOtherLayouts,
		page,
		apply,
		addRow,
		moveWidget,
		active,
		toggleSelection,
		siblings,
		fromContent,
		backToClassic,
	} = props;
	const reorder = useReorder(page, apply, moveWidget, toggleSelection, siblings);
	const commands = wp.element.useRef({ ...props, reorder });
	// Event handlers on an unchanged row must still edit the latest document.
	// Update the command target only once React commits the new page.
	useLayoutEffect(() => {
		commands.current = { ...props, reorder };
	});
	const [draft, setDraft] = useState<Row | null>(null);
	const [description] = useState(() => 'sop-rules-' + ++boardSequence + '-');
	const [size, measure] = useState<{ width: number; revision: number }>();
	const [resizing, keepDivider] = useState('');
	const sizes = useRowSizes(page.rows.length >= 12);
	const populated = page.rows.length > 0;
	// In the Classic editor and Live Editor the compact controls leave
	// enough space to keep common rows proportional, even on a phone.
	const { compactColumns } = props;
	// Measuring a freshly mounted canvas should only render rows again if
	// their columns need to wrap. Later resizes can also change card heights.
	const wrapped = wp.element.useMemo(
		() =>
			page.rows.map((row) =>
				wrapColumns(row, size?.width, resizing === row.key, compactColumns),
			),
		[page.rows, size, resizing, compactColumns],
	);
	useLayoutEffect(() => {
		// The inline preview and board share a host. Allow for the widest
		// built-in board padding (14px) and border (1px) on both sides. If
		// all columns fit, let the observer measure the grid without forcing
		// layout of every new card. Resolve uncertain widths before paint.
		const clearance = previewWidth.current - 30;
		previewWidth.current = 0;
		const grid = container.current;
		if (!grid) return;
		const host = grid.ownerDocument.defaultView || window;
		let measured = 0;
		if (
			clearance <= 0 ||
			commands.current.page.rows.some((row) =>
				wrapColumns(row, clearance, false, compactColumns),
			)
		) {
			const style = host.getComputedStyle(grid);
			measured = Math.floor(
				grid.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight),
			);
			measure({ width: measured, revision: 0 });
		}
		let frame = 0;
		const observer = new ResizeObserver(([entry]) => {
			const next = Math.floor(entry.contentRect.width);
			if (next === measured) return;
			measured = next;
			// Wrapping columns changes this grid's height. Painting that
			// change inside its observer can discard the next notification.
			if (!frame)
				frame = host.requestAnimationFrame(() => {
					frame = 0;
					measure((previous) => ({
						width: measured,
						revision: previous ? previous.revision + 1 : 0,
					}));
				});
		});
		observer.observe(grid);
		return () => {
			observer.disconnect();
			host.cancelAnimationFrame(frame);
		};
	}, [populated, previewWidth, compactColumns]);
	if (!populated) {
		const back = backToClassic && (
			<Button tone="plain" icon="left" onClick={backToClassic}>
				{wp.i18n.__('Return to classic editor', 'siteorigin-panels')}
			</Button>
		);
		if (!supports.addRow)
			return (
				<div className="sop-empty">
					{wp.i18n.__('No rows in this template.', 'siteorigin-panels')}
					{back}
				</div>
			);
		const counts = config.columnCount?.disabled
			? [initialRow(legacy().default_columns, config.columnCount).columns.length]
			: columnCounts(config.columnCount);
		const choices = [
			{ layout: [1], label: wp.i18n.__('One column', 'siteorigin-panels') },
			{ layout: [1, 1], label: wp.i18n.__('Two columns', 'siteorigin-panels') },
			{ layout: [1, 2], label: wp.i18n.__('Narrow left', 'siteorigin-panels') },
			{ layout: [2, 1], label: wp.i18n.__('Narrow right', 'siteorigin-panels') },
			{ layout: [1, 1, 1], label: wp.i18n.__('Three columns', 'siteorigin-panels') },
			{ layout: [1, 1, 1, 1], label: wp.i18n.__('Four columns', 'siteorigin-panels') },
		].filter((item) => counts.includes(item.layout.length));
		if (!choices.length)
			choices.push({
				layout: Array(counts[0]).fill(1),
				label: sprintf(
					wp.i18n._n('%d column', '%d columns', counts[0], 'siteorigin-panels'),
					counts[0],
				),
			});
		return (
			<div className="sop-empty">
				<div className="sop-empty-title">
					{wp.i18n.__('Choose columns for your first row', 'siteorigin-panels')}
				</div>
				<div className="sop-empty-options">
					{choices.map(({ layout, label }, i) => (
						<Button
							key={i}
							label={label}
							onClick={() =>
								apply(
									rowInsert(page, 0, newRow(layout)),
									wp.i18n.__('Add row', 'siteorigin-panels'),
								)
							}
						>
							<RatioPicture values={layout} />
						</Button>
					))}
				</div>
				<div className="sop-actions">
					<Button tone="plain" onClick={() => addRow(0)}>
						{wp.i18n.__('Custom row', 'siteorigin-panels')}
					</Button>
					{fromContent && (
						<Button tone="plain" icon="convert" onClick={fromContent}>
							{wp.i18n.__('Use existing content', 'siteorigin-panels')}
						</Button>
					)}
					{back}
				</div>
			</div>
		);
	}

	return (
		<div data-so-grid="" ref={container} className="sop-grid">
			{page.rows.map((source, ri) => (
				<CanvasRow
					key={source.key}
					source={source}
					row={draft?.key === source.key ? draft : source}
					ri={ri}
					rowCount={page.rows.length}
					activeColumn={active?.row === ri ? active.column : undefined}
					resizing={resizing === source.key}
					host={commands}
					hasOtherLayouts={hasOtherLayouts}
					supports={supports}
					minimum={minimumColumnWidth(compactColumns)}
					crowded={wrapped[ri]}
					revision={sizes ? (size?.revision ?? 0) : 0}
					description={description}
					keepDivider={keepDivider}
					setDraft={setDraft}
					providers={providerRevision}
					sizes={sizes}
				/>
			))}
			{supports.addRow && (
				<Button
					className="sop-insert-row"
					icon="add"
					onClick={() => addRow(page.rows.length)}
				>
					{wp.i18n.__('Add row', 'siteorigin-panels')}
				</Button>
			)}
		</div>
	);
}

type RowProps = {
	source: Row;
	row: Row;
	ri: number;
	rowCount: number;
	activeColumn?: number;
	resizing: boolean;
	host: BoardCommands;
	hasOtherLayouts: boolean;
	supports: Supports;
	minimum: number;
	crowded: boolean;
	revision: number;
	description: string;
	keepDivider: (key: string) => void;
	setDraft: (row: Row | null) => void;
	providers: number;
	sizes?: ResizeObserver;
};

const CanvasRow = wp.element.memo(function CanvasRow({
	source,
	row,
	ri,
	rowCount,
	activeColumn,
	resizing,
	host,
	hasOtherLayouts,
	supports,
	minimum,
	crowded,
	revision,
	description,
	keepDivider,
	setDraft,
	providers,
	sizes,
}: RowProps) {
	const element = wp.element.useRef<HTMLDivElement>(null);
	useLayoutEffect(() => {
		const node = element.current;
		if (!node || !sizes || resizing || row !== source) return;
		sizes.observe(node);
		return () => {
			sizes.unobserve(node);
			node.removeAttribute('data-so-sized');
			node.style.removeProperty('--sop-row-height');
		};
	}, [sizes, row, source, crowded, revision, resizing, supports, providers]);

	function columnActions(addr: Address): MenuAction[] {
		const column = row.columns[addr.column];
		const end = { ...addr, position: column.widgets.length };
		const protectedItem = column.widgets.some((widget) => bool(widget.info.read_only));
		const canChange = supports.editRow && !protectedItem;
		const populated = column.widgets.length > 0;
		const name = columnName(addr.column);
		return [
			{
				label: wp.i18n.__('Add widget', 'siteorigin-panels'),
				hidden: !supports.addWidget,
				icon: 'add',
				run: () => host.current.addWidget(end),
			},
			{
				label: wp.i18n.__('Column styles', 'siteorigin-panels'),
				hidden: !supports.editRow,
				icon: 'style',
				run: () => host.current.editColumn(addr),
			},
			{
				label: wp.i18n.__('Move column…', 'siteorigin-panels'),
				hidden: !canChange || (populated && !supports.moveWidget),
				icon: 'row',
				run: () => host.current.moveColumn(addr),
			},
			{
				label: wp.i18n.__('Duplicate column', 'siteorigin-panels'),
				hidden: !canChange || (populated && !supports.addWidget),
				icon: 'copy',
				run: () =>
					host.current.apply(
						columnInsert(
							host.current.page,
							{ ...addr, column: addr.column + 1 },
							cloneColumn(column),
						),
						wp.i18n.__('Duplicate column', 'siteorigin-panels'),
					),
			},
			{
				label: wp.i18n.__('Copy column', 'siteorigin-panels'),
				icon: 'copy',
				run: () => host.current.copy(addr),
			},
			{
				label: wp.i18n.__('Paste', 'siteorigin-panels'),
				hidden: !supports.addWidget,
				icon: 'paste',
				run: () => host.current.paste(end),
			},
			{
				label: wp.i18n.__('Delete column', 'siteorigin-panels'),
				hidden:
					!canChange || (populated && !supports.deleteWidget) || row.columns.length === 1,
				icon: 'remove',
				destructive: true,
				run: () =>
					host.current.remove(
						populated
							? sprintf(
									wp.i18n.__('%s and all its widgets', 'siteorigin-panels'),
									name,
								)
							: name,
						() =>
							host.current.apply(
								columnDelete(host.current.page, addr),
								wp.i18n.__('Delete column', 'siteorigin-panels'),
							),
					),
			},
		];
	}

	function widgetCard(target: Target) {
		const col = row.columns[target.column];
		const widget = col.widgets[target.position];
		const title = widgetTitle(widget);
		const missing = widgetUnavailable(widget);
		const detail = missing
			? wp.i18n.__('Widget unavailable', 'siteorigin-panels')
			: widgetSubtitle(widget, 'description');
		const locked = !editable(widget, supports);
		const notice = indicator(
			description + widget.key,
			widget.info.style,
			widget.instance.siteoriginPremium,
		);
		const action = locked
			? wp.i18n.__('This widget is read-only.', 'siteorigin-panels')
			: sprintf(wp.i18n.__('Edit %s', 'siteorigin-panels'), title);
		const movable = supports.moveWidget && !bool(widget.info.read_only);
		const move = (step: number) => {
			const position = target.position + step;
			if (position >= 0 && position < col.widgets.length)
				host.current.apply(
					widgetMove(host.current.page, target, { ...target, position }),
					sprintf(
						wp.i18n.__('Moved widget to position %1$d of %2$d', 'siteorigin-panels'),
						position + 1,
						col.widgets.length,
					),
				);
		};
		const after = { ...target, position: target.position + 1 };
		const duplicateLabel = wp.i18n.__('Duplicate widget', 'siteorigin-panels');
		const duplicate = () =>
			host.current.apply(
				widgetInsert(host.current.page, after, cloneWidget(widget)),
				duplicateLabel,
			);
		return (
			<div
				key={widget.key}
				className={
					'sop-card so-widget' +
					(missing ? ' sop-card--unavailable' : '') +
					(notice ? ' so-hidden-widget' : '')
				}
				data-so-widget-index={target.position}
				data-so-focus-key={widget.key}
				data-so-menu="widget"
			>
				{notice?.description}
				<button
					type="button"
					className="sop-card-main"
					disabled={locked}
					aria-describedby={notice?.id}
					title={notice?.title(action) ?? action}
					onClick={() => host.current.editWidget(target)}
				>
					<span className="sop-sr-only">
						{locked
							? wp.i18n.__('Read-only widget', 'siteorigin-panels')
							: wp.i18n.__('Edit widget', 'siteorigin-panels')}
					</span>
					{notice?.icon}
					<span className="sop-card-text">
						<strong>{title}</strong>
						{detail && <small>{detail}</small>}
					</span>
					{locked && <Icon name="lock" size={14} />}
				</button>
				{movable && (
					<Tool
						icon="drag"
						className="sop-handle"
						label={sprintf(wp.i18n.__('Move %s', 'siteorigin-panels'), title)}
						title={wp.i18n.__(
							'Drag or use the up and down arrow keys',
							'siteorigin-panels',
						)}
						aria-keyshortcuts="ArrowUp ArrowDown"
						onPointerDown={(event) =>
							host.current.reorder.start(event, { kind: 'widget', from: target })
						}
						onKeyDownCapture={(event) => moveKey(event, move)}
						onClick={(event) =>
							host.current.reorder.activate(event, () =>
								host.current.moveWidget(target),
							)
						}
					/>
				)}
				{supports.addWidget && !locked && (
					<Tool
						className="sop-duplicate"
						icon="copy"
						label={[duplicateLabel, title].join(' · ')}
						onClick={duplicate}
					/>
				)}
				<Actions
					subject={target}
					add={supports.addWidget ? (id) => host.current.addWidget(after, id) : undefined}
					label={sprintf(wp.i18n.__('%s actions', 'siteorigin-panels'), title)}
					actions={() => [
						{
							label: wp.i18n.__('Edit widget', 'siteorigin-panels'),
							hidden: locked,
							icon: 'edit',
							run: () => host.current.editWidget(target),
						},
						{
							label: wp.i18n.__('Widget styles', 'siteorigin-panels'),
							hidden: locked || !supports.addWidget,
							icon: 'style',
							disabled: locked,
							run: () => host.current.editWidget(target, true),
						},
						{
							label: wp.i18n.__('Move to…', 'siteorigin-panels'),
							hidden: !movable,
							icon: 'row',
							run: () => host.current.moveWidget(target),
						},
						{
							label: wp.i18n.__('Move up', 'siteorigin-panels'),
							hidden: !movable,
							icon: 'up',
							disabled: target.position === 0,
							run: () => move(-1),
						},
						{
							label: wp.i18n.__('Move down', 'siteorigin-panels'),
							hidden: !movable,
							icon: 'down',
							disabled: target.position === col.widgets.length - 1,
							run: () => move(1),
						},
						{
							label: wp.i18n.__('Duplicate', 'siteorigin-panels'),
							hidden: !supports.addWidget,
							icon: 'copy',
							run: duplicate,
						},
						{
							label: wp.i18n.__('Copy', 'siteorigin-panels'),
							icon: 'copy',
							run: () => host.current.copy(target),
						},
						{
							label: wp.i18n.__('Paste below', 'siteorigin-panels'),
							hidden: !supports.addWidget,
							icon: 'paste',
							run: () => host.current.paste(after),
						},
						{
							label: wp.i18n.__('Delete widget', 'siteorigin-panels'),
							hidden: !supports.deleteWidget || bool(widget.info.read_only),
							icon: 'remove',
							destructive: true,
							disabled: locked,
							run: () =>
								host.current.remove(title, () =>
									host.current.apply(
										widgetDelete(host.current.page, target),
										wp.i18n.__('Delete widget', 'siteorigin-panels'),
									),
								),
						},
					]}
				/>
			</div>
		);
	}
	const name = rowName(ri, row.fields.label);
	const widths = weights(row);
	const count = row.columns.length;
	const menu = () => host.current.editRow(ri);
	const commands = rowCommands(row, supports);
	const duplicateLabel = wp.i18n.__('Duplicate row', 'siteorigin-panels');
	const duplicate = () =>
		host.current.apply(rowInsert(host.current.page, ri + 1, cloneRow(row)), duplicateLabel);
	const move = (step: number) => {
		if (ri + step >= 0 && ri + step < rowCount)
			host.current.apply(
				rowMove(host.current.page, ri, ri + step),
				sprintf(
					wp.i18n.__('Moved row to position %1$d of %2$d', 'siteorigin-panels'),
					ri + step + 1,
					rowCount,
				),
			);
	};
	const first = { row: ri, column: 0 };
	const rowStyle = rowColor(row.fields.color_label);
	const notice = indicator(description + row.key, row.fields.style);
	return (
		<div
			className={
				'sop-row so-row' +
				(rowStyle ? ' sop-row--colored' : '') +
				(notice ? ' so-hidden-row' : '')
			}
			data-so-row-index={ri}
			ref={element}
			data-so-menu="row"
			role="group"
			aria-label={name}
			style={rowStyle as React.CSSProperties}
		>
			<div className="sop-row-heading">
				<div className="sop-row-name">
					{notice?.description}
					<Button
						disabled={!supports.editRow}
						tone="plain"
						className={
							'sop-row-label' +
							(typeof row.fields.label === 'string' && row.fields.label.trim()
								? ''
								: ' sop-row-label--auto')
						}
						aria-describedby={notice?.id}
						title={notice?.title(name)}
						onClick={menu}
					>
						{notice?.icon}
						{name}
					</Button>
				</div>
				<div className="sop-actions">
					{supports.editRow && (
						<Tool
							icon="style"
							label={sprintf(wp.i18n.__('Styles for %s', 'siteorigin-panels'), name)}
							onClick={() => host.current.editRow(ri, true)}
						/>
					)}
					{commands.duplicate && (
						<Tool
							className="sop-duplicate"
							icon="copy"
							label={[duplicateLabel, name].join(' · ')}
							onClick={duplicate}
						/>
					)}
					<Actions
						subject={ri}
						label={sprintf(wp.i18n.__('%s actions', 'siteorigin-panels'), name)}
						actions={() => [
							{
								label: wp.i18n.__('Move up', 'siteorigin-panels'),
								hidden: !supports.moveRow,
								icon: 'up',
								disabled: ri === 0,
								run: () => move(-1),
							},
							{
								label: wp.i18n.__('Move down', 'siteorigin-panels'),
								hidden: !supports.moveRow,
								icon: 'down',
								disabled: ri === rowCount - 1,
								run: () => move(1),
							},
							{
								label: wp.i18n.__('Move row to…', 'siteorigin-panels'),
								hidden: !supports.moveRow,
								icon: 'row',
								disabled: rowCount < 2 && !hasOtherLayouts,
								run: () => host.current.moveRow(ri),
							},
							{
								label: duplicateLabel,
								hidden: !commands.duplicate,
								icon: 'copy',
								run: duplicate,
							},
							{
								label: wp.i18n.__('Copy row', 'siteorigin-panels'),
								icon: 'copy',
								run: () => host.current.copy(ri),
							},
							{
								label: wp.i18n.__('Paste below', 'siteorigin-panels'),
								hidden: !supports.addRow,
								icon: 'paste',
								run: () =>
									host.current.paste({
										...first,
										position: row.columns[0]?.widgets.length || 0,
									}),
							},
							{
								label: wp.i18n.__('Add row below…', 'siteorigin-panels'),
								hidden: !supports.addRow,
								icon: 'add',
								run: () => host.current.addRow(ri + 1),
							},
							{
								label: wp.i18n.__('Delete row', 'siteorigin-panels'),
								hidden: !commands.remove,
								icon: 'remove',
								destructive: true,
								run: () =>
									host.current.remove(name, () =>
										host.current.apply(
											rowDelete(host.current.page, ri),
											wp.i18n.__('Delete row', 'siteorigin-panels'),
										),
									),
							},
						]}
					/>
					{supports.editRow && (
						<Tool
							className="sop-row-edit"
							icon="edit"
							label={sprintf(wp.i18n.__('Edit %s', 'siteorigin-panels'), name)}
							onClick={menu}
						/>
					)}
					{supports.moveRow && (
						<Tool
							icon="drag"
							className="sop-handle so-row-move"
							label={sprintf(wp.i18n.__('Move %s', 'siteorigin-panels'), name)}
							aria-keyshortcuts="ArrowUp ArrowDown"
							title={wp.i18n.__(
								'Drag or use the up and down arrow keys',
								'siteorigin-panels',
							)}
							disabled={rowCount === 1 && !hasOtherLayouts}
							onClick={(event) =>
								host.current.reorder.activate(event, () => host.current.moveRow(ri))
							}
							onPointerDown={(event) =>
								host.current.reorder.start(event, { kind: 'row', index: ri })
							}
							onKeyDownCapture={(event) => moveKey(event, move)}
						/>
					)}
				</div>
			</div>
			{!count ? (
				supports.editRow && (
					<Button onClick={menu}>{wp.i18n.__('Add columns', 'siteorigin-panels')}</Button>
				)
			) : (
				<div
					onFocusCapture={(event) => {
						if ((event.target as HTMLElement).classList.contains('sop-divider'))
							keepDivider(source.key);
					}}
					onBlurCapture={(event) => {
						if ((event.target as HTMLElement).classList.contains('sop-divider'))
							keepDivider('');
					}}
					className={'sop-columns so-cells' + (crowded ? ' sop-columns--wrapped' : '')}
					style={{
						gridTemplateColumns: crowded
							? undefined
							: widths
									.map((value) => `minmax(${minimum}px,${value}fr)`)
									.join(` ${dividerWidth}px `),
					}}
				>
					{row.columns.map((column, ci) => {
						const addr = { row: ri, column: ci };
						const current = activeColumn === ci;
						const cellNotice = indicator(description + column.key, column.fields.style);
						const action = sprintf(
							wp.i18n.__('Edit %s styles', 'siteorigin-panels'),
							columnName(ci),
						);
						return (
							<wp.element.Fragment key={column.key}>
								<div
									role="group"
									aria-label={columnName(ci)}
									data-so-column-index={ci}
									data-so-focus-key={column.key}
									data-so-menu="cell"
									className={
										'sop-column cell' +
										(cellNotice ? ' so-hidden-cell' : '') +
										(current ? ' is-current' : '')
									}
									onFocus={() => !current && host.current.choose(column.key)}
									onPointerDown={() =>
										!current && host.current.choose(column.key)
									}
								>
									<div className="sop-widget-list">
										{column.widgets.map((_, position) =>
											widgetCard({ ...addr, position }),
										)}
									</div>
									<div className="sop-column-head">
										{cellNotice?.description}
										<Button
											tone="plain"
											disabled={!supports.editRow}
											onClick={() => host.current.editColumn(addr)}
											aria-describedby={cellNotice?.id}
											title={cellNotice?.title(action) ?? action}
										>
											<span className="sop-sr-only">{action}</span>
											{crowded && (
												<span
													className="sop-column-number"
													aria-hidden="true"
												>
													{columnName(ci)} ·{' '}
												</span>
											)}
											<span className="sop-column-width">
												{percentage(widths[ci])}%
											</span>
											{cellNotice?.icon ??
												(supports.editRow && (
													<Icon name="style" size={14} />
												))}
										</Button>
										{(supports.addWidget || supports.editRow) && (
											<Actions
												subject={addr}
												add={
													supports.addWidget
														? (id) =>
																host.current.addWidget(
																	{
																		...addr,
																		position:
																			column.widgets.length,
																	},
																	id,
																)
														: undefined
												}
												label={sprintf(
													wp.i18n.__(
														'%1$s, %2$s actions',
														'siteorigin-panels',
													),
													name,
													columnName(ci),
												)}
												actions={() => columnActions(addr)}
											/>
										)}
									</div>
									{supports.addWidget && (
										<Button
											tone="subtle"
											className={
												'sop-add-widget' +
												(column.widgets.length
													? ''
													: ' sop-add-widget--empty')
											}
											icon="add"
											onClick={() =>
												host.current.addWidget({
													...addr,
													position: column.widgets.length,
												})
											}
											label={sprintf(
												wp.i18n.__(
													'Add widget to %1$s, %2$s',
													'siteorigin-panels',
												),
												name,
												columnName(ci),
											)}
										>
											<span>
												{wp.i18n.__('Add widget', 'siteorigin-panels')}
											</span>
										</Button>
									)}
								</div>
								{!crowded &&
									ci < count - 1 &&
									(!supports.editRow ? (
										<span aria-hidden="true" className="sop-divider" />
									) : (
										<Divider
											row={row}
											index={ci}
											onDraft={setDraft}
											onChange={(updated) =>
												host.current.apply(
													rowEdit(host.current.page, ri, updated),
													wp.i18n.__(
														'Resize columns',
														'siteorigin-panels',
													),
													'resize-' + row.key + '-' + ci,
												)
											}
										/>
									))}
							</wp.element.Fragment>
						);
					})}
				</div>
			)}
		</div>
	);
});
