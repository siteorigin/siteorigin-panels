import { string } from './layout.ts';
import { Button, Tool } from './ui.tsx';

const { useEffect, useLayoutEffect, useRef, useState } = wp.element;
const { sprintf } = wp.i18n;

type Image = {
	id: number;
	source_url?: string;
	alt_text?: string;
	media_details?: { sizes?: { thumbnail?: { source_url?: string } } };
};
const pageSize = 12;

/** Load thumbnails for one visible page in a single request. Missing or
 * inaccessible attachments must keep their place and their original ID. */
function useThumbnails(ids: number[]) {
	const [images, receive] = useState<Record<number, Image>>({});
	const include = [...new Set(ids)].sort((a, b) => a - b).join(',');
	useEffect(() => {
		if (!include) return;
		const request = new AbortController();
		wp.apiFetch<Image[]>({
			path:
				'/wp/v2/media?context=view&per_page=' +
				pageSize +
				'&include=' +
				include +
				'&_fields=id,alt_text,source_url,media_details.sizes.thumbnail.source_url',
			signal: request.signal,
		})
			.then((items) => {
				if (!request.signal.aborted && Array.isArray(items))
					receive(Object.fromEntries(items.map((image) => [image.id, image])));
			})
			.catch(() => {
				// A media library can permit selection but disable REST reads.
				// The attachment label remains usable even without a thumbnail.
			});
		return () => request.abort();
	}, [include]);
	return images;
}

type Selection = {
	ids: number[];
	change?: (ids: number[]) => void;
};

export function MediaSelection({ ids, change }: Selection) {
	const [page, show] = useState(0);
	const list = useRef<HTMLOListElement>(null);
	const focus = useRef<{ position: number; direction?: number } | null>(null);
	const current = Math.min(page, Math.max(0, Math.ceil(ids.length / pageSize) - 1));
	const start = current * pageSize;
	const visible = ids.slice(start, start + pageSize);
	const images = useThumbnails(visible);
	function browse(next: number) {
		// Next or Previous becomes disabled at either end. Start at the
		// newly visible image, without focusing a destructive action.
		focus.current = { position: next * pageSize };
		show(next);
	}
	function move(from: number, direction: -1 | 0 | 1) {
		const next = [...ids];
		const [item] = next.splice(from, 1);
		if (direction) next.splice(from + direction, 0, item);
		const position = Math.min(from + direction, next.length - 1);
		if (position >= 0) focus.current = { position, direction };
		show(Math.max(0, Math.floor(position / pageSize)));
		change?.(next);
	}
	useLayoutEffect(() => {
		if (page !== current) show(current);
		if (!focus.current) return;
		const { position, direction } = focus.current;
		focus.current = null;
		const row = list.current?.children[position - start];
		if (direction === undefined) {
			row?.querySelector<HTMLElement>('[role="group"]')?.focus();
			return;
		}
		// Keep keyboard users with the moved image, including across pages.
		const button =
			row?.querySelector<HTMLButtonElement>('[data-step="' + direction + '"]:enabled') ||
			row?.querySelector<HTMLButtonElement>('button:enabled');
		button?.focus();
	}, [ids, start, page, current]);
	if (!ids.length) return null;
	return (
		<>
			<ol ref={list} className="sop-media-selection" start={start + 1}>
				{visible.map((id, offset) => {
					const image = images[id];
					const source = string(
						image?.media_details?.sizes?.thumbnail?.source_url || image?.source_url,
					);
					const label = sprintf(wp.i18n.__('Attachment %d', 'siteorigin-panels'), id);
					const index = start + offset;
					return (
						<li key={index}>
							<div
								className="sop-actions"
								role="group"
								aria-label={label}
								tabIndex={-1}
							>
								{source && (
									<img
										src={source}
										alt=""
										loading="lazy"
										width="44"
										height="44"
									/>
								)}
								<span>{string(image?.alt_text) || label}</span>
								{change && (
									<>
										<Tool
											icon="up"
											data-step="-1"
											label={wp.i18n.__('Move up', 'siteorigin-panels')}
											disabled={!index}
											onClick={() => move(index, -1)}
										/>
										<Tool
											icon="down"
											data-step="1"
											label={wp.i18n.__('Move down', 'siteorigin-panels')}
											disabled={index === ids.length - 1}
											onClick={() => move(index, 1)}
										/>
										<Tool
											icon="remove"
											data-step="0"
											label={wp.i18n.__('Remove image', 'siteorigin-panels')}
											onClick={() => move(index, 0)}
										/>
									</>
								)}
							</div>
						</li>
					);
				})}
			</ol>
			{ids.length > pageSize && (
				<div className="sop-actions">
					<Button disabled={!current} onClick={() => browse(current - 1)}>
						{wp.i18n.__('Previous', 'siteorigin-panels')}
					</Button>
					<span aria-live="polite">
						{start + 1}–{start + visible.length} / {ids.length}
					</span>
					<Button
						disabled={start + pageSize >= ids.length}
						onClick={() => browse(current + 1)}
					>
						{wp.i18n.__('Next', 'siteorigin-panels')}
					</Button>
				</div>
			)}
		</>
	);
}
