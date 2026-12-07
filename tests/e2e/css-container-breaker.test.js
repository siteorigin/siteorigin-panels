/**
 * The CSS container breaker: a theme names its content container and its width,
 * and Page Builder stretches Full Width rows with CSS instead of the stretch
 * script. The breaker must keep a child combinator in the selector, let a
 * container with a fixed width go full width, and leave search and archive
 * pages alone when they render a layout. A layout in a widget area stretches
 * on every page type (#1483). This file writes the site's widget areas, so it
 * runs with the widget area specs (playwright.config.js), and restores them.
 */
const { expect, test } = require( '@playwright/test' );
const { adminLogin, createPost, deletePost, seedLayout, siteUrl, uiOption } = require( './builder-helpers' );

const TITLE = 'Breaker search target';
const layout = {
	widgets: [ {
		text: 'A full-width hero',
		panels_info: { class: 'Panels_E2E_Text_Widget', grid: 0, cell: 0, id: 0 },
	} ],
	grids: [ { cells: 1, style: { row_stretch: 'full', background: '#ff0066' } } ],
	grid_cells: [ { grid: 0, weight: 1 } ],
};

// Give the layout a theme-style container: a full-width wrapper, as a classic theme's main
// element would be, then a centered container with a fixed Bootstrap-style width. The
// wrapper escapes the test theme's constrained content layout.
const wrapLayout = async ( page, id ) => {
	await page.addStyleTag( { content: '.e2e-wrap{max-width:none!important;width:100vw;margin-left:calc(50% - 50vw)}.e2e-container{width:600px;margin:0 auto}' } );
	await page.locator( `#pl-${ id }` ).evaluate( ( layoutEl ) => {
		const wrap = document.createElement( 'div' );
		wrap.className = 'e2e-wrap';
		const container = document.createElement( 'div' );
		container.className = 'e2e-container';
		layoutEl.parentNode.insertBefore( wrap, layoutEl );
		wrap.appendChild( container );
		container.appendChild( layoutEl );
	} );
};

