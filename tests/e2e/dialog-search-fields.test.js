/**
 * The search fields in the Add Widget and Layouts dialogs use WordPress's
 * compact 32px search size, not the 40px of a regular text input (#1355).
 */
const { expect, test } = require( '@playwright/test' );
const {
	expectNoPageErrors,
	newLoggedInPage,
	openClassicBuilder,
	openDialog,
	trackPageErrors,
} = require( './builder-helpers' );

let session;

test.beforeAll( async ( { browser } ) => {
	session = await newLoggedInPage( browser, process.env.WP_USERNAME, process.env.WP_PASSWORD );
} );

test.afterAll( async () => {
	await session?.context.close();
} );

const height = ( locator ) => locator.evaluate( ( el ) => el.getBoundingClientRect().height );

for ( const [ name, button ] of [
	[ 'Add Widget', '.so-widget-add' ],
	[ 'Layouts', '.so-prebuilt-add' ],
] ) {
	test( `the ${ name } dialog's search field is 32px tall`, async () => {
		const errors = trackPageErrors( session.page );
		const root = await openClassicBuilder( session.page, { postType: 'page' } );

		await root.locator( `.so-builder-toolbar ${ button }` ).first().click();
		const search = openDialog( session.page ).locator( '.so-left-sidebar .so-sidebar-search' );
		await expect( search ).toBeVisible();

		expect( await height( search ) ).toBe( 32 );

		expectNoPageErrors( errors );
	} );
}
