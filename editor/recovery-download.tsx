import { losesRule } from './audience.ts';
import { hasVersionConflict } from './block-save.ts';
import type { LayoutOrder } from './collections.ts';
import { postNumber, useAudience } from './context.ts';
import { recoveryLayout, type Layout } from './layout.ts';
import { downloadSource } from './transfer.ts';
import { useDownloadNotice } from './layout-download.tsx';

export function postLockMessage() {
	return wp.i18n.__(
		'Someone else is editing this post. Your changes are still in this editor.',
		'siteorigin-panels',
	);
}

type Backup = {
	source: () => Layout | null | undefined;
	order?: LayoutOrder;
	audience?: () => unknown[];
};

/** A recovery file stays local and is never put on either clipboard.
 * As with Copy layout, inherited page or parent rules aren't in the file. */
export function useLayoutDownload({ source, order, audience }: Backup, filename: string) {
	const rules = useAudience(audience);
	const file = useDownloadNotice();
	function download() {
		const value = source();
		if (!value) return;
		if (
			losesRule(rules(), []) &&
			!window.confirm(
				wp.i18n.__(
					'This file leaves out visibility rules inherited from the page or parent blocks. Importing it elsewhere could make the content visible to more people. Download the edited layout?',
					'siteorigin-panels',
				),
			)
		)
			return;
		let data = value;
		try {
			data = recoveryLayout(value, order);
		} catch {
			// Keep the raw data even when a structural change made the
			// original key order obsolete, or an old copy is unreadable.
		}
		file.check(downloadSource(data, filename));
	}
	return { download, notice: file.notice };
}

export function EditedLayout({ describedBy, ...backup }: Backup & { describedBy?: string }) {
	const { download, notice } = useLayoutDownload(backup, 'siteorigin-edited-layout');
	// WebKit can skip ordinary buttons when tabbing from the lock message.
	// Keep this action in the normal sequential order on those setups.
	return (
		<>
			<button
				type="button"
				tabIndex={0}
				aria-describedby={describedBy}
				className="button button-secondary"
				onClick={download}
			>
				{wp.i18n.__('Download edited layout', 'siteorigin-panels')}
			</button>
			{notice}
		</>
	);
}

/** Keep the notice in the active focus trap without replacing WordPress's
 * own actions. If there is no modal host, show it with the layout itself. */
export function LockBackup({ classic, ...backup }: Backup & { classic?: boolean }) {
	const [host, setHost] = wp.element.useState<HTMLElement | null>(null);
	wp.element.useLayoutEffect(() => {
		const slot = document.createElement('div');
		function attach() {
			// Classic cycles Tab straight from .wp-tab-last to the first
			// control, so our action must precede the original buttons.
			const buttons = classic
				? document.querySelector('#post-lock-dialog .wp-tab-last')?.closest('p')
				: document.querySelector('.editor-post-locked-modal__buttons');
			if (buttons) buttons.before(slot);
			else {
				const panel = document.querySelector(
					classic
						? '#post-lock-dialog .notification-dialog'
						: '.editor-post-locked-modal .components-modal__content',
				);
				if (!panel) return false;
				panel.append(slot);
			}
			setHost(slot);
			return true;
		}
		if (attach()) return () => slot.remove();
		// Core can mount its modal a frame after the lock changes.
		const observer = new MutationObserver(() => {
			if (attach()) observer.disconnect();
		});
		observer.observe(document.body, { subtree: true, childList: true });
		const limit = window.setTimeout(() => observer.disconnect(), 3000);
		return () => {
			observer.disconnect();
			window.clearTimeout(limit);
			slot.remove();
		};
	}, [classic]);
	const notice = (
		<div className="sop-lock-recovery">
			<p role="alert">
				{wp.i18n.__(
					'Your latest layout edits may be missing from the saved revision. Before leaving, download the layout. You can import it from Layouts when you resume editing.',
					'siteorigin-panels',
				)}
			</p>
			<EditedLayout {...backup} />
		</div>
	);
	return host ? wp.element.createPortal(notice, host) : notice;
}

export function LockedBlockBackup({
	postId,
	clear,
	...backup
}: Backup & { postId: number; clear: () => void }) {
	const locked = wp.data.useSelect(
		(select: (key: string) => any) => {
			const editor = select('core/editor');
			return postNumber(editor?.getCurrentPostId?.()) === postId && editor?.isPostLocked?.();
		},
		[postId],
	);
	wp.element.useEffect(() => {
		if (!locked) clear();
	}, [locked]);
	return locked ? <LockBackup {...backup} /> : null;
}

/** Show the action within the same layout, including either Live Editor
 * view. Reuse the author's label to distinguish more than one download. */
export function ConflictedLayout({
	postId,
	clientId,
	caption,
	...backup
}: Backup & { postId: number; clientId: string; caption?: string }) {
	const conflict = wp.data.useSelect(
		(select: (key: string) => any) => hasVersionConflict(select, postId),
		[postId],
	);
	const label = caption ? 'sop-recovery-' + clientId : undefined;
	return conflict ? (
		<div className="sop-lock-recovery">
			{label && (
				<span className="sop-sr-only" id={label}>
					{caption}
				</span>
			)}
			<EditedLayout {...backup} describedBy={label} />
		</div>
	) : null;
}