test.describe( 'CSS container breaker', () => {
	let admin;
	let id;

	test.beforeAll( async () => {
		admin = await adminLogin();
		id = await createPost( admin, 'post', { title: TITLE, status: 'publish' } );
		await seedLayout( admin, id, layout );
	} );

	test.afterAll( async () => {
		await deletePost( admin, 'post', id );
		await admin.context.dispose();
	} );

	test( 'a child combinator selector and a fixed-width container still stretch the row', async ( { browser } ) => {
		const context = await browser.newContext( { viewport: { width: 1280, height: 800 } } );
		try {
			const page = await context.newPage();
			await page.goto( siteUrl( `?p=${ id }&panels_e2e_css_container=1` ) );
			await expect( page.locator( 'body' ) ).toHaveClass( /siteorigin-panels-css-container/ );
			const html = await page.content();
			expect( html ).toMatch( /\.e2e-wrap > \.e2e-container[^{]*\{[^}]*max-width:none/ );
			expect( html ).not.toContain( '&gt; .e2e-container' );
			await wrapLayout( page, id );
			// The row fills the full-width wrapper, not the 600px container.
			const rect = await page.locator( `#pg-${ id }-0 > .panel-row-style` ).evaluate( ( row ) => {
				const bounds = row.getBoundingClientRect();
				const wrap = row.closest( '.e2e-wrap' ).getBoundingClientRect();
				return { left: bounds.left, right: bounds.right, wrapLeft: wrap.left, wrapRight: wrap.right, wrapWidth: wrap.width };
			} );
			expect( rect.wrapWidth ).toBeGreaterThan( 1000 );
			expect( rect.left ).toBeLessThanOrEqual( rect.wrapLeft + 1 );
			expect( rect.right ).toBeGreaterThanOrEqual( rect.wrapRight - 1 );
		} finally {
			await context.close();
		}
	} );

	test( 'a search result that renders the layout does not print the container override', async ( { browser } ) => {
		const context = await browser.newContext();
		try {
			const page = await context.newPage();
			await page.goto( siteUrl( `?s=${ encodeURIComponent( TITLE ) }&panels_e2e_css_container=1` ) );
			await expect( page.locator( 'body' ) ).toHaveClass( /search/ );
			await expect( page.locator( `#pl-${ id }` ) ).toHaveCount( 1 );
			expect( await page.content() ).not.toMatch( /\.e2e-wrap[^{]*\{[^}]*max-width:none/ );
		} finally {
			await context.close();
		}
	} );
} );

test.describe( 'CSS container breaker in widget areas', () => {
	// One worker for the whole group: beforeAll seeds the site's widget areas and afterAll restores them.
	test.describe.configure( { mode: 'serial' } );

	const SIDEBAR = 'panels-e2e-sidebar';
	const OPTIONS = [ 'sidebars_widgets', 'widget_siteorigin-panels-builder' ];
	const RESULT_TITLE = 'Breaker result columns';
	const WIDGET = 'wbreakerwidget';
	const OVERRIDE = /\.e2e-wrap > \.e2e-container[^{]*\{[^}]*max-width:none/;
	const ROW_FLEX = /\.so-panels-full-wrapper[^{]*\{[^}]*display:flex/;
	const saved = {};

	// One layout's own CSS: Page Builder prints each layout's CSS after a /* Layout ID */ comment.
	const layoutCss = async ( page, id ) => {
		const html = await page.content();
		const start = html.indexOf( `/* Layout ${ id } */` );
		expect( start, `layout ${ id } has its own CSS` ).toBeGreaterThan( -1 );
		const rest = html.slice( start + 1 );
		const next = rest.search( /\/\* Layout |<\/style>/ );

		return rest.slice( 0, next === -1 ? undefined : next );
	};
	let admin;
	let resultId;

	// One row of two text cells, stretched or not.
	const twoCells = ( text, stretch ) => ( {
		widgets: [ 0, 1 ].map( ( cell ) => ( {
			text: `${ text } ${ cell + 1 }`,
			panels_info: { class: 'Panels_E2E_Text_Widget', grid: 0, cell, id: cell, style: {} },
		} ) ),
		grids: [ { cells: 2, style: stretch ? { row_stretch: stretch, background: '#00aa55' } : {} } ],
		grid_cells: [ { grid: 0, index: 0, weight: 0.5, style: {} }, { grid: 0, index: 1, weight: 0.5, style: {} } ],
	} );

	// A Layout Builder widget holding a layout, alone in the test widget area.
	const setWidget = async ( panelsData ) => {
		await uiOption( admin, 'widget_siteorigin-panels-builder', { value: { 2: { panels_data: panelsData, builder_id: WIDGET.slice( 1 ) }, _multiwidget: 1 } } );
		await uiOption( admin, 'sidebars_widgets', { value: { wp_inactive_widgets: [], [ SIDEBAR ]: [ 'siteorigin-panels-builder-2' ], array_version: 3 } } );
	};

	const open = async ( browser, path, viewport = { width: 1280, height: 800 } ) => {
		const context = await browser.newContext( { viewport } );
		const page = await context.newPage();
		const separator = path.includes( '?' ) ? '&' : '?';
		await page.goto( siteUrl( `${ path }${ separator }panels_e2e_css_container=1` ) );

		return { context, page };
	};

	// The layout's first row fills a full-width wrapper, and its two cells sit side by side.
	const expectStretchedColumns = async ( page, id ) => {
		await wrapLayout( page, id );
		const geometry = await page.locator( `#pl-${ id }` ).evaluate( ( layoutEl, layoutId ) => {
			const row = layoutEl.querySelector( `#pg-${ layoutId }-0 > .panel-row-style` ).getBoundingClientRect();
			const wrap = layoutEl.closest( '.e2e-wrap' ).getBoundingClientRect();
			const first = document.getElementById( `pgc-${ layoutId }-0-0` ).getBoundingClientRect();
			const second = document.getElementById( `pgc-${ layoutId }-0-1` ).getBoundingClientRect();

			return { row, wrap, first, second };
		}, id );
		expect( geometry.wrap.width ).toBeGreaterThan( 1000 );
		expect( geometry.row.left ).toBeLessThanOrEqual( geometry.wrap.left + 1 );
		expect( geometry.row.right ).toBeGreaterThanOrEqual( geometry.wrap.right - 1 );
		expectSideBySide( geometry.first, geometry.second, geometry.row );
	};

	// Two cells share a line without overlapping, and both fit inside their row.
	const expectSideBySide = ( first, second, row ) => {
		expect( Math.abs( first.top - second.top ) ).toBeLessThanOrEqual( 1 );
		expect( second.left ).toBeGreaterThanOrEqual( first.right - 1 );
		expect( first.left ).toBeGreaterThanOrEqual( row.left - 1 );
		expect( second.right ).toBeLessThanOrEqual( row.right + 1 );
	};

	// The box of the first row's styled wrapper, which holds the cells, and its two cells' boxes.
	const cellRects = ( page, id ) => page.locator( `#pg-${ id }-0 > .panel-row-style` ).evaluate( ( rowEl, layoutId ) => {
		const box = ( el ) => {
			const bounds = el.getBoundingClientRect();

			return { top: bounds.top, left: bounds.left, right: bounds.right, width: bounds.width };
		};

		return [ box( rowEl ), ...[ 0, 1 ].map( ( cell ) => box( document.getElementById( `pgc-${ layoutId }-0-${ cell }` ) ) ) ];
	}, id );

	test.beforeAll( async () => {
		admin = await adminLogin();
		for ( const name of OPTIONS ) {
			saved[ name ] = await uiOption( admin, name );
		}
		resultId = await createPost( admin, 'post', { title: RESULT_TITLE, status: 'publish' } );
		await seedLayout( admin, resultId, twoCells( 'Result', 'full' ) );
		await setWidget( twoCells( 'Footer', 'full' ) );
	} );

	test.afterAll( async () => {
		if ( resultId ) {
			await deletePost( admin, 'post', resultId );
		}
		for ( const name of OPTIONS ) {
			const old = saved[ name ];
			await uiOption( admin, name, old.exists ? { value: old.value } : { exists: false } );
			expect( await uiOption( admin, name ), `${ name } is restored` ).toEqual( old );
		}
		await admin.context.dispose();
	} );

	for ( const [ label, path ] of [
		[ 'a single post', () => `?p=${ resultId }` ],
		[ 'a search page', () => `?s=${ encodeURIComponent( RESULT_TITLE ) }` ],
		[ 'a category archive', () => '?cat=1' ],
	] ) {
		test( `a widget area layout stretches on ${ label }`, async ( { browser } ) => {
			const { context, page } = await open( browser, path() );
			try {
				await expect( page.locator( `#${ SIDEBAR } #pl-${ WIDGET }` ) ).toHaveCount( 1 );
				const css = await layoutCss( page, WIDGET );
				expect( css ).toMatch( OVERRIDE );
				expect( css ).toMatch( ROW_FLEX );
				await expectStretchedColumns( page, WIDGET );
			} finally {
				await context.close();
			}
		} );
	}

	test( 'a result beside a stretched widget area layout stretches too, as in 2.38.0', async ( { browser } ) => {
		const { context, page } = await open( browser, `?s=${ encodeURIComponent( RESULT_TITLE ) }` );
		try {
			await expect( page.locator( `#pl-${ resultId }` ) ).toHaveCount( 1 );
			await expectStretchedColumns( page, resultId );
		} finally {
			await context.close();
		}
	} );

	test( 'a widget area inside the content stretches on a search page', async ( { browser } ) => {
		const { context, page } = await open( browser, `?s=${ encodeURIComponent( RESULT_TITLE ) }&panels_e2e_sidebar_in_content=1` );
		try {
			await expect( page.locator( `#pl-${ WIDGET }` ) ).toHaveCount( 1 );
			await expect( page.locator( `#panels-e2e-sidebar-in-content #pl-${ WIDGET }` ) ).toHaveCount( 1 );
			const css = await layoutCss( page, WIDGET );
			expect( css ).toMatch( OVERRIDE );
			expect( css ).toMatch( ROW_FLEX );
			await expectStretchedColumns( page, WIDGET );
		} finally {
			await context.close();
		}
	} );

	test( 'a stretched result alone prints no override, and its columns sit side by side', async ( { browser } ) => {
		const { context, page } = await open( browser, `?s=${ encodeURIComponent( RESULT_TITLE ) }&panels_e2e_no_widget_area=1` );
		try {
			await expect( page.locator( `#pl-${ resultId }` ) ).toHaveCount( 1 );
			await expect( page.locator( `#pl-${ WIDGET }` ) ).toHaveCount( 0 );
			expect( await page.content() ).not.toMatch( OVERRIDE );
			expect( await layoutCss( page, resultId ) ).toMatch( ROW_FLEX );
			const [ row, first, second ] = await cellRects( page, resultId );
			expectSideBySide( first, second, row );
		} finally {
			await context.close();
		}
	} );

	test( 'a stretched result does not give an unstretched widget area layout the override', async ( { browser } ) => {
		await setWidget( twoCells( 'Footer', false ) );
		try {
			const { context, page } = await open( browser, `?s=${ encodeURIComponent( RESULT_TITLE ) }` );
			try {
				await expect( page.locator( `#pl-${ resultId }` ) ).toHaveCount( 1 );
				await expect( page.locator( `#pl-${ WIDGET }` ) ).toHaveCount( 1 );
				expect( await page.content() ).not.toMatch( OVERRIDE );
			} finally {
				await context.close();
			}
		} finally {
			await setWidget( twoCells( 'Footer', 'full' ) );
		}
	} );

	test( 'a widget area layout stacks its cells full width below the mobile width on an archive', async ( { browser } ) => {
		const { context, page } = await open( browser, '?cat=1', { width: 600, height: 800 } );
		try {
			await expect( page.locator( `#${ SIDEBAR } #pl-${ WIDGET }` ) ).toHaveCount( 1 );
			const [ row, first, second ] = await cellRects( page, WIDGET );
			expect( second.top ).toBeGreaterThan( first.top + 1 );
			expect( Math.abs( first.left - second.left ) ).toBeLessThanOrEqual( 1 );
			expect( first.width ).toBeGreaterThan( row.width * 0.9 );
			expect( second.width ).toBeGreaterThan( row.width * 0.9 );
		} finally {
			await context.close();
		}
	} );

	// The widget area prints inside the content, so the result's CSS is still queued, not yet printed, when the
	// widget area renders the same post again.
	test( 'a result rendered again in a widget area has its CSS generated again with the override', async ( { browser } ) => {
		await setWidget( twoCells( 'Footer', false ) );
		try {
			const { context, page } = await open( browser, `?s=${ encodeURIComponent( RESULT_TITLE ) }&panels_e2e_sidebar_in_content=1&panels_e2e_render_in_sidebar=${ resultId }` );
			try {
				await expect( page.locator( `#panels-e2e-sidebar-in-content #panels-e2e-sidebar-render #pl-${ resultId }` ) ).toHaveCount( 1 );
				await expect( page.locator( `#pl-${ resultId }` ) ).toHaveCount( 2 );
				expect( await layoutCss( page, resultId ) ).toMatch( OVERRIDE );
			} finally {
				await context.close();
			}
		} finally {
			await setWidget( twoCells( 'Footer', 'full' ) );
		}
	} );

	test( 'a result a theme renders itself prints no override', async ( { browser } ) => {
		const { context, page } = await open( browser, `?s=no-such-breaker-post&panels_e2e_render_result=${ resultId }&panels_e2e_no_widget_area=1` );
		try {
			await expect( page.locator( 'body' ) ).toHaveClass( /search/ );
			await expect( page.locator( `#pl-${ resultId }` ) ).toHaveCount( 1 );
			const html = await page.content();
			expect( html ).not.toMatch( OVERRIDE );
			expect( html ).toMatch( ROW_FLEX );
		} finally {
			await context.close();
		}
	} );
} );
