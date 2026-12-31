/** Match the positive decimal IDs accepted by the portable media renderer.
 * Avoid Number(true), Number([id]) and similar accidental attachments. */
export function attachmentId(value: unknown): number {
	const id = typeof value === 'string' && /^\d+$/.test(value) ? Number(value) : value;
	return typeof id === 'number' && Number.isSafeInteger(id) && id > 0 ? id : 0;
}

/** wp_parse_id_list() accepts comma or space separated IDs and drops
 * duplicates without reindexing. PHP encodes the resulting sparse array
 * as a JSON object. Only a deliberate gallery edit writes a new list. */
export function galleryIds(value: unknown): number[] {
	let entries: unknown[];
	if (typeof value === 'string') entries = value.split(/[\s,]+/);
	else if (Array.isArray(value)) entries = value;
	else if (value && typeof value === 'object') entries = Object.values(value);
	else entries = [value];
	return [...new Set(entries.map(attachmentId).filter(Boolean))];
}
