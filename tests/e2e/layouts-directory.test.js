/**
 * Layouts Directory paging (#1394) and sidebar search (#1395) in the Layouts dialog.
 *
 * Each Next and Previous click loads that page from the directory server, so
 * every layout the server returns for a page is shown. The server is a fixed
 * stand-in (tests/playground/mu-plugins/panels-e2e-layouts-directory.php):
 * page 1 has 16 layouts, page 2 has 12.
 *
 * The sidebar Search runs on Enter for the layout tabs and does nothing on the
 * Import/Export tab, which has no layouts to search.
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

const isLayoutsQuery = ( request ) => request.url().includes( 'admin-ajax.php' ) &&
	new URL( request.url() ).searchParams.get( 'action' ) === 'so_panels_layouts_query';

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

	await expect( firstItem ).toBeVisible( { timeout: 30000 } );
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

test( 'searching on the Import/Export tab keeps the import and export controls', async () => {
	const queries = [];
	session.page.on( 'request', ( request ) => {
		if ( isLayoutsQuery( request ) ) {
			queries.push( new URL( request.url() ).searchParams );
		}
	} );

	const search = dialog().locator( '.so-sidebar-search' );
	const importExport = dialog().locator( '.so-content .import-export' );

	await dialog().locator( '.so-sidebar-tabs a[href="#import"]' ).click();
	await expect( importExport ).toBeVisible();

	await search.fill( 'contact' );
	await search.press( 'Enter' );
	// Any query the Enter started has finished and drawn by now.
	await session.page.waitForLoadState( 'networkidle' );

	await expect( importExport.locator( '.drag-upload-area' ) ).toBeVisible();
	await expect( importExport.locator( '.file-browse-button' ) ).toBeVisible();
	await expect( importExport.locator( '.so-export' ) ).toBeVisible();
	await expect( dialog().locator( '.so-directory-items' ) ).toHaveCount( 0 );
	// Opening the tab and searching on it send no layouts query of any type.
	expect( queries.map( ( params ) => params.get( 'type' ) ) ).toEqual( [] );

	// The layout tabs still search.
	await dialog().locator( '.so-sidebar-tabs a[href="#directory-siteorigin"]' ).click();
	await expect( visibleTitles().first() ).toBeVisible();

	const directoryQuery = session.page.waitForRequest( ( request ) => isLayoutsQuery( request ) &&
		new URL( request.url() ).searchParams.get( 'search' ) === 'contact' );
	await search.fill( 'contact' );
	await search.press( 'Enter' );
	const params = new URL( ( await directoryQuery ).url() ).searchParams;

	expect( params.get( 'type' ) ).toBe( 'directory-siteorigin' );
	await expect( visibleTitles().first() ).toBeVisible();

	expectNoPageErrors( session.errors );
} );
