import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
	blockAudience,
	conditional,
	containsAudience,
	inheritedAudience,
	losesRule,
	restrictedLayout,
	visibility,
} from '../editor/audience.ts';

test('Core Hide restricts copies from the block and its parent without changing saved metadata', () => {
	const premium = Object.freeze({ disable_mobile: true });
	const attrs = (value) => ({
		metadata: Object.freeze({ name: 'Coast', blockVisibility: value }),
		siteoriginPremium: premium,
	});
	const hidden = attrs(false);
	const group = (attributes) => ({
		getBlockParents: () => ['outer', 'inner'],
		getBlockAttributes: (id) => (id === 'outer' ? attributes : {}),
	});
	const rules = [blockAudience(hidden)];
	assert.equal(inheritedAudience(group(hidden), 'child'), true);
	assert.equal(losesRule(rules, []), true);
	assert.equal(losesRule(rules, [{ disable_widget: true }]), false);
	assert.equal(losesRule([{ disable_logged_in: true }], rules), false);
	for (const value of [true, 'false', null, undefined, 0, { viewport: { mobile: false } }]) {
		const ordinary = attrs(value);
		assert.equal(blockAudience(ordinary), premium);
		assert.equal(inheritedAudience(group(ordinary), 'child'), false);
		assert.equal(losesRule(rules, [blockAudience(ordinary)]), true);
		assert.equal(containsAudience(ordinary), false);
	}
	assert.equal(
		inheritedAudience(
			group({ ...attrs(true), siteoriginPremium: { disable_row: true } }),
			'child',
		),
		true,
	);
});

test('Saved core Hide rules survive nested documents and escaped JSON keys', () => {
	const opening = '<!-- wp:group {"metadata":{"blockVisibility":false}} -->';
	for (const token of [opening, opening.replace('blockV', 'block\\u0056')]) {
		const markup = token + '<p>Behind the gate</p><!-- /wp:group -->';
		const value = { widgets: [{ content: markup }] };
		assert.equal(containsAudience(markup), true);
		assert.equal(containsAudience(JSON.stringify(value)), true);
		assert.equal(restrictedLayout({ panels_data: JSON.stringify(value) }), true);
		assert.equal(
			containsAudience(markup.replace('false', '{"viewport":{"mobile":false}}')),
			false,
		);
	}
	assert.equal(containsAudience('A note on metadata.blockVisibility false'), false);
	assert.equal(containsAudience('<!-- wp:group {"blockVisibility":false} /-->'), false);
});

test('An empty schedule group retains the flat dates, while an empty role group stays off', () => {
	const date = '2099-05-28';
	const expected = { toggle_scheduling: { toggle_date_to: date } };
	for (const group of [[], {}, { enabled: null }, { state: true }]) {
		for (const field of ['toggle_date_to', 'toggle_scheduling_toggle_date_to']) {
			const rule = { toggle_scheduling: group, [field]: date };
			assert.equal(conditional(rule), true);
			assert.equal(visibility(rule).has('schedule'), true);
			assert.equal(losesRule([rule], []), true);
			assert.equal(losesRule([rule], [expected]), false);
			assert.equal(losesRule([rule], [{ ...rule, [field]: '2099-05-29' }]), true);
		}
	}
	for (const value of [false, { state: 'off' }, { enabled: 0, state: true }])
		assert.equal(conditional({ toggle_scheduling: value, toggle_date_from: date }), false);
	assert.equal(conditional({ ...expected, toggle_scheduling_toggle_date_to: '' }), false);
	assert.equal(conditional({ toggle_user_role: [], toggle_user_role_roles: ['author'] }), false);
	assert.equal(conditional({ toggle_scheduling: [], toggle_time_from: '12:40' }), false);
});

test('Moving between keyed role settings keeps nonstandard values distinct from a saved role list', () => {
	const rules = (roles) => [{ toggle_user_role: { enabled: true, roles } }];
	const formal = rules(['author', 'editor']);
	assert.equal(losesRule(formal, rules({ editor: 'editor', author: 'author' })), false);
	assert.equal(losesRule(formal, rules({ 2: 'editor', 13: 'author' })), false);
	assert.equal(losesRule(formal, rules({ author: true, editor: 'editor' })), true);
	assert.equal(losesRule(rules('editor'), rules(['editor'])), true);
	for (const on of [true, 1, '1']) {
		const before = rules({ subscriber: on, author: 0 });
		assert.equal(losesRule(before, rules({ author: 0, subscriber: on })), false);
		assert.equal(losesRule(before, rules({ subscriber: 0, author: on })), true);
		assert.equal(losesRule(before, rules({ subscriber: on, editor: 0 })), true);
	}
});

test('Visibility rules recognize the flat and compound role, schedule and account settings used by Premium', () => {
	for (const settings of [
		{ disable_widget: 'yes' },
		{ disable_row: true },
		{ disable_logged_out: '1' },
		{ disable_logged_in: 1 },
		{ toggle_user_role: true, toggle_user_role_roles: { subscriber: 'subscriber' } },
		{ toggle_user_role: { roles: ['subscriber'] } },
		{ toggle_user_role: { state: 'on', roles: ['editor'] } },
		{ toggle_scheduling: true, toggle_scheduling_toggle_date_to: '2027-01-01' },
		{ toggle_scheduling: { enabled: 'yes', toggle_date_from: '2026-12-25' } },
		{ toggle_date_from: '2025-06-18' },
	]) {
		assert.equal(conditional(settings), true);
		assert.equal(restrictedLayout({}, settings), true);
		assert.equal(containsAudience({ nested: [{ style: settings }] }), true);
		assert.equal(
			containsAudience({ wrapper: JSON.stringify({ siteoriginPremium: settings }) }),
			true,
		);
	}
});
test('Retained but inactive rules and presentation-only controls stay convertible', () => {
	for (const settings of [
		undefined,
		{},
		{ disable_logged_in: 'off' },
		{ disable_logged_out: '0' },
		{ disable_widget: 'false' },
		{ disable_row: 'no' },
		{ toggle_user_role: { state: false, roles: ['subscriber'] } },
		{ toggle_user_role: { enabled: true, roles: [] } },
		{ toggle_scheduling: { enabled: 'false', toggle_date_to: '2027-01-01' } },
		{ toggle_scheduling: 0, toggle_scheduling_toggle_date_from: '2026-12-25' },
		{ disable_mobile: true, disable_tablet: '1', animation_type: 'pulse' },
	])
		assert.equal(conditional(settings), false);
	assert.equal(containsAudience('[[toggle_visibility]] is an escaped shortcode'), false);
	assert.equal(containsAudience('Style key "disable_widget" was changed.'), false);
});
test('Restrictions survive nested blocks and repeated items without treating escaped text as a shortcode', () => {
	const group =
		'<!-- wp:group {"siteoriginPremium":{"disable_logged_out":true}} --><div>A</div><!-- /wp:group -->';
	for (const value of [
		group,
		'[toggle_visibility]Members only',
		'[TOGGLE_VISIBILITY rule="show" /]',
		'[/toggle_visibility]',
	])
		assert.equal(containsAudience({ rows: [{ content: value }] }), true);
	const embedded = JSON.stringify({ grids: [{ style: { disable_row: '1' } }] });
	assert.equal(containsAudience({ slides: [{ panels_data: embedded }] }), true);
	assert.equal(
		containsAudience('<!-- wp:group {"siteoriginPremium":{"disable_mobile":true}} /-->'),
		false,
	);
});
