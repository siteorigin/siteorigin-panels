import { editorMessages } from './messages.mjs';

// WordPress extracts messages from the shipped JS. esbuild removes ordinary
// comments, so attach the notes to the calls after bundling and minification.
const notes = new Map([
	['Layout %d', '%d: Position of the layout block on this page, starting at 1.'],
	['Row %d', '%d: Row number, starting at 1.'],
	['Column %d', '%d: Column number within the row, starting at 1.'],
	['Pick %s', '%s: Color field label. Opens the color picker.'],
	['Clear %s', '%s: Color field label. Removes the selected color.'],
	['Palette for %s', '%s: Color field label.'],
	['%s opacity', '%s: Name of the color or shadow setting.'],
	['Use %1$s for %2$s', '1: Color name or value. 2: Color field label.'],
	['%s unit', '%s: Name of the measurement setting.'],
	['Resize columns %1$d and %2$d', '1 and 2: Numbers of two adjacent columns.'],
	['Edit %1$s styles, %2$s%%', '1: Column name. 2: Column width as a percentage.'],
	['Column %d styles', '%d: Column number within the row.'],
	['Add %s below', '%s: Widget type to insert below the current widget.'],
	['Add %s', '%s: Widget type.'],
	['%d selected', '%d: Number of media items selected.'],
	['Attachment %d', '%d: WordPress attachment ID.'],
	['%1$d px · %2$d%%', '1: Preview width in pixels. 2: Zoom percentage.'],
	['Edit widget %1$d · %2$s', '1: Widget number. 2: Widget label.'],
	['%1$s %2$s', '1: Selection action. 2: Search result title.'],
	[
		'Advanced rules are preserved as supplied for %s.',
		'%s: List of query parameters with complex values.',
	],
	['Edit %s', '%s: Name of the row or widget to edit.'],
	['%s and all its widgets', '%s: Row or column name in the delete dialog.'],
	['Move %s', '%s: Name of the item to move.'],
	['Moved row to position %1$d of %2$d', '1: New row position. 2: Total rows in the layout.'],
	[
		'Moved widget to position %1$d of %2$d',
		'1: New widget position. 2: Total widgets in this column.',
	],
	['%s actions', '%s: Row or widget name.'],
	['Styles for %s', '%s: Name of the item being styled.'],
	['Edit %s styles', '%s: Name of the item being styled.'],
	['%1$s, %2$s actions', '1: Row name. 2: Column name.'],
	['Add widget to %1$s, %2$s', '1: Row name. 2: Column name.'],
	['After %s', '%s: Item preceding the insertion point.'],
	['%s will keep one empty column.', '%s: Name of the row losing its last column.'],
	['Page %1$d of %2$d', '1: Current page number. 2: Total number of pages.'],
	['%d layout on this page', '%d is the number of layouts visible on the current results page.'],
	['Preview %s in a new tab', '%s: Layout name.'],
	['Column with %d widget', '%d: Number of widgets in the column.'],
	['%d row', '%d is the number of layout rows.'],
	['%d column', '%d is the number of equal-width columns in the available row layout.'],
	['%d widget', '%d is the number of widgets.'],
	['Review %1$s and %2$s', '1: Row count with label. 2: Widget count with label.'],
	['Delete %s?', '%s: Item or group of items to delete.'],
	['Recovery copy saved at %s', '%s: Local time when the recovery copy was saved.'],
	['An unsaved layout is available from %s.', '%s: Local date and time of the recovery copy.'],
]);

export function withTranslatorNotes(source) {
	let output = '';
	let offset = 0;
	for (const { start, id } of editorMessages(source)) {
		const note = notes.get(id);
		if (!note) continue;
		output += source.slice(offset, start) + '/* translators: ' + note + ' */';
		offset = start;
	}
	return output + source.slice(offset);
}
