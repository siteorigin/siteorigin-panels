// Shared SiteOrigin Playwright config: testDir ./tests/e2e, global setup and
// the cached admin storage state. See tests/scripts/run-e2e.js.
const config = require( 'siteorigin-tests-common/playwright/config' );

// These specs share one pre-write listener whose mode, call log and render
// count are site-wide options (tests/playground/mu-plugins/panels-e2e.php).
// Run them one at a time, so one spec's mode or log never reaches another.
// The other specs still run in parallel with them on CI.
const LISTENER_SPECS = [
	'**/abilities-mcp.test.js',
	'**/layout-block-markup-removed.test.js',
	'**/layout-block-site-editor.test.js',
	'**/layout-update-pre-write.test.js',
	'**/layout-update-structure.test.js',
	'**/layout-update-unchanged-widgets.test.js',
];

// These specs replace the site's widget areas (the widget_block and sidebars_widgets options).
// Run them one at a time, so one spec's widgets never reach another.
const WIDGET_AREA_SPECS = [
	'**/builder-widget-area.test.js',
	'**/css-container-breaker.test.js',
	'**/layout-block-customizer.test.js',
	'**/layout-block-widgets-screen.test.js',
];

const [ chrome ] = config.projects;

module.exports = {
	...config,
	projects: [
		{
			...chrome,
			testIgnore: [ ...LISTENER_SPECS, ...WIDGET_AREA_SPECS ],
		},
		{
			...chrome,
			name: `${ chrome.name } (listener)`,
			testMatch: LISTENER_SPECS,
			workers: 1,
		},
		{
			...chrome,
			name: `${ chrome.name } (widget areas)`,
			testMatch: WIDGET_AREA_SPECS,
			workers: 1,
		},
	],
};
