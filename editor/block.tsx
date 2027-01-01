import { audienceScope, hasOtherLayouts, otherLayouts } from './block-transfer.ts';
import { boundary, canvasOrders, leavesPatternRule, orderForBlock } from './block-order.ts';
import { comparedContent, revisionIndex, revisionOrder } from './revision-order.ts';
import type { LayoutOrder } from './collections.ts';
import { QuickAdd } from './block-insert.tsx';
import { LayoutCommands } from './block-commands.tsx';
import { useBlockControls } from './clipboard.ts';
import { useOrderedCopy } from './block-copy.ts';
import {
	hasVersionConflict,
	needsPublicationReview,
	needsSaveReview,
	postSaveResult,
	versionMessage,
} from './block-save.ts';
import { ConflictedLayout, LockedBlockBackup, postLockMessage } from './recovery-download.tsx';
import { legacyButtonParagraphs } from './block-fallback.ts';
import { codeEdits, copyOrder, menuAttributes, menuSource, selfContained } from './copy-order.ts';
import { layoutLabel } from './block-label.ts';
import { inMode, layoutEditingMode, permissions, type EditingMode } from './supports.ts';
import { editorView } from './extensions.ts';
import { blockView } from './seo.ts';
import { asGroup, canMakeGroup, conversionSupport, transforms } from './blocks.ts';
import type { Attachments } from './block-media.ts';
import { blockAudience, conditional, inheritedAudience, restrictedLayout } from './audience.ts';
import { Builder, type Commands } from './builder.tsx';
import { blockName, config, display, libraryLabel } from './config.ts';
import { exportStem } from './transfer.ts';
import { EditingContext, layoutPostId, PostContext, postNumber } from './context.ts';
import { bool, fields, readStored, targets, type Data, type Layout, type Page } from './layout.ts';
import { Icon } from './ui.tsx';
import type { ValidationHost } from './validation.ts';

const { useRef, useState } = wp.element;
const { sprintf } = wp.i18n;
type Attributes = Data & {
	panelsData?: Layout | string;
	builder_id?: string;
	contentPreview?: string;
	soFallback?: string;
};
type Edit = {
	isSelected?: boolean;
	context?: { postId?: number | string; postType?: string };
	attributes: Attributes;
	setAttributes: (changes: Partial<Attributes>) => void;
	clientId: string;
	toggleSelection?: (enabled: boolean) => void;
};
function describe(value: unknown, attributes: Attributes) {
	try {
		const page = readStored(value);
		return {
			rows: page.rows.length,
			widgets: targets(page).length,
			portable: canMakeGroup(page, attributes),
		};
	} catch {
		return null;
	}
}

// A revision and the active document can have completely different row
// and widget orders. Use the revision's own WordPress provider, and only
// for read-only previews with historical maps.
function RevisionLayout({ type, ...props }: Edit & { type: string }) {
	const [body] = wp.coreData!.useEntityProp('postType', type, 'content');
	const [revision] = wp.coreData!.useEntityProp('postType', type, 'id');
	const removed = fields(props.attributes.__revisionDiffStatus).status === 'removed';
	const { source, index } = wp.data.useSelect(
		(select: (name: string) => any) => ({
			source: removed
				? comparedContent(
						select('core'),
						select('core/editor').getCurrentPost(),
						type,
						revision,
					)
				: body,
			index: revisionIndex(select('core/block-editor'), props.clientId, removed),
		}),
		[type, revision, body, removed, props.clientId],
	);
	const order = wp.element.useMemo(
		() => revisionOrder(source, index, props.attributes),
		[source, index, props.attributes],
	);
	return <LayoutView {...props} mode="disabled" reviewOrder={order} />;
}

