type Owner = {
	getCurrentPostType?: () => string;
	getCurrentPostId?: () => string | number;
	hasNonPostEntityChanges?: () => boolean;
	isSavingNonPostEntityChanges?: () => boolean;
};
type Entry = { kind: string; name: string; key?: string | number };
type Key = ['postType', string, string | number];
type Entities = {
	__experimentalGetDirtyEntityRecords?: () => Entry[];
	__experimentalGetEntitiesBeingSaved?: () => Entry[];
	hasFinishedResolution?: (selector: string, args: unknown[]) => boolean;
	getEntityRecord?: (...key: Key) => { status?: string } | undefined;
	hasEditsForEntityRecord?: (...key: Key) => boolean;
};
type Blocks = {
	getBlocksByName?: (name: string) => string[];
	getClientIdsWithDescendants?: () => string[];
	getBlockName?: (id: string) => string;
	getBlockAttributes?: (id: string) => { ref?: unknown } | undefined;
};
type SavedPost = {
	didPostSaveRequestSucceed?: () => boolean;
	isEditedPostDirty?: () => boolean;
	isSavingPost?: () => boolean;
};
type Notice = { id?: string; status?: string };

/** The entity selector describes the most recent REST request. It can
 * still describe a previous success when a pre-save filter rejects this
 * attempt. WordPress reports that failure on its manual save notice. */
export function postSaveResult(editor: SavedPost, notices: Notice[] = []) {
	const succeeded = editor.didPostSaveRequestSucceed?.();
	const manual =
		notices.find((notice) => notice.id === 'editor-save') ??
		notices.find((notice) => notice.id === 'SAVE_POST_NOTICE_ID');
	if (succeeded === false || manual?.status === 'error') return 'failed';
	// A request can succeed while the author has already moved on to a
	// newer edit. Leave the new changes in core's history for the next save.
	if (editor.isSavingPost?.() || editor.isEditedPostDirty?.() !== false) return 'pending';
	return succeeded || manual?.status === 'success' ? 'saved' : 'pending';
}

/** savePost commits one document. When WordPress would offer a review
 * of several documents, keep all edits local until the author chooses.
 * Check at the start and end of a Save to catch edits during a slow request. */
export function needsSaveReview(editor: Owner, core: Entities, blocks: Blocks) {
	const type = editor.getCurrentPostType?.();
	const id = editor.getCurrentPostId?.();
	const current = (name: string, key: Entry['key']) =>
		name === type && key != null && String(key) === String(id);
	function otherDocument(entry: Entry) {
		if (entry.kind !== 'postType')
			return entry.kind === 'root' && entry.name === 'globalStyles';
		if (current(entry.name, entry.key)) return false;
		// Skip unrelated placeholders without fetching any more records.
		if (entry.key != null) {
			const key: Key = ['postType', entry.name, entry.key];
			if (
				core.hasFinishedResolution?.('getEntityRecord', key) &&
				core.getEntityRecord?.(...key)?.status === 'auto-draft'
			)
				return false;
		}
		return true;
	}
	// The entity lists exclude transient selections and block caches.
	// Older stores can expose just the boolean used by the Save button.
	if (
		editor.hasNonPostEntityChanges?.() &&
		(core.__experimentalGetDirtyEntityRecords?.()?.some(otherDocument) ?? true)
	)
		return true;
	if (
		editor.isSavingNonPostEntityChanges?.() &&
		(core.__experimentalGetEntitiesBeingSaved?.()?.some(otherDocument) ?? true)
	)
		return true;

	// A pattern can have edits before its first editable record arrives.
	// Core omits those records from its review list until then.
	if (!core.hasEditsForEntityRecord) return false;
	const ids =
		blocks.getBlocksByName?.('core/block') ??
		blocks
			.getClientIdsWithDescendants?.()
			.filter((key) => blocks.getBlockName?.(key) === 'core/block') ??
		[];
	for (const key of ids) {
		const ref = blocks.getBlockAttributes?.(key)?.ref;
		if (
			typeof ref === 'number' &&
			!current('wp_block', ref) &&
			core.hasEditsForEntityRecord('postType', 'wp_block', ref)
		)
			return true;
	}
	return false;
}
