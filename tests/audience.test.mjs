import { test } from 'node:test';
import assert from 'node:assert/strict';
import { conditional, containsAudience, restrictedLayout } from '../editor/audience.ts';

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
