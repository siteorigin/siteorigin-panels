import type { Page } from './layout.ts';
import { download, MAX_BYTES } from './transfer.ts';
import { Button, Message } from './ui.tsx';

/** Show the warning next to the download, including inside a modal. The
 * import limit must never prevent an author from keeping a local backup. */
export function useDownloadNotice() {
	const [large, show] = wp.element.useState(false);
	return {
		check: (bytes: number) => show(bytes > MAX_BYTES),
		notice: large && (
			<Message onClose={() => show(false)}>
				{wp.i18n.__(
					'Keep this backup. The file exceeds the 16 MiB import limit. To move content, copy and paste individual rows or widgets.',
					'siteorigin-panels',
				)}
			</Message>
		),
	};
}

export function DownloadBackup({ page }: { page: Page }) {
	const { check, notice } = useDownloadNotice();
	return (
		<>
			<Button icon="download" tone="plain" onClick={() => check(download(page))}>
				{wp.i18n.__('Download a backup', 'siteorigin-panels')}
			</Button>
			{notice}
		</>
	);
}