function LayoutBlock(props: Edit) {
	const { clientId, context, attributes } = props;
	const mode = wp.data.useSelect(
		(select: (store: string) => any) => {
			const blocks = select('core/block-editor');
			const state = layoutEditingMode(blocks, clientId);
			if (
				state !== 'disabled' ||
				!blocks.getSettings?.().isPreviewMode ||
				!context?.postType ||
				!context.postId ||
				!wp.coreData?.useEntityProp ||
				boundary(blocks, clientId)
			)
				return state;
			const editor = select('core/editor');
			return editor?.getCurrentPostType?.() === context.postType &&
				postNumber(context.postId) &&
				postNumber(context.postId) === postNumber(editor.getCurrentPostId?.())
				? 'review'
				: state;
		},
		[clientId, context?.postType, context?.postId],
	);
	if (
		mode === 'review' &&
		context?.postType &&
		attributes.panelsData &&
		!selfContained(attributes.panelsData)
	)
		return <RevisionLayout {...props} type={context.postType} />;
	return <LayoutView {...props} mode={mode === 'review' ? 'disabled' : mode} />;
}

function LayoutView({
	attributes,
	setAttributes,
	clientId,
	toggleSelection,
	context,
	isSelected,
	mode,
	reviewOrder,
}: Edit & { mode: EditingMode; reviewOrder?: LayoutOrder }) {
	const registry = wp.data.useRegistry();
	const supports = wp.element.useMemo(
		() => inMode(permissions(config.builderSupports), mode),
		[mode, config.builderSupports],
	);
	// A parent block or editor dialog can already have suspended selection.
	// Only release a pause that this Layout requested in its own registry.
	const selection = wp.element.useMemo(() => {
		if (!toggleSelection) return;
		let paused = false;
		return (enabled: boolean) => {
			if (enabled) {
				if (!paused) return;
				paused = false;
			} else {
				if (paused || registry.select('core/block-editor').isSelectionEnabled?.() === false)
					return;
				paused = true;
			}
			toggleSelection(enabled);
		};
	}, [registry, toggleSelection]);
	const { BlockControls, InspectorControls, useBlockProps } = wp.blockEditor;
	const { Button, ToolbarButton, ToolbarGroup, PanelBody } = wp.components;
	const root = useBlockControls();
	const props = useBlockProps({
		ref: root,
		className: 'siteorigin-panels-layout-block-container',
		contentEditable: false,
	});
	// List View asks the block for a label. The canvas wrapper still uses
	// only the generic title on several releases. Retain core's accessible
	// name and include the identifying label for keyboard navigation.
	const baseName = props['aria-label'];
	const canvasName = wp.element.useMemo(() => {
		const type = wp.blocks.getBlockType(blockName);
		if (!type) return baseName;
		const name = wp.blocks.__experimentalGetBlockLabel?.(type, attributes, 'accessibility');
		if (!name || name === type.title || baseName?.endsWith(name)) return baseName;
		return baseName ? baseName + ' · ' + name : name;
	}, [attributes, baseName]);
	const api = useRef<Commands | null>(null);
	const [lateEdit, setLateEdit] = useState<number>();
	const owner = wp.element.useMemo(
		() => editorView(clientId, api, supports, config.builderType),
		[clientId, supports, config.builderType],
	);
	wp.element.useEffect(() => blockView(clientId, owner), [clientId, owner]);
	const data = attributes.panelsData ?? false;
	const stats = wp.element.useMemo(() => describe(data, attributes), [data, attributes]);
	const protectedContent = wp.element.useMemo(
		() => restrictedLayout(data, blockAudience(attributes)),
		[data, attributes.metadata, attributes.siteoriginPremium],
	);
	const filled = !!stats?.rows;
	const passive =
		mode === 'disabled' ||
		(mode === 'contentOnly' && (!stats?.widgets || !supports.editWidget));
	const [editing, switchEditor] = useState(
		!filled || config.settings['layout-block-default-mode'] === 'edit',
	);
	const editingNow = editing || !filled;
	const activate = () => switchEditor(true);
	const toggle = () => switchEditor(!editingNow);
	function update(layout: Layout, merged = false) {
		// A modal can finish validating after a host changed its edit lock.
		if (passive || layoutEditingMode(registry.select('core/block-editor'), clientId) !== mode)
			return;
		if (canSave && editor?.isPostLocked?.()) setLateEdit(postId);
		// Gutenberg groups consecutive changes to the same attribute as
		// continuous typing. Only repeated steps in one resize should merge.
		if (!merged) controls.__unstableMarkLastChangeAsPersistent?.();
		// Save the new structure synchronously. Previews are read-only and
		// cannot race a post save, autosave, site edit or external undo.
		setAttributes({
			panelsData: layout,
			soLayoutOrder: copyOrder(layout, layoutOrder),
			contentPreview: undefined,
			soFallback: undefined,
		});
	}
	const orders = wp.data.useSelect(
		(select: (store: string) => any) =>
			canvasOrders(select('core/editor'), config, select('core')),
		[config.postId, config.layoutOrders],
	);
	const storedOrder = wp.data.useSelect(
		(select: (store: string) => any) =>
			orderForBlock(
				orders,
				select('core/block-editor'),
				clientId,
				attributes.builder_id,
				select('core'),
				context,
			),
		[clientId, attributes.builder_id, orders, context?.postType, context?.postId],
	);
	const layoutOrder = reviewOrder ?? storedOrder;
	useOrderedCopy(root, clientId, layoutOrder);
	const controls = registry.dispatch('core/block-editor');
	const editor = registry.select('core/editor');
	const current = editor?.getCurrentPostId?.();
	const editorId = postNumber(current);
	const editorType = editor?.getCurrentPostType?.();
	const postId = layoutPostId(
		registry.select('core/block-editor'),
		clientId,
		editorType,
		current,
		context?.postId,
	);
	const actions = registry.dispatch('core/editor');
	const canSave = !!editorId && editorId === postId && !!actions?.savePost;
	const recoverable =
		config.postRoute && config.postId === postId && canSave && !passive && !!stats;
	function copyAudience() {
		const blocks = registry.select('core/block-editor');
		const scope = audienceScope(blocks, clientId);
		if (
			leavesPatternRule(
				registry.select('core/editor'),
				registry.select('core'),
				blocks,
				clientId,
			)
		) {
			scope.push({ disable_widget: true });
		}
		return scope;
	}
	function exportName() {
		// Read at export time. Editing a page title or moving a whole group
		// does not necessarily re-render the Layout block inside it.
		const activeEditor = registry.select('core/editor');
		const active = postNumber(activeEditor?.getCurrentPostId?.());
		const title =
			active && active === postId ? activeEditor.getEditedPostAttribute?.('title') : '';
		const blocks = registry.select('core/block-editor');
		const parents: string[] = blocks.getBlockParents?.(clientId) ?? [];
		const path = [...parents, clientId].map(
			(id, index) =>
				blocks.getBlockOrder?.(index ? parents[index - 1] : '')?.indexOf(id) ?? -1,
		);
		return exportStem(typeof title === 'string' ? display(title) : '', postId, path);
	}
	const widgets =
		(window as Window & { pagenow?: string }).pagenow === 'widgets'
			? registry.dispatch('core/edit-widgets')
			: undefined;
	const validationHost: ValidationHost = widgets?.saveEditedWidgetAreas
		? {
				lock: widgets.lockWidgetSaving,
				unlock: widgets.unlockWidgetSaving,
				save: async () => {
					const areas = registry.select('core/edit-widgets');
					if (
						!registry.select('core/block-editor').getBlock(clientId) ||
						areas.isWidgetSavingLocked?.() ||
						areas.isSavingWidgetAreas?.()
					)
						throw new Error(
							wp.i18n.__(
								'Use WordPress’s Update button to finish saving widgets.',
								'siteorigin-panels',
							),
						);
					await widgets.saveEditedWidgetAreas();
				},
			}
		: {
				lock: actions?.lockPostSaving,
				unlock: actions?.unlockPostSaving,
				save: canSave ? savePost : undefined,
			};
	async function savePost() {
		const blocks = registry.select('core/block-editor');
		// Core releases the temporary widget-validation lock independently
		// of another author's edit lock. An accepted widget may arrive
		// after Heartbeat has saved its last server revision.
		function checkOwner(unavailable = false) {
			const samePage =
				postNumber(editor?.getCurrentPostId?.()) === postId &&
				editor?.getCurrentPostType?.() === editorType &&
				!!blocks.getBlock(clientId);
			if (samePage && editor?.isPostLocked?.()) {
				if (editor.isEditedPostDirty?.()) setLateEdit(postId);
				throw new Error(postLockMessage());
			}
			if (!samePage || unavailable) {
				throw new Error(
					wp.i18n.__(
						'Use WordPress’s page controls to finish saving this post.',
						'siteorigin-panels',
					),
				);
			}
		}
		checkOwner(
			editor?.isPostSavingLocked?.() ||
				editor?.isEditedPostSaveable?.() === false ||
				editor?.isSavingPost?.(),
		);
		if (needsPublicationReview(editor)) {
			throw new Error(
				wp.i18n.__(
					'Your edits are still in the editor. Review the publication date or status in WordPress before saving.',
					'siteorigin-panels',
				),
			);
		}
		if (needsSaveReview(editor, registry.select('core'), blocks)) {
			throw new Error(
				wp.i18n.__(
					'Your edits are still in the editor. Use the WordPress save controls to review and save all changes together.',
					'siteorigin-panels',
				),
			);
		}
		await registry.dispatch('core/editor').savePost();
		checkOwner();
		if (hasVersionConflict(registry.select, postId)) throw new Error(versionMessage());
		const result = postSaveResult(editor, registry.select('core/notices')?.getNotices?.());
		if (result === 'failed')
			throw new Error(
				wp.i18n.__(
					'WordPress could not save this post. Review the page notices and try again.',
					'siteorigin-panels',
				),
			);
		if (result === 'pending' || needsSaveReview(editor, registry.select('core'), blocks))
			throw new Error(
				wp.i18n.__(
					'This post still has unsaved changes. Review your edits and save again.',
					'siteorigin-panels',
				),
			);
	}
	const shared = wp.data.useSelect(
		(select: (store: string) => any) =>
			hasOtherLayouts(select('core/block-editor'), clientId, supports),
		[clientId, supports],
	);
	const canConvert = wp.data.useSelect(
		(select: (store: string) => any) => {
			const blocks = select('core/block-editor');
			const root = blocks.getBlockRootClientId?.(clientId);
			return (
				supports.revertToEditor &&
				!!stats?.portable &&
				!protectedContent &&
				conversionSupport(blocks).grid &&
				!inheritedAudience(blocks, clientId) &&
				blocks.canRemoveBlock?.(clientId) !== false &&
				blocks.canInsertBlockType?.('core/group', root) !== false
			);
		},
		[clientId, supports.revertToEditor, protectedContent, stats?.portable],
	);
	function convert(page: Page, images?: Attachments) {
		// A media lookup can outlive a visibility edit in another control.
		const current = registry.select('core/block-editor');
		if (
			!canConvert ||
			layoutEditingMode(current, clientId) !== 'default' ||
			conditional(blockAudience(current.getBlockAttributes?.(clientId))) ||
			inheritedAudience(current, clientId)
		)
			return;
		const support = conversionSupport(current);
		controls.replaceBlocks(clientId, [asGroup(page, attributes, images, support)]);
	}
	return (
		<div
			{...props}
			aria-label={canvasName}
			data-so-layout-owner={clientId}
			data-so-recovery-post={recoverable ? postId : undefined}
		>
			{stats && !passive && (
				<>
					{isSelected && wp.commands?.useCommand && (
						<LayoutCommands
							clientId={clientId}
							mode={mode}
							supports={supports}
							filled={filled}
							editing={editingNow}
							toggle={toggle}
							api={api}
						/>
					)}
					<BlockControls group="block">
						<ToolbarGroup>
							<ToolbarButton
								icon={<Icon name={editingNow ? 'preview' : 'edit'} size={20} />}
								label={
									editingNow
										? wp.i18n.__('Preview layout', 'siteorigin-panels')
										: wp.i18n.__('Edit layout', 'siteorigin-panels')
								}
								disabled={!filled}
								onClick={toggle}
							/>
							{mode === 'default' && (
								<ToolbarButton
									icon={<Icon name="add" size={20} />}
									label={wp.i18n.__('Add widget', 'siteorigin-panels')}
									disabled={!supports.addWidget}
									onClick={() => api.current?.addWidget()}
								/>
							)}
							{mode === 'default' && (
								<ToolbarButton
									icon={<Icon name="row" size={20} />}
									label={wp.i18n.__('Add row', 'siteorigin-panels')}
									disabled={!supports.addRow}
									onClick={() => api.current?.addRow()}
								/>
							)}
							<ToolbarButton
								icon={<Icon name="expand" size={20} />}
								label={wp.i18n.__('Live editor', 'siteorigin-panels')}
								disabled={!filled || !supports.liveEditor}
								onClick={() => api.current?.openLive()}
							/>
						</ToolbarGroup>
					</BlockControls>
					<InspectorControls>
						<PanelBody
							title={wp.i18n.__('SiteOrigin Layout', 'siteorigin-panels')}
							initialOpen
						>
							<div className="sop sop-stack sop-inspector">
								<p>
									{sprintf(
										wp.i18n._n(
											'%d row',
											'%d rows',
											stats.rows,
											'siteorigin-panels',
										),
										stats.rows,
									)}{' '}
									·{' '}
									{sprintf(
										wp.i18n._n(
											'%d widget',
											'%d widgets',
											stats.widgets,
											'siteorigin-panels',
										),
										stats.widgets,
									)}
								</p>
								<Button variant="primary" disabled={!filled} onClick={toggle}>
									{editingNow
										? wp.i18n.__('Preview layout', 'siteorigin-panels')
										: wp.i18n.__('Edit layout', 'siteorigin-panels')}
								</Button>
								{mode === 'default' && (
									<Button
										variant="secondary"
										disabled={!supports.prebuilt}
										onClick={() => api.current?.showLibrary()}
									>
										{libraryLabel()}
									</Button>
								)}
								<Button
									variant="secondary"
									disabled={!supports.history}
									onClick={() => api.current?.showHistory()}
								>
									{wp.i18n.__('Layout history', 'siteorigin-panels')}
								</Button>
								<Button
									variant="secondary"
									disabled={!filled || !supports.liveEditor}
									onClick={() => api.current?.openLive()}
								>
									{wp.i18n.__('Open live editor', 'siteorigin-panels')}
								</Button>
								{mode === 'default' && (
									<Button
										variant="tertiary"
										disabled={!filled || !canConvert}
										onClick={() => api.current?.convert()}
									>
										{wp.i18n.__(
											'Convert to WordPress blocks',
											'siteorigin-panels',
										)}
									</Button>
								)}
							</div>
						</PanelBody>
					</InspectorControls>
				</>
			)}
			<PostContext.Provider value={postId}>
				{lateEdit === postId && (
					<LockedBlockBackup
						postId={postId}
						clear={() => setLateEdit(undefined)}
						source={() => api.current?.getData()}
						order={layoutOrder}
						audience={copyAudience}
					/>
				)}
				<EditingContext.Provider value={mode}>
					<Builder
						key={mode}
						recovery={
							recoverable && (
								<ConflictedLayout
									postId={postId}
									clientId={clientId}
									caption={canvasName}
									source={() => api.current?.getData()}
									order={layoutOrder}
									audience={copyAudience}
								/>
							)
						}
						value={data}
						onChange={update}
						commands={api}
						owner={owner}
						kind="block"
						postLayout={() =>
							!attributes.align &&
							registry.select('core/block-editor').getBlockParents?.(clientId)
								?.length === 0
						}
						layoutOrder={layoutOrder}
						audience={copyAudience}
						exportName={exportName}
						otherLayouts={
							shared ? otherLayouts(registry, clientId, supports, orders) : undefined
						}
						toggleSelection={selection}
						preview={passive || !editingNow}
						edit={passive ? undefined : activate}
						save={!passive && canSave ? savePost : undefined}
						validationHost={validationHost}
						toBlocks={canConvert ? convert : undefined}
					/>
				</EditingContext.Provider>
			</PostContext.Provider>
		</div>
	);
}

