/**
 * Search Settings on Settings › Page Builder (#1401).
 *
 * Every setting is searched by its label, keywords and description. A setting
 * with no description must not stop the search, and the query ignores case.
 */
const { expect, test } = require( '@playwright/test' );
const { expectNoPageErrors, newLoggedInPage, siteUrl } = require( './builder-helpers' );

let session;

const search = async ( query ) => {
	const input = session.page.locator( '#panels-settings-search input' );
	await input.fill( '' );
	await input.pressSequentially( query );
};

const results = () => session.page.locator( '#panels-settings-search .results li' );

test.beforeEach( async ( { browser } ) => {
	session = await newLoggedInPage( browser, process.env.WP_USERNAME, process.env.WP_PASSWORD );
	await session.page.goto( siteUrl( 'wp-admin/options-general.php?page=siteorigin_panels' ) );
	await expect( session.page.locator( '#panels-settings-search input' ) ).toBeVisible();
} );

test.afterEach( async () => {
	await session.context.close();
} );

test( 'a query lists the settings that match it', async () => {
	await search( 'margin' );

	await expect( results().first() ).toBeVisible();
	await expect( results() ).toContainText( [ 'Row/Widget Bottom Margin' ] );
	expectNoPageErrors( session.errors );
} );

test( 'a query matches keywords and descriptions, not only labels', async () => {
	// "stretch" is only a keyword of Full Width Container.
	await search( 'stretch' );
	await expect( results() ).toHaveText( [ 'Full Width Container' ] );

	// "cumulative" is only in the description of Inline Styles.
	await search( 'cumulative' );
	await expect( results() ).toHaveText( [ 'Inline Styles' ] );
	expectNoPageErrors( session.errors );
} );

test( 'a setting with no description is found by its label', async () => {
	await search( 'output location' );

	await expect( results() ).toHaveText( [ 'Page Builder Layout CSS Output Location' ] );
	expectNoPageErrors( session.errors );
} );

test( 'the query ignores case', async () => {
	await search( 'css' );
	await expect( results().first() ).toBeVisible();
	const lower = await results().allTextContents();

	await search( 'CSS' );
	await expect( results() ).toHaveText( lower );
	expect( lower ).toContain( 'Page Builder Layout CSS Output Location' );
	expectNoPageErrors( session.errors );
} );

test( 'an empty query hides the results, and a result highlights its setting', async () => {
	await search( 'margin' );
	await expect( results().first() ).toBeVisible();

	await search( '' );
	await session.page.locator( '#panels-settings-search input' ).press( 'Backspace' );
	await expect( session.page.locator( '#panels-settings-search .results' ) ).toBeHidden();

	await search( 'output location' );
	await results().first().click();
	const row = session.page.locator( '.panels-setting.highlighted' );
	await expect( row ).toContainText( 'Page Builder Layout CSS Output Location' );
	// A select setting is focused too, which scrolls it into view.
	await expect( row.locator( 'select' ) ).toBeFocused();
	await expect( row.locator( 'select' ) ).toBeInViewport();
	expectNoPageErrors( session.errors );
} );
