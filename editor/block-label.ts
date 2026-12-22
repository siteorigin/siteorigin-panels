import { decode, fields, type Data } from './layout.ts';
import { plainLabel } from './widget-catalog.ts';

function explicitLabel(items: unknown, widget = false) {
	const entries = Array.isArray(items) ? items : Object.values(fields(items));
	for (const item of entries) {
		const data = fields(item);
		const meta = widget ? fields(data.panels_info ?? data.info) : data;
		if (meta.label === undefined) continue;
		const name = plainLabel(meta.label);
		if (name) return name;
	}
}

/** Core asks for a visual label on older List Views, and includes the block
 * title itself when announcing the accessible label. Only use explicit
 * author labels here. Do not turn widget content into a navigation title. */
export function layoutLabel(value: unknown, context: string, title: string) {
	if (!['list-view', 'breadcrumb', 'accessibility', 'visual'].includes(context)) return;
	const attributes = fields(value);
	const rename = fields(attributes.metadata).name;
	if (typeof rename === 'string' && rename.trim()) return rename;
	let data: Data;
	try {
		data = fields(decode(attributes.panelsData));
	} catch {
		return;
	}
	const label = explicitLabel(data.grids) || explicitLabel(data.widgets, true);
	if (!label || label === title) return;
	const prefix = label.match(/^.{1,72}/u)?.[0] ?? '';
	const name = prefix.length < label.length ? prefix + '…' : label;
	return context === 'accessibility' ? name : title + ' · ' + name;
}