/** A post can have independent block content and an older layout in post
 * meta. Only show the recovery link for that post. Never merge the sources. */
export function legacyLayoutNotice() {
	const legacy = config.legacyLayout;
	if (
		!legacy?.toolsUrl ||
		!config.postId ||
		!document.body.classList.contains('block-editor-page')
	)
		return;
	let target: URL;
	try {
		target = new URL(legacy.toolsUrl, location.href);
	} catch {
		return;
	}
	if (target.origin !== location.origin || target.username || target.password) return;
	function show() {
		const id = postNumber(wp.data.select('core/editor')?.getCurrentPostId?.());
		if (!id) return;
		stop();
		if (id !== config.postId) return;
		wp.data
			.dispatch('core/notices')
			?.createNotice(
				'info',
				wp.i18n.__(
					'This page uses WordPress blocks. You can recover an older Page Builder layout in a separate draft.',
					'siteorigin-panels',
				),
				{
					id: 'siteorigin-panels-legacy-layout',
					isDismissible: true,
					actions: [
						{
							label: wp.i18n.__('View recovery options', 'siteorigin-panels'),
							url: target.href,
						},
					],
				},
			);
	}
	const stop = wp.data.subscribe(show, 'core/editor');
	show();
}

export function registerBlock() {
	if (!wp.blocks || !wp.blockEditor || wp.blocks.getBlockType(blockName)) return;
	wp.hooks.addFilter(
		'blocks.getBlockAttributes',
		'siteorigin-panels/layout-order',
		(attrs: Data, type: { name: string }, source?: string) => {
			if (type?.name !== blockName) return attrs;
			const current = menuAttributes(attrs, menuSource(config), codeEdits);
			return legacyButtonParagraphs(current, source);
		},
	);
	const title = wp.i18n.__('SiteOrigin Layout', 'siteorigin-panels');
	wp.blocks.registerBlockType(blockName, {
		apiVersion: 3,
		usesContext: ['postId', 'postType'],
		title,
		__experimentalLabel: (attributes: Attributes, info?: { context?: string }) =>
			layoutLabel(attributes, info?.context || 'visual', title),
		description: wp.i18n.__(
			'Arrange rows, columns and widgets in a responsive layout.',
			'siteorigin-panels',
		),
		category: 'design',
		icon: <Icon name="logo" size={24} />,
		keywords: [
			wp.i18n.__('Page Builder', 'siteorigin-panels'),
			wp.i18n.__('Grid', 'siteorigin-panels'),
			wp.i18n.__('Columns', 'siteorigin-panels'),
		],
		attributes: {
			panelsData: { type: ['object', 'string'] },
			soLayoutOrder: { type: 'object' },
			builder_id: { type: 'string' },
			siteoriginPremium: { type: 'object' },
			contentPreview: { type: 'string' },
			soFallback: { type: 'string', source: 'html' },
			anchor: { type: 'string' },
		},
		supports: { html: false, anchor: true, align: ['wide', 'full'] },
		edit: LayoutBlock,
		save: ({ attributes }: { attributes: Attributes }) =>
			attributes.soFallback ? (
				<wp.element.RawHTML>{attributes.soFallback}</wp.element.RawHTML>
			) : null,
		transforms,
	});
	if (bool(config.settings['layout-block-quick-add']) && wp.plugins?.registerPlugin)
		wp.plugins.registerPlugin('siteorigin-layout-quick-add', { render: QuickAdd });
}
