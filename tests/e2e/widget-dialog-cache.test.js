/**
 * The Add Widget dialog caches its widget list and its tabs. Saving the Page
 * Builder settings (#1410) and switching themes (#1417) change what the dialog
 * should list, so the next dialog must show the change straight away.
 */
const { expect, test } = require( '@playwright/test' );
const { adminLogin, rest, siteUrl } = require( './helpers' );
const { expectNoPageErrors, newLoggedInPage, openClassicBuilder } = require( './builder-helpers' );

const TEST_THEME = 'panels-e2e-recommended';
// Exactly the legacy Image widget's title, not Animated Image (PB).
const IMAGE_PB = /^Image \(PB\)$/;

/**
 * Open the builder on a new page and its Add Widget dialog, once the dialog lists its widgets.
 */
const openAddWidget = async ( page ) => {
	const root = await openClassicBuilder( page, { postType: 'page' } );
	await root.locator( '.so-builder-toolbar .so-widget-add' ).first().click();
	const dialog = page.locator( '.so-panels-dialog-add-widget' ).filter( { has: page.locator( '.so-title-bar:visible' ) } );
	await expect( dialog.locator( '.widget-type h3', { hasText: 'Panels E2E Text' } ) ).toBeVisible();

	return dialog;
};

const widgetTitles = ( dialog ) => dialog.locator( '.widget-type h3' );
const tabTitles = ( dialog ) => dialog.locator( '.so-sidebar-tabs li' );

/**
 * Set Legacy Bundled Widgets on Settings › Page Builder › Widgets and save.
 */
const saveBundledWidgets = async ( page, on ) => {
	await page.goto( siteUrl( 'wp-admin/options-general.php?page=siteorigin_panels' ) );
	await page.locator( '.settings-nav a[href="#widgets"]' ).click();
	await page.locator( 'input[name="panels_setting[bundled-widgets]"]' ).setChecked( on );
	await page.locator( 'input[type="submit"][value="Save Settings"]' ).click();
	await expect( page.locator( '#setting-error-settings_updated' ) ).toBeVisible();
	await expect( page.locator( 'input[name="panels_setting[bundled-widgets]"]' ) ).toBeChecked( { checked: on } );
};

/**
 * Activate a theme from Appearance › Themes.
 */
const activateTheme = async ( page, stylesheet ) => {
	await page.goto( siteUrl( 'wp-admin/themes.php' ) );
	const card = page.locator( `.theme[data-slug="${ stylesheet }"]` );
	await card.hover();
	await card.locator( 'a.activate' ).click();
	await expect( page.locator( `.theme.active[data-slug="${ stylesheet }"]` ) ).toBeVisible();
};

test.describe( 'Add Widget dialog cache', () => {
	let admin;
	let ctx;
	let originalTheme;

	test.beforeAll( async ( { browser } ) => {
		admin = await adminLogin();
		const active = await rest( admin, 'GET', '/wp/v2/themes', { params: { status: 'active' } } );
		originalTheme = active.body[ 0 ].stylesheet;
		ctx = await newLoggedInPage( browser, process.env.WP_USERNAME, process.env.WP_PASSWORD );
	} );

	test.afterAll( async () => {
		if ( ctx ) {
			await saveBundledWidgets( ctx.page, false );
			const active = await rest( admin, 'GET', '/wp/v2/themes', { params: { status: 'active' } } );
			if ( active.body[ 0 ].stylesheet !== originalTheme ) {
				await activateTheme( ctx.page, originalTheme );
			}
			await ctx.context.close();
		}
		if ( admin ) {
			await admin.context.dispose();
		}
	} );

	test( 'saving the settings updates the widget list (#1410)', async () => {
		const { page } = ctx;

		// The first dialog caches the list without the legacy widgets.
		let dialog = await openAddWidget( page );
		await expect( widgetTitles( dialog ).filter( { hasText: IMAGE_PB } ) ).toHaveCount( 0 );

		await saveBundledWidgets( page, true );

		dialog = await openAddWidget( page );
		await expect( widgetTitles( dialog ).filter( { hasText: IMAGE_PB } ) ).toHaveCount( 1 );
		expectNoPageErrors( ctx.errors );
	} );

	test( 'switching themes updates the Recommended Widgets tab (#1417)', async () => {
		const { page } = ctx;

		// The first dialog caches the tabs of a theme that recommends no widgets.
		let dialog = await openAddWidget( page );
		await expect( tabTitles( dialog ).filter( { hasText: 'All Widgets' } ) ).toHaveCount( 1 );
		await expect( tabTitles( dialog ).filter( { hasText: 'Recommended Widgets' } ) ).toHaveCount( 0 );

		await activateTheme( page, TEST_THEME );

		dialog = await openAddWidget( page );
		await expect( tabTitles( dialog ).filter( { hasText: 'Recommended Widgets' } ) ).toHaveCount( 1 );
		expectNoPageErrors( ctx.errors );
	} );
} );
