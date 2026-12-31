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
type Publication = {
	getCurrentPost?: () => { status?: string; date?: string; date_gmt?: string } | undefined;
	getEditedPostAttribute?: (key: string) => unknown;
	isEditedPostBeingScheduled?: () => boolean;
};
type Notice = { id?: string; status?: string };
type Edit = 'content' | 'password' | 'siteorigin_premium_meta';

type Write = {
	path?: string;
	url?: string;
	method?: string;
	data?: {
		id?: number | string;
		content?: unknown;
		password?: unknown;
		siteorigin_premium_meta?: object;
		siteoriginNativeBase?: string;
	};
	headers?: Record<string, string>;
};
type Result = { id?: number; content?: { raw?: string }; siteoriginDocumentVersion?: string };
export type VersionGuard = (
	request: Write,
	next: (request: Write) => Promise<Result>,
) => Promise<Result>;

export function versionMessage() {
	return wp.i18n.__(
		'The saved page or signed-in account has changed. Download your edited layouts before reloading.',
		'siteorigin-panels',
	);
}

const warning = (id: number) => 'siteorigin-layout-version-' + id;

export function hasVersionConflict(select: (key: string) => any, id: number) {
	const editor = select('core/editor');
	if (Number(editor?.getCurrentPostId?.()) !== id) return false;
	const error = select('core')?.getLastEntitySaveError?.(
		'postType',
		editor.getCurrentPostType?.(),
		id,
	);
	return (
		error?.code === 'so_layout_changed' ||
		!!select('core/notices')
			?.getNotices?.()
			?.some((item: Notice) => item.id === warning(id))
	);
}

/** The editor notice lives above the canvas. Remember where the author was
 * editing, but only move focus if they choose the recovery action. */
function recoveryActions(id: number) {
	function panels() {
		const canvas =
			document.querySelector<HTMLIFrameElement>('iframe[name="editor-canvas"]')
				?.contentDocument ?? document;
		return Array.from(
			canvas.querySelectorAll<HTMLElement>('[data-so-recovery-post="' + id + '"]'),
		);
	}
	const layouts = panels();
	if (!layouts.length) return [];
	const focused = layouts.find((block) => block.contains(block.ownerDocument.activeElement));
	const preferred =
		focused?.dataset.soLayoutOwner ??
		wp.data.select('core/block-editor')?.getSelectedBlockClientId?.();
	return [
		{
			label: wp.i18n.__('Go to layout download', 'siteorigin-panels'),
			onClick() {
				if (Number(wp.data.select('core/editor')?.getCurrentPostId?.()) !== id) return;
				const active = panels();
				const selected = active.find((block) => block.dataset.soLayoutOwner === preferred);
				for (const block of [selected, ...active]) {
					const action = block?.querySelector<HTMLButtonElement>(
						'.sop-lock-recovery button',
					);
					if (!action?.getClientRects().length) continue;
					action.focus({ preventScroll: true });
					action.scrollIntoView({
						block: 'center',
						inline: 'nearest',
						behavior: 'instant',
					});
					break;
				}
			},
		},
	];
}

// Gutenberg can replace the server response with a generic retry notice.
// Retrying from the same tab will keep failing until the base is current.
export function versionNotice(id: number, conflict: boolean) {
	if (Number(wp.data.select('core/editor')?.getCurrentPostId?.()) !== id) return;
	const notices = wp.data.dispatch('core/notices');
	if (conflict)
		notices?.createErrorNotice?.(versionMessage(), {
			id: warning(id),
			actions: recoveryActions(id),
		});
	else notices?.removeNotice?.(warning(id));
}

const hasLayout = /<!--\s+wp:siteorigin-panels\/layout-block\s/;

/** Only the first insertion following a plain native save needs this
 * comparison. Web Crypto is not available on many old HTTP sites. */
async function nativeVersion(raw: string) {
	try {
		if (globalThis.crypto?.subtle) {
			const bytes = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(raw));
			return Array.from(new Uint8Array(bytes), (n) => n.toString(16).padStart(2, '0')).join(
				'',
			);
		}
	} catch {
		// Use the same exact comparison if the browser denies digest access.
	}
	return 'raw';
}

/** WordPress locks are per user. Two tabs belonging to that user may
 * update the same draft, including via the author's autosave endpoint.
 * The server only provides this route on the post's own editor screen. */
