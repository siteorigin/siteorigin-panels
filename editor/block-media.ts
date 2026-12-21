import { className, layoutClass } from './config.ts';
import { hiddenInRow } from './nested.ts';
import { fields, readStored, string, targets, widgetAt, type Data, type Page } from './layout.ts';

export type Attachments = ReadonlyMap<number, Data>;

// A serialized Image widget can contain just an attachment ID. Wait until
// the author opens the conversion review before asking the Media Library
// for URLs. Include nested layouts and request each attachment only once.
export function attachmentIds(page: Page) {
	const ids = new Set<number>();
	function visit(page: Page, depth: number) {
		const preserved = page.rows.map(hiddenInRow);
		for (const target of targets(page)) {
			if (preserved[target.row]) continue;
			const widget = widgetAt(page, target);
			const name = className(widget.info.class);
			if (name === 'WP_Widget_Media_Image') {
				const id = Number(widget.instance.attachment_id);
				if (Number.isSafeInteger(id) && id > 0 && widget.instance.size !== 'custom')
					ids.add(id);
			} else if (name === layoutClass && depth < 10) {
				try {
					visit(readStored(widget.instance.panels_data, widget.nestedOrder), depth + 1);
				} catch {
					// An unreadable nested layout stays inside its original widget.
				}
			}
		}
	}
	visit(page, 0);
	return Array.from(ids);
}

export async function loadAttachments(ids: number[], signal: AbortSignal): Promise<Attachments> {
	const images = new Map<number, Data>();
	for (let i = 0; i < ids.length && !signal.aborted; i += 50) {
		const batch = ids.slice(i, i + 50);
		try {
			// The attachments controller needs media_details itself to
			// populate sizes, even when only the sizes are read below.
			const records = await wp.apiFetch<Data[]>({
				path:
					'/wp/v2/media?media_type=image&_fields=id,source_url,alt_text,media_details' +
					'&per_page=' +
					batch.length +
					'&include=' +
					batch.join(','),
				signal,
			});
			for (const item of records) {
				const id = Number(item.id);
				if (batch.includes(id) && string(item.source_url)) images.set(id, item);
			}
		} catch {
			// Missing permissions, unavailable media or a timeout leave the
			// unresolved widgets editable by their original renderer.
			break;
		}
	}
	return images;
}

export function imageSource(data: Data, attachments?: Attachments) {
	const id = Number(data.attachment_id);
	if (!Number.isSafeInteger(id) || id < 1) return;
	const image = attachments?.get(id);
	if (!image) return;
	const size = string(data.size || 'medium');
	const sizes = fields(fields(image.media_details).sizes);
	const full = string(image.source_url);
	// Use the actual derivative, including the thumbnail crop. A missing
	// intermediate size or custom dimensions need WordPress's image widget.
	const url = size === 'full' ? full : string(fields(sizes[size]).source_url);
	if (!url || (data.url && data.url !== full && data.url !== url)) return;
	return { size, url, full, alt: string(data.alt || image.alt_text) };
}
