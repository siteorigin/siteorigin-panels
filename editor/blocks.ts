import { carriesWrapper, make, only, wrapperFields, type Block } from './block-data.ts';
import { blockAudience, inheritedAudience, restrictedLayout } from './audience.ts';
import { asChild, hiddenInRow } from './nested.ts';
import { standalone, convertWidget } from './block-widgets.ts';
import type { Attachments } from './block-media.ts';
import { alignment, inheritedAlignment, nativeStyles, portableStyle } from './block-styles.ts';
import { layoutEditingMode, permissions } from './supports.ts';
import { blockName, layoutClass, config } from './config.ts';
import { entityOrders, orderForRecord } from './block-order.ts';
import { copyOrder } from './copy-order.ts';
import {
	createWidget,
	encodedLike,
	detached,
	emptyPage,
	fields,
	hasLayoutSettings,
	newRow,
	readStored,
	record,
	portable,
	string,
	weights,
	write,
	type Data,
	type Page,
	type Row,
	type Widget,
} from './layout.ts';

/** Keep extension-owned document settings with their original renderer.
 * The old save signature cannot describe a newly converted layout. */
export function canMakeGroup(page: Page, attributes: Data) {
	return (
		!hasLayoutSettings(page) &&
		only(
			attributes,
			'panelsData',
			'soLayoutOrder',
			'builder_id',
			'contentPreview',
			'soFallback',
			...wrapperFields,
		) &&
		carriesWrapper(attributes, wp.blocks.getBlockType('core/group')?.attributes, true)
	);
}

// Gutenberg checks the insertion point of the outer Group. Check the
// descendants too, including the contents of a saved Block widget.
export function conversionSupport(store = wp.data?.select?.('core/block-editor')) {
	const allowed = store?.getSettings?.()?.allowedBlockTypes;
	const enabled = (name: string) =>
		name !== 'core/missing' &&
		allowed !== false &&
		(!Array.isArray(allowed) || allowed.includes(name)) &&
		!!wp.blocks.getBlockType(name);
	const accepts = (block: Block): boolean =>
		enabled(block.name) && block.innerBlocks.every(accepts);
	return {
		grid: ['core/group', 'core/columns', 'core/column'].every(enabled),
		accepts,
	};
}

// A Columns block can display the row label in List View. Its editor
// metadata also carries the palette choice and the original ratio preset
// independently of the widths, which Gutenberg rounds for display.
const rowOptions = ['color_label', 'ratio', 'ratio_direction'];
function rowMetadata(source: Data) {
	const metadata: Data = {};
	if (source.label) metadata.name = source.label;
	const options: Data = {};
	for (const key of rowOptions)
		if (source[key] !== undefined) options[key] = detached(source[key]);
	if (Object.keys(options).length) metadata.siteoriginPanelsRow = options;
	return Object.keys(metadata).length ? metadata : undefined;
}

