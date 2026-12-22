import { test } from 'node:test';
import assert from 'node:assert/strict';
import { copySource, exchange } from '../editor/exchange.ts';
import { read, write, emptyPage, widgetAt } from '../editor/layout.ts';

const origin = { row: 0, column: 0, position: 0 };
function sample(name = 'delta', widget = 'route', builder = 'forum') {
	return read({
		context: name,
		grids: { [name]: { cells: 1, style: { padding: '5px' } } },
		grid_cells: [{ grid: name, index: 0, weight: 1, style: { id: name } }],
		widgets: [
			{
				builder_id: builder,
				panels_data: { grids: [], grid_cells: [], widgets: [], custom: [3] },
				panels_info: {
					grid: name,
					cell: 0,
					id: 0,
					class: 'SiteOrigin_Panels_Widgets_Layout',
					widget_id: widget,
				},
			},
			{
				text: 'One',
				info: {
					grid: name,
					cell: 0,
					id: 1,
					class: 'WP_Widget_Text',
					widget_id: widget + '-1',
				},
			},
		],
	});
}
test('Moving a complete group into an empty block preserves data and keeps both documents independent', () => {
	for (const kind of ['row', 'column', 'widget']) {
		const source = sample(),
			recipient = emptyPage();
		const pair = exchange(source, recipient, kind, origin, origin, false);
		const before = write(pair.source),
			after = write(pair.recipient);
		assert.equal(before.context, 'delta');
		assert.equal(after.context, undefined);
		assert.equal(after.widgets[0].builder_id, 'forum');
		assert.equal(after.widgets[0].panels_info.widget_id, 'route');
		assert.equal(after.widgets.length + before.widgets.length, 2);
		assert.deepEqual(write(read(before)), before);
		assert.deepEqual(write(read(after)), after);
		if (kind === 'row') {
			assert.ok(Array.isArray(after.grids));
			assert.equal(after.grids[0].style.padding, '5px');
			assert.equal(after.widgets[0].panels_info.grid, 0);
		}
		if (kind === 'column') {
			assert.equal(before.grid_cells.length, 1);
			assert.equal(before.grid_cells[0].style, undefined);
			assert.equal(after.grid_cells[0].style.id, 'delta');
		}
		after.widgets[0].panels_data.custom.push(4);
		assert.deepEqual(widgetAt(source, origin).instance.panels_data.custom, [3]);
		assert.equal(write(source).widgets.length, 2);
		assert.equal(write(recipient).widgets.length, 0);
	}
});

test('Repeated transfers remap named grids and keep duplicate identifiers distinct', () => {
	for (const copy of [true, false])
		for (const kind of ['row', 'column', 'widget']) {
			const source = sample(),
				recipient = sample();
			const pair = exchange(source, recipient, kind, origin, origin, copy);
			const stored = write(pair.recipient);
			const keys = stored.widgets.map((item) => (item.panels_info || item.info).widget_id);
			assert.equal(new Set(keys).size, keys.length);
			assert.equal(
				new Set(
					stored.widgets.filter((item) => item.builder_id).map((item) => item.builder_id),
				).size,
				2,
			);
			assert.equal(Object.keys(stored.grids).length, kind === 'row' ? 2 : 1);
			assert.ok(Array.isArray(stored.grids));
			assert.ok(stored.grids.every((row) => row.style.padding === '5px'));
			assert.equal(write(pair.source).widgets.length, copy ? 2 : kind === 'widget' ? 1 : 0);
			assert.deepEqual(write(read(stored)), stored);
			if (copy) {
				const duplicate = exchange(source, pair.recipient, kind, origin, origin, true);
				const items = duplicate.recipient.rows.flatMap((row) => [
					row,
					...row.columns,
					...row.columns.flatMap((column) => column.widgets),
				]);
				assert.equal(new Set(items.map((item) => item.key)).size, items.length);
				assert.equal(source, pair.source);
			}
		}
});

test('A leading namespace escape cannot hide a nested builder ID collision', () => {
	for (const prefix of ['\\', '&#92;', '&#x5c;']) {
		const source = sample('delta', 'one', 'shared');
		const recipient = sample('estuary', 'two', 'shared');
		const widget = widgetAt(source, origin);
		widget.info.class = prefix + widget.info.class;
		const result = exchange(source, recipient, 'widget', origin, origin, false);
		const moved = widgetAt(result.recipient, origin);
		assert.equal(moved.info.class, widget.info.class);
		assert.notEqual(moved.instance.builder_id, 'shared');
		assert.equal(widget.instance.builder_id, 'shared');
	}
});

