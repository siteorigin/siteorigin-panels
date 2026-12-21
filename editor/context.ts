import { config } from './config.ts';

/** A page can be edited in the site editor long after PHP enqueued the
 * script. Keep its context local to the block and all nested dialogs. */
export const PostContext = wp.element.createContext(config.postId);
export function usePostId() {
	return wp.element.useContext(PostContext);
}
export function postNumber(id: unknown) {
	if (typeof id !== 'number' && typeof id !== 'string') return 0;
	const value = Number(id);
	return Number.isSafeInteger(value) && value > 0 ? value : 0;
}
