/**
 * Layouts Directory paging in the Layouts dialog (#1394).
 *
 * Each Next and Previous click loads that page from the directory server, so
 * every layout the server returns for a page is shown. The server is a fixed
 * stand-in (tests/playground/mu-plugins/panels-e2e-layouts-directory.php):
 * page 1 has 16 layouts, page 2 has 12.
 */
const { expect, test } = require( '@playwright/test' );
const {
	expectNoPageErrors,
	newLoggedInPage,
	openClassicBuilder,
} = require( './builder-helpers' );

let session;

const fixtureTitles = ( page, count ) => Array.from(
	{ length: count },
	( value, index ) => `Fixture Layout ${ page }-${ index + 1 }`
);

const dialog = () => session.page.locator( '.so-panels-dialog-prebuilt-layouts' ).filter( { has: session.page.locator( '.so-title-bar:visible' ) } );

const visibleTitles = () => dialog().locator( '.so-directory-item:visible .so-title' );

test.beforeEach( async ( { browser } ) => {
	session = await newLoggedInPage( browser, process.env.WP_USERNAME, process.env.WP_PASSWORD );
	const root = await openClassicBuilder( session.page, { postType: 'page' } );

	await root.locator( '.so-builder-toolbar .so-prebuilt-add' ).first().click();
	await dialog().locator( '.so-sidebar-tabs a[href="#directory-siteorigin"]' ).click();

	const enable = dialog().locator( '.so-panels-enable-directory' );
	const firstItem = dialog().locator( '.so-directory-item' ).first();
	await expect( enable.or( firstItem ) ).toBeVisible( { timeout: 30000 } );

	if ( await enable.isVisible() ) {
		await enable.click();
	}
} );

test.afterEach( async () => {
	await session.context.close();
} );

test( 'every page of the directory shows all the layouts the server returned for it', async () => {
	const previous = dialog().locator( '.so-directory-pages .so-previous' );
	const next = dialog().locator( '.so-directory-pages .so-next' );

	await expect( visibleTitles() ).toHaveText( fixtureTitles( 1, 16 ) );
	await expect( previous ).toHaveClass( /button-disabled/ );
	await expect( next ).not.toHaveClass( /button-disabled/ );

	await next.click();
	await expect( visibleTitles() ).toHaveText( fixtureTitles( 2, 12 ) );
	await expect( next ).toHaveClass( /button-disabled/ );
	await expect( previous ).not.toHaveClass( /button-disabled/ );

	await previous.click();
	await expect( visibleTitles() ).toHaveText( fixtureTitles( 1, 16 ) );
	await expect( previous ).toHaveClass( /button-disabled/ );

	expectNoPageErrors( session.errors );
} );
