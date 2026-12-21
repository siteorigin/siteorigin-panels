import { editable, rowCommands, type Supports } from './supports.ts';
import { visibility } from './audience.ts';
import { columnCounts, initialRow } from './presets.ts';
import {
	className,
	config,
	legacy,
	label,
	rowColor,
	widgetDefinition,
	widgetSubtitle,
	widgetTitle,
} from './config.ts';
import { useReorder, type SiblingDrag } from './drag.ts';
import {
	bool,
	cloneColumn,
	cloneRow,
	cloneWidget,
	columnAt,
	columnDelete,
	columnInsert,
	newRow,
	rowDelete,
	rowEdit,
	rowInsert,
	rowMove,
	sameColumn,
	string,
	weights,
	widgetAt,
	widgetDelete,
	widgetInsert,
	widgetMove,
	type Address,
	type Column,
	type Page,
	type Row,
	type Target,
	type Widget,
} from './layout.ts';
import { Divider, percentage, RatioPicture } from './row.tsx';
import { Button, Icon, Tool, columnName, rowName } from './ui.tsx';
import { Actions, type MenuAction } from './menu.tsx';
import { WidgetIcon } from './widget.tsx';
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
	container: React.MutableRefObject<HTMLDivElement | null>;
	supports: Supports;
	hasOtherLayouts: boolean;
	siblings?: SiblingDrag;
	page: Page;
	apply: (page: Page, label: string, group?: string) => void;
	editRow: (index?: number, styles?: boolean) => void;
	editColumn: (target: Address) => void;
	editWidget: (target: Target, styles?: boolean) => void;
	addWidget: (target?: Target, name?: string) => void;
	moveWidget: (target: Target, to?: Target) => void;
	moveColumn: (target: Address) => void;
	moveRow: (index: number) => void;
	copy: (item: Widget | Column | Row) => void;
	paste: (destination: Target) => void;
	remove: (text: string, action: () => void) => void;
	active?: Address;
	choose: (address: Address) => void;
	toggleSelection?: (enabled: boolean) => void;
	fromContent?: () => void;
};

