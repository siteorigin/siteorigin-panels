/**
 * Dropdowns in Page Builder dialogs.
 *
 * - A widget form's dropdown leaves room for WordPress's arrow, so the arrow
 *   never covers the end of the selected text (#1371).
 * - The style sidebar's Background Image Size dropdown stays inside the
 *   sidebar when an image size has a long name (#1398).
 *
 * The test widget and the long image size come from
 * tests/playground/mu-plugins/panels-e2e-dialog-fields.php.
 */
const { expect, test } = require( '@playwright/test' );
const {
	addRow,
	addWidget,
	expectNoPageErrors,
	newLoggedInPage,
	openClassicBuilder,
	openDialog,
	openWidgetDialog,
	trackPageErrors,
} = require( './builder-helpers' );

/**
 * Where the selected text ends and where the arrow starts, in page pixels.
 * The text is measured in the select's own font, and clipped to its content box.
 */
const textAndArrow = ( select ) => select.evaluate( ( el ) => {
	const style = getComputedStyle( el );
	const rect = el.getBoundingClientRect();
	const px = ( value ) => parseFloat( value ) || 0;

	const contentLeft = rect.left + px( style.borderLeftWidth ) + px( style.paddingLeft );
	const contentRight = rect.right - px( style.borderRightWidth ) - px( style.paddingRight );
	const context = document.createElement( 'canvas' ).getContext( '2d' );
	context.font = style.font;
	const textWidth = context.measureText( el.options[ el.selectedIndex ].text ).width;
	const textRight = Math.min( contentLeft + textWidth, contentRight );

	// Core draws the arrow as a background image: "right <offset>" from the padding box, <size> wide.
	const offset = /right\s+(-?[\d.]+)px/.exec( style.backgroundPositionX ) || /(-?[\d.]+)px/.exec( style.backgroundPosition.split( ' ' ).slice( -2 ).join( ' ' ) );
	const arrowWidth = px( style.backgroundSize.split( ' ' )[ 0 ] );
	const paddingBoxRight = rect.right - px( style.borderRightWidth );
	const arrowLeft = paddingBoxRight - px( offset && offset[ 1 ] ) - arrowWidth;

	return {
		textRight: Math.round( textRight * 10 ) / 10,
		arrowLeft: Math.round( arrowLeft * 10 ) / 10,
		arrowWidth,
		hasArrow: style.backgroundImage !== 'none',
	};
} );

test.describe( 'Dialog dropdowns', () => {
	let ctx;

	test.beforeAll( async ( { browser } ) => {
		ctx = await newLoggedInPage( browser, process.env.WP_USERNAME, process.env.WP_PASSWORD );
	} );

	test.afterAll( async () => {
		await ctx?.context.close();
	} );

	test( 'the arrow does not cover a widget form dropdown\'s selected text (#1371)', async () => {
		const { page } = ctx;
		const errors = trackPageErrors( page );
		const root = await openClassicBuilder( page, { postType: 'page' } );
		const row = await addRow( root, 1 );
		const widget = await addWidget( root, row.locator( '.so-cells .cell' ).first(), 'Panels E2E Select' );
		const dialog = await openWidgetDialog( widget, page );

		const select = dialog.locator( '.so-content select.panels-e2e-long-select' );
		await expect( select ).toBeVisible();
		const geometry = await textAndArrow( select );
		expect( geometry.hasArrow, 'the dropdown shows the WordPress arrow' ).toBe( true );
		expect( geometry.arrowWidth ).toBeGreaterThan( 0 );
		expect( geometry.textRight, JSON.stringify( geometry ) ).toBeLessThanOrEqual( geometry.arrowLeft );

		// A multi-select list has no arrow and keeps the 8px padding of the other fields.
		const multi = dialog.locator( '.so-content select.panels-e2e-multi-select' );
		await expect( multi ).toBeVisible();
		expect( await multi.evaluate( ( el ) => getComputedStyle( el ).paddingRight ) ).toBe( '8px' );
		expect( await multi.evaluate( ( el ) => getComputedStyle( el ).backgroundImage ) ).toBe( 'none' );

		expectNoPageErrors( errors );
	} );

	test( 'Background Image Size stays inside the style sidebar (#1398)', async () => {
		const { page } = ctx;
		const errors = trackPageErrors( page );
		const root = await openClassicBuilder( page, { postType: 'page' } );
		const row = await addRow( root, 1 );

		await row.locator( '.so-row-toolbar' ).hover();
		await row.locator( '.so-row-toolbar a.so-row-settings.so-tool-button' ).click();
		const dialog = openDialog( page );
		const sidebar = dialog.locator( '.so-sidebar.so-right-sidebar' );
		const styles = sidebar.locator( '.so-visual-styles.so-row-styles' );
		await expect( styles.locator( '.so-field-background_image_size' ) ).toBeAttached( { timeout: 15000 } );
		const design = styles.locator( '.style-section-wrapper' ).filter( { has: page.locator( '.so-field-background_image_size' ) } );
		await expect( design.locator( '.style-section-head h4' ) ).toHaveText( 'Design' );
		await design.locator( '.style-section-head' ).click();

		// An external image URL shows the background image fields, as a picked image does.
		const fallback = design.locator( '[name="style[background_image_attachment_fallback]"]' );
		await expect( fallback ).toBeVisible();
		await fallback.fill( 'https://example.com/background.jpg' );
		await fallback.dispatchEvent( 'change' );

		const select = design.locator( 'select[name="style[background_image_size]"]' );
		await expect( select ).toBeVisible();
		await expect( select.locator( 'option[value="panels_e2e_extra_wide_theme_image_size_name"]' ) ).toHaveCount( 1 );

		// The dropdown ends inside its field and inside the sidebar, so its arrow is in view.
		// Core gives every select a 1px side margin, which moves a full-width one that far past its field.
		const fit = await select.evaluate( ( el ) => ( {
			selectRight: Math.round( el.getBoundingClientRect().right ),
			fieldRight: Math.round( el.closest( '.style-input-wrapper' ).getBoundingClientRect().right + ( parseFloat( getComputedStyle( el ).marginLeft ) || 0 ) ),
			sidebarRight: Math.round( el.closest( '.so-sidebar' ).getBoundingClientRect().right ),
		} ) );
		expect( fit.selectRight, JSON.stringify( fit ) ).toBeLessThanOrEqual( fit.fieldRight );
		expect( fit.selectRight, JSON.stringify( fit ) ).toBeLessThanOrEqual( fit.sidebarRight );

		expectNoPageErrors( errors );
	} );
} );