test('Detached copies compare only the rules carried by the selected content', () => {
	const page = sample();
	const row = page.rows[0],
		cell = row.columns[0],
		widget = cell.widgets[1];
	const role = { toggle_user_role: { enabled: true, roles: ['author', 'editor'] } };
	const hidden = { disable_logged_out: true };
	row.fields.style = role;
	cell.fields.style = hidden;
	let scope = [{ disable_mobile: true }];
	const audience = () => scope;
	const whole = copySource(page, undefined, audience);
	const selected = copySource(page, 0, audience);
	const column = copySource(page, { row: 0, column: 0 }, audience);
	const single = copySource(page, { ...origin, position: 1 }, audience);
	assert.equal(whole.item, page);
	assert.equal(selected.item, row);
	assert.equal(column.item, cell);
	assert.equal(single.item, widget);
	assert.equal(whole.losesInheritedVisibility(), false);
	assert.equal(selected.losesInheritedVisibility(), false);
	assert.equal(column.losesInheritedVisibility(), true);
	assert.equal(single.losesInheritedVisibility(), true);
	scope = [role];
	assert.equal(whole.losesInheritedVisibility(), true);
	assert.equal(selected.losesInheritedVisibility(), false);
	widget.info.style = hidden;
	assert.equal(single.losesInheritedVisibility(), true);
	widget.instance.siteoriginPremium = {
		toggle_user_role: true,
		toggle_user_role_roles: { editor: 'editor', author: true },
	};
	// A boolean is not the slug that the released multi-select stored.
	assert.equal(single.losesInheritedVisibility(), true);
	widget.instance.siteoriginPremium.toggle_user_role_roles.author = 'author';
	assert.equal(single.losesInheritedVisibility(), false);
	scope = [{ toggle_scheduling_toggle_date_from: '2027-04-01' }];
	assert.equal(single.losesInheritedVisibility(), true);
	widget.info.style = { disable_widget: true };
	assert.equal(single.losesInheritedVisibility(), false);
});

test('A rejected destination or locked widget never removes its original group', () => {
	for (const kind of ['row', 'column', 'widget']) {
		const source = sample(),
			recipient = sample('falls', 'water', 'shell');
		const before = structuredClone(write(source)),
			after = structuredClone(write(recipient));
		assert.throws(() =>
			exchange(source, recipient, kind, origin, { ...origin, row: 6 }, false),
		);
		assert.deepEqual(write(source), before);
		assert.deepEqual(write(recipient), after);
		widgetAt(source, origin).info.read_only = '1';
		for (const copy of [true, false])
			assert.throws(() => exchange(source, recipient, kind, origin, origin, copy), /locked/);
		assert.equal(write(source).widgets.length, 2);
		assert.deepEqual(write(recipient), after);
	}
});

test('Placements prompt only when a row, column or Layout rule no longer protects the moved content', async () => {
	const { changesAudience, mergeChangesAudience } = await import('../editor/exchange.ts');
	const { resizeRow } = await import('../editor/layout.ts');
	const page = sample();
	const block = { disable_logged_out: true };
	const style = { toggle_user_role: { roles: ['reader', 'member'], toggle_display: 'show' } };
	const equivalent = {
		toggle_user_role: true,
		toggle_user_role_roles: { member: 'member', reader: 'reader' },
		animation_type: 'pulse',
	};
	const row = page.rows[0];
	row.fields.style = block;
	row.columns[0].fields.style = style;
	const next = { ...origin, row: 1 };
	assert.equal(changesAudience(page, 'widget', origin, origin), false);
	assert.equal(changesAudience(page, 'row', origin, next), false);
	assert.equal(changesAudience(page, 'widget', origin, next), true);
	assert.equal(changesAudience(page, 'column', origin, next), true);
	assert.equal(changesAudience(page, 'column', origin, next, [block]), false);
	assert.equal(changesAudience(page, 'widget', origin, next, [block]), true);
	assert.equal(changesAudience(page, 'widget', origin, next, [block, equivalent]), false);
	assert.equal(
		changesAudience(page, 'row', origin, origin, [block], emptyPage(), []),
		false,
		'The row carries its own account rule',
	);
	assert.equal(changesAudience(page, 'row', origin, origin, [style], emptyPage(), []), true);
	const target = sample('Bay');
	target.rows[0].fields.style = block;
	target.rows[0].columns[0].fields.style = equivalent;
	assert.equal(changesAudience(page, 'widget', origin, origin, [], target, []), false);
	target.rows[0].columns[0].fields.style = {
		...equivalent,
		toggle_user_role_toggle_display: 'hide',
	};
	assert.equal(changesAudience(page, 'widget', origin, origin, [], target, []), true);
	const expanded = resizeRow(row, [0.5, 0.5]);
	expanded.columns.reverse();
	const narrowed = resizeRow(expanded, [1]);
	assert.equal(mergeChangesAudience(expanded, narrowed), true);
	assert.equal(mergeChangesAudience(expanded, narrowed, [equivalent]), false);
	narrowed.columns[0].fields.style = equivalent;
	assert.equal(mergeChangesAudience(expanded, narrowed), false);
});
