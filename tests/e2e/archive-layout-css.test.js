/**
 * Layout CSS for a layout printed as an archive's description, as WooCommerce prints the Shop
 * page. The main post's CSS is added only on singular pages, so an archive that reports the
 * page as its queried object, as the Shop does from WooCommerce 11.0.0, must still print the
 * layout's CSS with the layout (#1502).
 */
const { expect, test } = require( '@playwright/test' );
const { adminLogin, createPost, deletePost, seedLayout, siteUrl } = require( './builder-helpers' );

const textWidget = ( text, cell, id ) => ( {
	text,
	panels_info: { class: 'Panels_E2E_Text_Widget', grid: 0, cell, id },
} );

// Two uneven columns: without the layout CSS they have no set widths.
const layout = {
	widgets: [ textWidget( 'Wide column', 0, 0 ), textWidget( 'Narrow column', 1, 1 ) ],
	grids: [ { cells: 2, style: {} } ],
	grid_cells: [ { grid: 0, weight: 0.75 }, { grid: 0, weight: 0.25 } ],
};

test.describe( 'Archive layout CSS', () => {
	let admin;
	let id;

	test.beforeAll( async () => {
		admin = await adminLogin();
		id = await createPost( admin, 'page', { title: 'Archive description layout', status: 'publish' } );
		await seedLayout( admin, id, layout );
	} );

	test.afterAll( async () => {
		await deletePost( admin, 'page', id );
		await admin.context.dispose();
	} );

	// Open a page, then check the layout's CSS prints once and sets the column widths of the
	// layout rendered after the page head.
	const expectLayoutCss = async ( page, path ) => {
		await page.goto( siteUrl( path ) );
		const description = page.locator( '#panels-e2e-description' );
		await expect( description.locator( `#pl-${ id }` ) ).toHaveCount( 1 );
		expect( ( await page.content() ).split( `/* Layout ${ id } */` ).length - 1 ).toBe( 1 );

		const widths = await description.locator( `#pg-${ id }-0` ).evaluate( ( row ) => ( {
			row: row.getBoundingClientRect().width,
			cells: [ ...row.querySelectorAll( '.panel-grid-cell' ) ].map( ( cell ) => cell.getBoundingClientRect().width ),
		} ) );
		// Each column gives up its share of the default 30px gutter.
		expect( widths.cells ).toHaveLength( 2 );
		expect( Math.abs( widths.cells[ 0 ] - ( widths.row * 0.75 - 7.5 ) ) ).toBeLessThan( 1 );
		expect( Math.abs( widths.cells[ 1 ] - ( widths.row * 0.25 - 22.5 ) ) ).toBeLessThan( 1 );
	};

	test( 'prints when the archive reports the page as its queried object', async ( { page } ) => {
		await expectLayoutCss( page, `?s=e2e&panels_e2e_queried_object=${ id }&panels_e2e_match=1` );
		await expect( page.locator( 'body' ) ).toHaveClass( /search/ );
	} );

	test( 'prints when the archive has no matching queried object', async ( { page } ) => {
		await expectLayoutCss( page, `?s=e2e&panels_e2e_queried_object=${ id }` );
	} );

	// The head already printed the CSS, so rendering the layout after it must not print it again.
	test( 'prints once on the page itself', async ( { page } ) => {
		await expectLayoutCss( page, `?page_id=${ id }&panels_e2e_queried_object=${ id }` );
	} );
} );