function convertRows(
	page: Page,
	depth: number,
	accepts: (block: Block) => boolean,
	attachments?: Attachments,
): Block[] {
	// A nested Layout Builder with additional settings must remain a
	// complete widget, including its builder ID and the original instance.
	if (depth && hasLayoutSettings(page)) return [];
	return page.rows.map((row) => {
		const metadata = rowMetadata(row.fields);
		if (
			!row.columns.length ||
			hiddenInRow(row) ||
			(metadata && !wp.blocks.getBlockType('core/columns')?.attributes?.metadata) ||
			!only(row.fields, 'cells', 'style', 'label', ...rowOptions) ||
			!portableStyle(row.fields.style, 'row') ||
			row.columns.some(
				(column) =>
					!only(column.fields, 'grid', 'index', 'weight', 'style') ||
					!portableStyle(column.fields.style, 'column'),
			)
		)
			return make(blockName, { panelsData: detached(portable({ ...page, rows: [row] })) });
		const sizes = weights(row);
		const style = fields(row.fields.style);
		const columns = row.columns.map((column, i) => {
			const children = column.widgets.flatMap((widget) => {
				const nested = (data: unknown) =>
					convertRows(
						readStored(data, widget.nestedOrder),
						depth + 1,
						accepts,
						attachments,
					);
				let inner: Block[];
				try {
					inner = convertWidget(widget, depth < 10 ? nested : undefined, attachments);
					if (!inner.length || !inner.every(accepts)) return [standalone(widget)];
				} catch {
					// Older WordPress versions throw when creating a block whose
					// registration was removed. Keep all of this widget's fields.
					return [standalone(widget)];
				}
				const attrs = nativeStyles(fields(widget.info.style));
				if (widget.info.label) attrs.metadata = { name: widget.info.label };
				if (!Object.keys(attrs).length) return inner;
				const wrapper = make('core/group', attrs, inner);
				if (Object.keys(attrs).some((key) => wrapper.attributes[key] === undefined))
					return [standalone(widget)];
				return [wrapper];
			});
			const cell = fields(column.fields.style);
			const attrs = nativeStyles(cell);
			if (style.cell_class)
				attrs.className = [style.cell_class, attrs.className].filter(Boolean).join(' ');
			const align = alignment(cell.vertical_alignment);
			if (align) attrs.verticalAlignment = align;
			if (row.columns.length > 1) attrs.width = Math.round(sizes[i] * 10000) / 100 + '%';
			return make('core/column', attrs, children);
		});
		const attrs = nativeStyles(style);
		if (metadata) attrs.metadata = metadata;
		if (style.row_stretch === 'full-width-stretch') attrs.align = 'full';
		if (style.collapse_behaviour === 'no_collapse') attrs.isStackedOnMobile = false;
		const align = alignment(style.cell_alignment);
		if (align) attrs.verticalAlignment = align;
		return make('core/columns', attrs, columns);
	});
}

// Presentation settings belong to the whole layout, including when its
// content becomes core columns. Keep them on the new outer block.
function sharedAttributes(source: Data) {
	const attrs: Data = {};
	for (const key of wrapperFields)
		if (source[key] !== undefined) attrs[key] = detached(source[key]);
	return attrs;
}
function restrictedBlock(id: string) {
	const blocks = wp.data.select('core/block-editor');
	return layoutEditingMode(blocks, id) !== 'default' || inheritedAudience(blocks, id);
}
// WordPress 5.9 calls transform() directly even when isMatch() rejected
// the current block. Its second argument is the inner-block list. Match
// the exact attributes object to find this block without confusing copies.
function restrictedByAttributes(attributes: Data) {
	const blocks = wp.data?.select?.('core/block-editor');
	if (!blocks?.getBlockParents || !attributes.panelsData) return false;
	const ids = blocks.getBlocksByName?.(blockName) ?? blocks.getClientIdsWithDescendants?.() ?? [];
	return ids.some(
		(id: string) => blocks.getBlockAttributes?.(id) === attributes && restrictedBlock(id),
	);
}
export function asGroup(
	page: Page,
	attributes: Data = {},
	attachments?: Attachments,
	support = conversionSupport(),
): Block {
	// Public callers can bypass the transform picker. A restricted layout
	// must remain a dynamic block even when the rule provider is disabled.
	const data = write(page);
	const original = () => make(blockName, detached({ ...attributes, panelsData: data }));
	if (
		!support.grid ||
		!canMakeGroup(page, attributes) ||
		restrictedLayout(data, blockAudience(attributes)) ||
		restrictedByAttributes(attributes)
	)
		return original();
	// An older Group schema may have nowhere to store these settings.
	// Keep the original block until that schema is registered again.
	if (
		attributes.siteoriginPremium !== undefined &&
		!wp.blocks.getBlockType('core/group')?.attributes?.siteoriginPremium
	) {
		const layout = original();
		return support.accepts(layout) ? make('core/group', {}, [layout]) : layout;
	}
	const rows = convertRows(page, 0, support.accepts, attachments);
	// Even a child Layout may be unavailable on a page with new restrictions.
	if (!rows.every(support.accepts)) return original();
	return make('core/group', sharedAttributes(attributes), rows);
}