export function guardPostVersion(
	id: number,
	path: string,
	user: number,
	initial: string,
	saving: (name?: Edit, value?: string | object) => boolean,
	notify?: (id: number, conflict: boolean) => void,
	firstLayout = false,
): VersionGuard {
	const version = /^[a-f0-9]{64}$/;
	let current: { version: string; first: boolean; raw?: string } = {
		version: initial,
		first: firstLayout,
	};
	let conflicted = false;
	return (request, next) => {
		const data = request.data;
		if (
			request.url ||
			(request.path !== path && request.path !== path + '/autosaves') ||
			!['PUT', 'POST', 'PATCH'].includes(request.method ?? '') ||
			!data ||
			(data.id !== undefined && Number(data.id) !== id) ||
			!version.test(current.version)
		)
			return next(request);
		const base = current;
		const content = data.content;
		if (typeof content !== 'string' || !saving()) {
			// WordPress's keyboard-accessible Open save panel commits
			// entities directly, without invoking the toolbar's savePost.
			if (request.path !== path || data.id === undefined) return next(request);
			if (typeof content !== 'string' || !saving('content', content)) {
				// Core may save the post password or audience on its own,
				// without sending the body. Both affect a Layout's version.
				if (base.first || (content !== undefined && typeof content !== 'string'))
					return next(request);
				const meta = data.siteorigin_premium_meta;
				const audience =
					meta &&
					Object.prototype.hasOwnProperty.call(meta, 'toggle_visibility') &&
					saving('siteorigin_premium_meta', meta);
				const password =
					typeof data.password === 'string' &&
					Object.prototype.hasOwnProperty.call(data, 'password') &&
					saving('password', data.password);
				if (!audience && !password) return next(request);
			}
		}
		if (base.first && !conflicted && typeof content === 'string' && !hasLayout.test(content)) {
			// Leave native updates completely unmarked. A genuine update to
			// this post can change the body against which a first insertion
			// must be checked. Private autosave revisions have another ID.
			return next(request).then((response) => {
				const raw = response?.content?.raw;
				if (
					current === base &&
					response?.id === id &&
					typeof raw === 'string' &&
					!hasLayout.test(raw)
				)
					current = { ...base, raw };
				return response;
			});
		}
		const write = (token: string) => {
			const headers = {
				...request.headers,
				'X-SiteOrigin-Layout-Base': [id, user, token].join(':'),
			};
			const data =
				token === 'native:raw'
					? { ...request.data, siteoriginNativeBase: base.raw }
					: request.data;
			return next({ ...request, headers, data }).then(
				(response) => {
					// A revision has its own ID. A rejected or late save must never
					// advance our base to a version this tab has not written.
					if (
						response?.id !== id ||
						!version.test(response.siteoriginDocumentVersion ?? '')
					)
						return response;
					const { siteoriginDocumentVersion, ...post } = response;
					if (current === base && siteoriginDocumentVersion) {
						current = { version: siteoriginDocumentVersion, first: false };
						if (conflicted) notify?.(id, false);
						conflicted = false;
					}
					return post;
				},
				(error) => {
					if (current === base && error?.code === 'so_layout_changed') {
						conflicted = true;
						notify?.(id, true);
					}
					throw error;
				},
			);
		};
		return base.raw === undefined
			? write(base.version)
			: nativeVersion(base.raw).then((key) => write('native:' + key));
	};
}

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

/** Saving a scheduled post with a past date can publish it immediately,
 * even when its status in Gutenberg is still "future". Let WordPress
 * handle publication and rescheduling from its own page controls. */
export function needsPublicationReview(editor?: Publication) {
	const post = editor?.getCurrentPost?.();
	const status = editor?.getEditedPostAttribute?.('status');
	if (post?.status !== status)
		return (
			post?.status === 'future' ||
			status === 'publish' ||
			status === 'private' ||
			status === 'future'
		);
	if (status === 'publish') return editor?.isEditedPostBeingScheduled?.() === true;
	if (status !== 'future') return false;
	if (editor?.isEditedPostBeingScheduled?.() === false) return true;
	for (const key of ['date', 'date_gmt'] as const) {
		const edited = editor?.getEditedPostAttribute?.(key);
		if (edited !== undefined && edited !== post?.[key]) return true;
	}
	return false;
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
