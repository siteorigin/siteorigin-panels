/**
 * Opt-in checks for isolated local WordPress sites. Sidebar fixtures require a
 * classic theme. Template fixtures require the Site Editor and a block theme.
 */
import { test } from 'node:test';
import { skip } from './browser/session.mjs';
import { checkSidebars } from './browser/editor-sidebar.mjs';

if (process.env.WP_TEST_EDITOR_SIDEBARS === '1')
	test(
		'Classic and block widgets, the Customizer and the frontend agree on a registered widget instance',
		{ skip, timeout: 180000 },
		checkSidebars,
	);