function fromBlock(block: Block): Widget {
	const attrs = block.attributes;
	if (
		block.name.startsWith('sowb/') &&
		attrs.widgetClass &&
		attrs.widgetData &&
		only(
			attrs,
			'widgetClass',
			'widgetData',
			'sowVersion',
			'sowFallbackHash',
			'fallback',
			'widgetMarkup',
			'widgetIcons',
		)
	)
		return createWidget(string(attrs.widgetClass), fields(attrs.widgetData));
	if (
		block.name === blockName &&
		attrs.panelsData &&
		only(attrs, 'panelsData', 'soLayoutOrder', 'contentPreview', 'soFallback')
	) {
		try {
			const order = copyOrder(attrs.panelsData, attrs.soLayoutOrder);
			const page = readStored(attrs.panelsData, order);
			// A non-native widget isolated during conversion still belongs to
			// its original column. Avoid adding an unnecessary nested editor.
			const row = page.rows[0];
			const column = row?.columns[0];
			if (
				page.rows.length === 1 &&
				row.columns.length === 1 &&
				column.widgets.length === 1 &&
				only(row.fields, 'cells', 'style') &&
				only(fields(row.fields.style)) &&
				only(column.fields, 'weight', 'grid', 'index', 'style') &&
				only(fields(column.fields.style)) &&
				!hasLayoutSettings(page)
			)
				return column.widgets[0];
			const child = page.original && asChild(order ? portable(page) : page.original);
			return createWidget(layoutClass, {
				panels_data:
					child && child !== page.original
						? encodedLike(attrs.panelsData, child)
						: attrs.panelsData,
			});
		} catch {
			/* Keep unrecognized block data intact below. */
		}
	}
	// Preserve all serialized core attributes, including bindings, in the
	// standard block widget instead of guessing how to rebuild them.
	return createWidget('WP_Widget_Block', { content: wp.blocks.serialize([block]) });
}

function fromColumns(block: Block): Row | undefined {
	const attrs = block.attributes;
	if (block.name !== 'core/columns' || !block.innerBlocks.length || block.innerBlocks.length > 32)
		return;
	const metadata = fields(attrs.metadata);
	const options = metadata.siteoriginPanelsRow;
	if (
		!only(
			attrs,
			'metadata',
			'isStackedOnMobile',
			'verticalAlignment',
			'className',
			'anchor',
			'align',
		) ||
		!only(metadata, 'name', 'siteoriginPanelsRow') ||
		(options !== undefined && (!record(options) || !only(options, ...rowOptions))) ||
		(attrs.align !== undefined && attrs.align !== 'full') ||
		(attrs.verticalAlignment && !inheritedAlignment(attrs.verticalAlignment))
	)
		return;
	const widths: number[] = [];
	for (const child of block.innerBlocks) {
		const cell = child.attributes;
		if (
			child.name !== 'core/column' ||
			!only(cell, 'width', 'verticalAlignment', 'className', 'anchor') ||
			(cell.verticalAlignment && !inheritedAlignment(cell.verticalAlignment))
		)
			return;
		const width = string(cell.width);
		if (!width) {
			widths.push(0);
			continue;
		}
		if (!/^\d+(?:\.\d+)?%$/.test(width) || !(Number.parseFloat(width) > 0)) return;
		widths.push(Number.parseFloat(width) / 100);
	}
	const unset = widths.filter((n) => n === 0).length;
	const remaining = 1 - widths.reduce((total, x) => total + x, 0);
	// Pixel widths or intentionally unallocated space have no equivalent in
	// the proportional Page Builder grid. Keep the whole block in that case.
	if (unset ? remaining <= 0 : Math.abs(remaining) > 0.001) return;
	const row = newRow(widths.map((width) => width || remaining / unset));
	const style: Data = {};
	if (attrs.anchor) style.id = attrs.anchor;
	if (attrs.className) style.class = attrs.className;
	if (attrs.align === 'full') style.row_stretch = 'full-width-stretch';
	if (attrs.isStackedOnMobile === false) style.collapse_behaviour = 'no_collapse';
	if (attrs.verticalAlignment) style.cell_alignment = inheritedAlignment(attrs.verticalAlignment);
	const label = string(metadata.name);
	return {
		...row,
		fields: { ...fields(options), ...(label ? { label } : {}), style },
		columns: row.columns.map((item, i) => {
			const child = block.innerBlocks[i];
			const cell = child.attributes;
			const style: Data = {};
			if (cell.anchor) style.id = cell.anchor;
			if (cell.className) style.class = cell.className;
			if (cell.verticalAlignment)
				style.vertical_alignment = inheritedAlignment(cell.verticalAlignment);
			return {
				...item,
				fields: { ...item.fields, style },
				widgets: child.innerBlocks.map(fromBlock),
			};
		}),
	};
}

