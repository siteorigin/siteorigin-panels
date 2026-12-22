import { config } from './config.ts';
import { editorFilter } from './hooks.ts';
import type { EditingMode } from './supports.ts';

/** Nested Layout Builder fields share the Gutenberg host's editing rules. */
export const EditingContext = wp.element.createContext<EditingMode>('default');

/** Parent layout and widget rules stay outside a nested field's own data. */
const noParent = (): unknown[] => [];
export const AudienceContext = wp.element.createContext(noParent);

/** Resolve the current rules at the time of the action. A change in a
 * document sidebar need not cause the Layout or a nested pane to render. */
export function useAudience(own?: () => unknown[]) {
	const parent = wp.element.useContext(AudienceContext);
	const postId = usePostId();
	return wp.element.useMemo(
		() => () => {
			let rules = parent();
			if (parent === noParent && postId > 0) {
				const filtered = editorFilter('documentVisibilityRules', rules, { postId });
				if (filtered.ok && Array.isArray(filtered.value)) rules = filtered.value;
			}
			return own ? [...rules, ...own()] : rules;
		},
		[parent, postId, own],
	);
}

/** A page can be edited in the site editor long after PHP enqueued the
 * script. Keep its context local to the block and all nested dialogs. */
export const PostContext = wp.element.createContext(config.postId);
export function usePostId() {
	return wp.element.useContext(PostContext);
}

/** A template, a synced pattern and its host post can share one editor.
 * Only refer to the tools screen that belongs to this document. */
export function useReviewUrl() {
	const postId = usePostId();
	if (!postId || postId !== config.postId || !config.toolsUrl) return;
	try {
		const target = new URL(config.toolsUrl, location.href);
		if (
			target.origin === location.origin &&
			!target.username &&
			!target.password &&
			target.searchParams.get('post') === String(postId)
		)
			return target.href;
	} catch {
		// A malformed URL must not prevent a download or block the editor.
	}
}

export function postNumber(id: unknown) {
	if (typeof id !== 'number' && typeof id !== 'string') return 0;
	const value = Number(id);
	return Number.isSafeInteger(value) && value > 0 ? value : 0;
}

/** Edit Template can reuse the page editor's boot data and post context.
 * Resolve ownership from the closest entity boundary before considering
 * that data. A template slug or a sidebar is never a post identifier. */
export function layoutPostId(
	blocks: {
		getBlockParents?: (id: string, closestFirst: boolean) => string[];
		getBlockName?: (id: string) => string | undefined;
	},
	clientId: string,
	type: string | undefined,
	editorId: unknown,
	contextId: unknown,
) {
	for (const id of blocks.getBlockParents?.(clientId, true) || []) {
		switch (blocks.getBlockName?.(id)) {
			case 'core/post-content':
				return postNumber(contextId);
			case 'core/block':
			case 'core/template-part':
			case 'core/widget-area':
				return 0;
		}
	}
	if (type === 'wp_template' || type === 'wp_template_part') return 0;
	return postNumber(contextId ?? editorId ?? config.postId);
}
