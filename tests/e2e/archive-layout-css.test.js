/**
 * Layout CSS for a layout printed as an archive's description, as WooCommerce prints the Shop
 * page. The main post's CSS is added only on singular pages, so an archive that reports the
 * page as its queried object, as the Shop does from WooCommerce 11.0.0, must still print the
 * layout's CSS with the layout (#1502). With the Layout CSS Output Location set to Header, CSS
 * queued after the head prints in the footer, and the page's own CSS still prints in the head (#1399).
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

	// Open a page, then check the layout's CSS prints once, in the style element given, and sets
	// the column widths of the layout rendered after the page head.
	const expectLayoutCss = async ( page, path, block ) => {
		await page.goto( siteUrl( path ) );
		const description = page.locator( '#panels-e2e-description' );
		await expect( description.locator( `#pl-${ id }` ) ).toHaveCount( 1 );
		expect( ( await page.content() ).split( `/* Layout ${ id } */` ).length - 1 ).toBe( 1 );
		if ( block ) {
			const css = await page.locator( `style#siteorigin-panels-layouts-${ block }` ).evaluate( ( style ) => style.textContent );
			expect( css ).toContain( `/* Layout ${ id } */` );
		}

		const widths = await description.locator( `#pg-${ id }-0` ).evaluate( ( row ) => ( {
			row: row.getBoundingClientRect().width,
			cells: [ ...row.querySelectorAll( '.panel-grid-cell' ) ].map( ( cell ) => cell.getBoundingClientRect().width ),
		} ) );
		// Each column gives up its share of the default 30px gutter.
		expect( widths.cells ).toHaveLength( 2 );
		expect( Math.abs( widths.cells[ 0 ] - ( widths.row * 0.75 - 7.5 ) ) ).toBeLessThan( 1 );
		expect( Math.abs( widths.cells[ 1 ] - ( widths.row * 0.25 - 22.5 ) ) ).toBeLessThan( 1 );
	};

	// Automatic, the default, then Header. With Header, CSS queued after the head prints in the footer.
	for ( const { location, query, late, own } of [
		{ location: 'Automatic', query: '', late: null, own: null },
		{ location: 'Header', query: '&panels_e2e_css_location=header', late: 'footer', own: 'head' },
	] ) {
		test( `prints when the archive reports the page as its queried object, CSS location ${ location }`, async ( { page } ) => {
			await expectLayoutCss( page, `?s=e2e&panels_e2e_queried_object=${ id }&panels_e2e_match=1${ query }`, late );
			await expect( page.locator( 'body' ) ).toHaveClass( /search/ );
		} );

		test( `prints when the archive has no matching queried object, CSS location ${ location }`, async ( { page } ) => {
			await expectLayoutCss( page, `?s=e2e&panels_e2e_queried_object=${ id }${ query }`, late );
		} );

		// The head already printed the CSS, so rendering the layout after it must not print it again.
		test( `prints once on the page itself, CSS location ${ location }`, async ( { page } ) => {
			await expectLayoutCss( page, `?page_id=${ id }&panels_e2e_queried_object=${ id }${ query }`, own );
		} );
	}

	// With Header, a layout first queued inside wp_head prints in the head before priority 12,
	// where the head CSS prints, and in the footer from priority 12 on.
	for ( const [ priority, block ] of [ [ 5, 'head' ], [ 12, 'footer' ], [ 13, 'footer' ] ] ) {
		test( `prints when first queued inside wp_head at priority ${ priority }, CSS location Header`, async ( { page } ) => {
			await expectLayoutCss( page, `?s=e2e&panels_e2e_queried_object=${ id }&panels_e2e_head_priority=${ priority }&panels_e2e_css_location=header`, block );
		} );
	}
} );