export function fromBlocks(blocks: Block[]): Block {
	const page = emptyPage();
	const wrapper: Data = {};
	const group = blocks.length === 1 && blocks[0].name === 'core/group' ? blocks[0] : undefined;
	if (
		group &&
		group.innerBlocks.length === 1 &&
		(!group.attributes.tagName || group.attributes.tagName === 'div') &&
		only(group.attributes, 'tagName') &&
		group.innerBlocks[0].name === blockName
	)
		return make(blockName, detached(group.innerBlocks[0].attributes));
	if (
		group &&
		group.innerBlocks.length &&
		(!group.attributes.tagName || group.attributes.tagName === 'div') &&
		only(group.attributes, 'tagName', ...wrapperFields) &&
		carriesWrapper(group.attributes, wp.blocks.getBlockType(blockName)?.attributes) &&
		group.innerBlocks.every((block) => block.name === 'core/columns')
	) {
		blocks = group.innerBlocks;
		Object.assign(wrapper, sharedAttributes(group.attributes));
	}
	for (const block of blocks) {
		const columns = fromColumns(block);
		if (columns) page.rows.push(columns);
		else {
			const row = newRow();
			row.columns[0].widgets.push(fromBlock(block));
			page.rows.push(row);
		}
	}
	return make(blockName, { ...wrapper, panelsData: write(page) });
}

export const transforms = {
	to: [
		{
			type: 'block',
			blocks: ['core/group'],
			isMatch: (attributes: Data, block?: { clientId?: string }) => {
				try {
					const page = readStored(attributes.panelsData);
					return (
						permissions(config.builderSupports).revertToEditor &&
						conversionSupport().grid &&
						canMakeGroup(page, attributes) &&
						(!block?.clientId || !restrictedBlock(block.clientId)) &&
						!restrictedLayout(attributes.panelsData, blockAudience(attributes)) &&
						!!page.rows.length
					);
				} catch {
					return false;
				}
			},
			transform: (attributes: Data) =>
				asGroup(
					readStored(
						attributes.panelsData,
						orderForRecord(
							entityOrders(wp.data.select('core/editor'), config),
							-1,
							attributes.builder_id,
							attributes.panelsData,
						) ?? copyOrder(attributes.panelsData, attributes.soLayoutOrder),
					),
					attributes,
				),
		},
	],
	from: [
		'core/columns',
		'core/group',
		'core/paragraph',
		'core/heading',
		'core/image',
		'core/html',
		'core/shortcode',
		'core/buttons',
		'core/list',
		'core/quote',
		'core/cover',
	].map((name) => ({
		type: 'block',
		blocks: [name],
		// WordPress supplies the complete block to this callback, including
		// static HTML, which is absent from the two-argument transform.
		__experimentalConvert: (block: Block) => fromBlocks([block]),
		transform: (attributes: Data, innerBlocks: Block[] = []) =>
			fromBlocks([make(name, attributes, innerBlocks)]),
	})),
};