export function Canvas({
	container,
	supports,
	hasOtherLayouts,
	siblings,
	page,
	apply,
	editRow,
	editColumn,
	addWidget,
	editWidget,
	moveWidget,
	moveColumn,
	moveRow,
	copy,
	paste,
	remove,
	active,
	choose,
	toggleSelection,
	fromContent,
}: Props) {
	const reorder = useReorder(page, apply, moveWidget, toggleSelection, siblings);
	const [draft, setDraft] = useState<Row | null>(null);
	const [description] = useState(() => 'sop-rules-' + ++boardSequence + '-');
	const [width, updateWidth] = useState(0);
	const [resizing, keepDivider] = useState('');
	const populated = page.rows.length > 0;
	useLayoutEffect(() => {
		const grid = container.current;
		if (!grid) return;
		const host = grid.ownerDocument.defaultView || window;
		const style = host.getComputedStyle(grid);
		let measured = Math.floor(
			grid.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight),
		);
		updateWidth(measured);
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
					updateWidth(measured);
				});
		});
		observer.observe(grid);
		return () => {
			observer.disconnect();
			host.cancelAnimationFrame(frame);
		};
	}, [populated]);
	if (!populated) {
		if (!supports.addRow)
			return (
				<div className="sop-empty">
					{wp.i18n.__('No rows in this template.', 'siteorigin-panels')}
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
					<Button tone="plain" onClick={() => editRow()}>
						{wp.i18n.__('Custom row', 'siteorigin-panels')}
					</Button>
					{fromContent && (
						<Button tone="plain" icon="convert" onClick={fromContent}>
							{wp.i18n.__('Use existing content', 'siteorigin-panels')}
						</Button>
					)}
				</div>
			</div>
		);
	}

	function columnActions(addr: Address): MenuAction[] {
		const column = columnAt(page, addr);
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
				run: () => addWidget(end),
			},
			{
				label: wp.i18n.__('Column styles', 'siteorigin-panels'),
				hidden: !supports.editRow,
				icon: 'style',
				run: () => editColumn(addr),
			},
			{
				label: wp.i18n.__('Move column…', 'siteorigin-panels'),
				hidden: !canChange || (populated && !supports.moveWidget),
				icon: 'row',
				run: () => moveColumn(addr),
			},
			{
				label: wp.i18n.__('Duplicate column', 'siteorigin-panels'),
				hidden: !canChange || (populated && !supports.addWidget),
				icon: 'copy',
				run: () =>
					apply(
						columnInsert(
							page,
							{ ...addr, column: addr.column + 1 },
							cloneColumn(column),
						),
						wp.i18n.__('Duplicate column', 'siteorigin-panels'),
					),
			},
			{
				label: wp.i18n.__('Copy column', 'siteorigin-panels'),
				icon: 'copy',
				run: () => copy(column),
			},
			{
				label: wp.i18n.__('Paste', 'siteorigin-panels'),
				hidden: !supports.addWidget,
				icon: 'paste',
				run: () => paste(end),
			},
			{
				label: wp.i18n.__('Delete column', 'siteorigin-panels'),
				hidden:
					!canChange ||
					(populated && !supports.deleteWidget) ||
					page.rows[addr.row].columns.length === 1,
				icon: 'remove',
				destructive: true,
				run: () =>
					remove(
						populated
							? sprintf(
									wp.i18n.__('%s and all its widgets', 'siteorigin-panels'),
									name,
								)
							: name,
						() =>
							apply(
								columnDelete(page, addr),
								wp.i18n.__('Delete column', 'siteorigin-panels'),
							),
					),
			},
		];
	}

	function widgetCard(target: Target) {
		const widget = widgetAt(page, target);
		const col = columnAt(page, target);
		const title = widgetTitle(widget);
		const subtitle = widgetSubtitle(widget);
		const name = className(widget.info.class);
		const missing =
			!widgetDefinition(name) &&
			!string(config.historicWidgets?.[name]) &&
			!window.SiteOriginWidgets?.hasWidget(name);
		const detail = missing ? wp.i18n.__('Widget unavailable', 'siteorigin-panels') : subtitle;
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
				apply(
					widgetMove(page, target, { ...target, position }),
					wp.i18n.__('Move widget', 'siteorigin-panels'),
				);
		};
		const after = { ...target, position: target.position + 1 };
		const duplicateLabel = wp.i18n.__('Duplicate widget', 'siteorigin-panels');
		const duplicate = () =>
			apply(widgetInsert(page, after, cloneWidget(widget)), duplicateLabel);
		return (
			<div
				key={widget.key}
				className={
					'sop-card so-widget' +
					(missing ? ' sop-card--unavailable' : '') +
					(notice ? ' so-hidden-widget' : '')
				}
				data-so-widget-index={target.position}
				data-so-menu="widget"
			>
				{movable && (
					<Tool
						icon="drag"
						className="sop-handle"
						label={sprintf(wp.i18n.__('Move %s', 'siteorigin-panels'), title)}
						onPointerDown={(event) =>
							reorder.start(event, { kind: 'widget', from: target })
						}
						onKeyDown={(event) => {
							if (event.key !== 'ArrowUp' && event.key !== 'ArrowDown') return;
							event.preventDefault();
							event.stopPropagation();
							move(event.key === 'ArrowUp' ? -1 : 1);
						}}
						onClick={(event) => reorder.activate(event, () => moveWidget(target))}
					/>
				)}
				{notice?.description}
				<button
					type="button"
					className="sop-card-main"
					disabled={locked}
					aria-describedby={notice?.id}
					title={notice?.title(action) ?? action}
					onClick={() => editWidget(target)}
				>
					<span className="sop-sr-only">
						{locked
							? wp.i18n.__('Read-only widget', 'siteorigin-panels')
							: wp.i18n.__('Edit widget', 'siteorigin-panels')}
					</span>
					{notice?.icon ?? <WidgetIcon name={name} />}
					<span className="sop-card-text">
						<strong>{title}</strong>
						{detail && <small>{detail}</small>}
					</span>
					{locked && <Icon name="lock" size={14} />}
				</button>
				{supports.addWidget && !locked && (
					<Tool
						className="sop-duplicate"
						icon="copy"
						label={[duplicateLabel, title].join(' · ')}
						onClick={duplicate}
					/>
				)}
				<Actions
					page={page}
					apply={apply}
					subject={target}
					add={supports.addWidget ? (id) => addWidget(after, id) : undefined}
					label={sprintf(wp.i18n.__('%s actions', 'siteorigin-panels'), title)}
					actions={[
						{
							label: wp.i18n.__('Edit widget', 'siteorigin-panels'),
							hidden: locked,
							icon: 'edit',
							run: () => editWidget(target),
						},
						{
							label: wp.i18n.__('Widget styles', 'siteorigin-panels'),
							hidden: locked || !supports.addWidget,
							icon: 'style',
							disabled: locked,
							run: () => editWidget(target, true),
						},
						{
							label: wp.i18n.__('Move to…', 'siteorigin-panels'),
							hidden: !movable,
							icon: 'row',
							run: () => moveWidget(target),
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
							run: () => copy(widget),
						},
						{
							label: wp.i18n.__('Paste below', 'siteorigin-panels'),
							hidden: !supports.addWidget,
							icon: 'paste',
							run: () => paste(after),
						},
						{
							label: wp.i18n.__('Delete widget', 'siteorigin-panels'),
							hidden: !supports.deleteWidget || bool(widget.info.read_only),
							icon: 'remove',
							destructive: true,
							disabled: locked,
							run: () =>
								remove(title, () =>
									apply(
										widgetDelete(page, target),
										wp.i18n.__('Delete widget', 'siteorigin-panels'),
									),
								),
						},
					]}
				/>
			</div>
		);
	}

	return (
		<div data-so-grid="" ref={container} className="sop-grid">
			{page.rows.map((source, ri) => {
				const row = draft?.key === source.key ? draft : source;
				const name = rowName(ri, row.fields.label);
				const widths = weights(row);
				const count = row.columns.length;
				// A card and its actions need a usable minimum width. Keep all
				// columns, but wrap the editor when the saved proportions would
				// push controls outside the board. Use the settled weights while
				// dragging so a divider cannot disappear mid-gesture.
				const available = width - 26 - 12 * (count - 1);
				const crowded =
					count > 1 &&
					(width < 430 ||
						available < 122 * count ||
						(resizing !== source.key &&
							weights(source).some((value) => value * available < 122)));
				const menu = () => editRow(ri);
				const commands = rowCommands(row, supports);
				const duplicateLabel = wp.i18n.__('Duplicate row', 'siteorigin-panels');
				const duplicate = () =>
					apply(rowInsert(page, ri + 1, cloneRow(row)), duplicateLabel);
				const move = (step: number) => {
					if (ri + step >= 0 && ri + step < page.rows.length)
						apply(
							rowMove(page, ri, ri + step),
							wp.i18n.__('Move row', 'siteorigin-panels'),
						);
				};
				const first = { row: ri, column: 0 };
				const rowStyle = rowColor(row.fields.color_label);
				const notice = indicator(description + row.key, row.fields.style);
				return (
					<div
						key={row.key}
						className={
							'sop-row so-row' +
							(rowStyle ? ' sop-row--colored' : '') +
							(notice ? ' so-hidden-row' : '')
						}
						data-so-row-index={ri}
						data-so-menu="row"
						role="group"
						aria-label={name}
						style={rowStyle as React.CSSProperties}
					>
						<div className="sop-row-heading">
							<div className="sop-row-name">
								{supports.moveRow && (
									<Tool
										icon="drag"
										className="sop-handle so-row-move"
										label={sprintf(
											wp.i18n.__('Move %s', 'siteorigin-panels'),
											name,
										)}
										title={wp.i18n.__(
											'Drag or use the up and down arrow keys',
											'siteorigin-panels',
										)}
										disabled={page.rows.length === 1 && !hasOtherLayouts}
										onClick={(event) =>
											reorder.activate(event, () => moveRow(ri))
										}
										onPointerDown={(event) =>
											reorder.start(event, { kind: 'row', index: ri })
										}
										onKeyDown={(event) => {
											if (
												event.key !== 'ArrowUp' &&
												event.key !== 'ArrowDown'
											)
												return;
											event.preventDefault();
											event.stopPropagation();
											move(event.key === 'ArrowUp' ? -1 : 1);
										}}
									/>
								)}
								{notice?.description}
								<Button
									disabled={!supports.editRow}
									tone="plain"
									className="sop-row-label"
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
									<>
										<Tool
											icon="edit"
											label={sprintf(
												wp.i18n.__('Edit %s', 'siteorigin-panels'),
												name,
											)}
											onClick={menu}
										/>
										<Tool
											icon="style"
											label={sprintf(
												wp.i18n.__('Styles for %s', 'siteorigin-panels'),
												name,
											)}
											onClick={() => editRow(ri, true)}
										/>
									</>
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
									page={page}
									apply={apply}
									subject={ri}
									label={sprintf(
										wp.i18n.__('%s actions', 'siteorigin-panels'),
										name,
									)}
									actions={[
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
											disabled: ri === page.rows.length - 1,
											run: () => move(1),
										},
										{
											label: wp.i18n.__('Move row to…', 'siteorigin-panels'),
											hidden: !supports.moveRow,
											icon: 'row',
											disabled: page.rows.length < 2 && !hasOtherLayouts,
											run: () => moveRow(ri),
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
											run: () => copy(row),
										},
										{
											label: wp.i18n.__('Paste below', 'siteorigin-panels'),
											hidden: !supports.addRow,
											icon: 'paste',
											run: () =>
												paste({
													...first,
													position: row.columns[0]?.widgets.length || 0,
												}),
										},
										{
											label: wp.i18n.__('Delete row', 'siteorigin-panels'),
											hidden: !commands.remove,
											icon: 'remove',
											destructive: true,
											run: () =>
												remove(name, () =>
													apply(
														rowDelete(page, ri),
														wp.i18n.__(
															'Delete row',
															'siteorigin-panels',
														),
													),
												),
										},
									]}
								/>
							</div>
						</div>
						{!count ? (
							supports.editRow && (
								<Button onClick={menu}>
									{wp.i18n.__('Add columns', 'siteorigin-panels')}
								</Button>
							)
						) : (
							<div
								onFocusCapture={(event) => {
									if (
										(event.target as HTMLElement).classList.contains(
											'sop-divider',
										)
									)
										keepDivider(source.key);
								}}
								onBlurCapture={(event) => {
									if (
										(event.target as HTMLElement).classList.contains(
											'sop-divider',
										)
									)
										keepDivider('');
								}}
								className={
									'sop-columns so-cells' +
									(crowded ? ' sop-columns--wrapped' : '')
								}
								style={{
									gridTemplateColumns: crowded
										? undefined
										: widths
												.map((value) => 'minmax(122px,' + value + 'fr)')
												.join(' 12px '),
								}}
							>
								{row.columns.map((column, ci) => {
									const addr = { row: ri, column: ci };
									const current = active && sameColumn(addr, active);
									const cellNotice = indicator(
										description + column.key,
										column.fields.style,
									);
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
												data-so-menu="cell"
												className={
													'sop-column cell' +
													(cellNotice ? ' so-hidden-cell' : '') +
													(current ? ' is-current' : '')
												}
												onFocus={() => choose(addr)}
												onPointerDown={() => choose(addr)}
											>
												<div className="sop-column-head">
													{cellNotice?.description}
													<Button
														tone="plain"
														disabled={!supports.editRow}
														onClick={() => editColumn(addr)}
														aria-describedby={cellNotice?.id}
														title={cellNotice?.title(action) ?? action}
													>
														<span className="sop-sr-only">
															{action}
														</span>
														{crowded && (
															<span
																className="sop-column-number"
																aria-hidden="true"
															>
																{columnName(ci)} ·{' '}
															</span>
														)}
														<span>{percentage(widths[ci])}%</span>
														{cellNotice?.icon ??
															(supports.editRow && (
																<Icon name="style" size={14} />
															))}
													</Button>
													{(supports.addWidget || supports.editRow) && (
														<Actions
															page={page}
															apply={apply}
															subject={addr}
															add={
																supports.addWidget
																	? (id) =>
																			addWidget(
																				{
																					...addr,
																					position:
																						column
																							.widgets
																							.length,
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
															actions={columnActions(addr)}
														/>
													)}
												</div>
												<div className="sop-widget-list">
													{column.widgets.map((_, position) =>
														widgetCard({ ...addr, position }),
													)}
												</div>
												{supports.addWidget && (
													<Button
														tone="subtle"
														className="sop-add-widget"
														icon="add"
														onClick={() =>
															addWidget({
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
															{wp.i18n.__(
																'Add widget',
																'siteorigin-panels',
															)}
														</span>
													</Button>
												)}
											</div>
											{!crowded &&
												ci < count - 1 &&
												(!supports.editRow ? (
													<span
														aria-hidden="true"
														className="sop-divider"
													/>
												) : (
													<Divider
														row={row}
														index={ci}
														onDraft={setDraft}
														onChange={(updated) =>
															apply(
																rowEdit(page, ri, updated),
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
			})}
			{supports.addRow && (
				<Button className="sop-insert-row" icon="add" onClick={() => editRow()}>
					{wp.i18n.__('Add row', 'siteorigin-panels')}
				</Button>
			)}
		</div>
	);
}
