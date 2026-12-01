/**
 * SiteOrigin Layout Block on the block widgets screen (Appearance > Widgets): an edit made in the
 * block's builder must reach the block as soon as the widget dialog closes, so that Update, the save
 * shortcut and the unsaved-changes warning all see it at once. The layout request the builder may
 * send is held until each test releases it, so the timing is the same on every run. Runs as an
 * administrator. Every option this file changes is restored after the run.
 */
const { expect, test } = require( '@playwright/test' );

const {
	adminLogin,
	closeDialog,
	expectNoPageErrors,
	expectOpenDialogs,
	layoutBlock,
	newLoggedInPage,
	openWidgetDialog,
	rest,
	setWidgetText,
	siteUrl,
	uiOption,
} = require( './builder-helpers' );

const SIDEBAR = 'panels-e2e-sidebar';
const OPTIONS = [ 'panels_e2e_classic_widgets', 'sidebars_widgets', 'widget_block', 'siteorigin_widgets_active' ];
const LAYOUT_BLOCK = 'siteorigin-panels/layout-block';

const cell = { grid: 0, index: 0, weight: 1, style: {} };
const textWidget = ( text, id = 0 ) => ( { text, panels_info: { class: 'Panels_E2E_Text_Widget', grid: 0, cell: 0, id, style: {} } } );
const layoutOf = ( widgets ) => ( { widgets, grids: [ { cells: 1, style: {} } ], grid_cells: [ cell ] } );

// The panelsData of the first Layout Block stored in the widget_block option.
const storedLayout = async ( admin ) => {
	const option = ( await uiOption( admin, 'widget_block' ) ).value || {};
	for ( const instance of Object.values( option ) ) {
		const content = instance && typeof instance.content === 'string' ? instance.content : '';
		const match = content.match( /<!-- wp:siteorigin-panels\/layout-block (\{.*\}) \/-->/s );
		if ( match ) {
			return JSON.parse( match[ 1 ] ).panelsData;
		}
	}

	return null;
};

// Store a widget area that holds one Layout Block (block-2) and, optionally, a Paragraph (block-3).
const seedWidgetArea = async ( admin, panelsData, { paragraph = false } = {} ) => {
	const blocks = { 2: { content: layoutBlock( panelsData ) }, _multiwidget: 1 };
	const area = [ 'block-2' ];
	if ( paragraph ) {
		blocks[ 3 ] = { content: '<!-- wp:paragraph --><p>Paragraph one</p><!-- /wp:paragraph -->' };
		area.push( 'block-3' );
	}
	await uiOption( admin, 'widget_block', { value: blocks } );
	// Only the test widget area: WordPress maps the widgets of areas the theme does not register into
	// the registered ones, which would show a stored widget id twice.
	await uiOption( admin, 'sidebars_widgets', { value: { wp_inactive_widgets: [], [ SIDEBAR ]: area, array_version: 3 } } );
};

/**
 * Hold every so_panels_builder_content_json request until release() is called, and count them.
 */
const holdLayoutRequests = async ( page ) => {
	const held = [];
	let sent = 0;
	let finished = 0;
	const isLayoutRequest = ( request ) => request.url().includes( 'admin-ajax.php' ) && ( request.postData() || '' ).includes( 'action=so_panels_builder_content_json' );

	page.on( 'requestfinished', ( request ) => {
		if ( isLayoutRequest( request ) ) {
			finished++;
		}
	} );
	page.on( 'requestfailed', ( request ) => {
		if ( isLayoutRequest( request ) ) {
			finished++;
		}
	} );
	await page.route( '**/wp-admin/admin-ajax.php*', ( route ) => {
		if ( ! isLayoutRequest( route.request() ) ) {
			return route.fallback();
		}
		sent++;
		held.push( route );
	} );

	return {
		sent: () => sent,
		// Let every held request through and wait for their answers. Newest first, unless told
		// otherwise, so an older answer arrives last.
		release: async ( { oldestFirst = false } = {} ) => {
			while ( held.length ) {
				await ( oldestFirst ? held.shift() : held.pop() ).continue();
				await expect.poll( () => finished, { timeout: 20000 } ).toBe( sent - held.length );
			}
			await expect.poll( () => finished, { timeout: 20000 } ).toBe( sent );
		},
	};
};

const blockLayout = ( page ) => page.evaluate( ( name ) => {
	const editor = wp.data.select( 'core/block-editor' );
	const id = editor.getClientIdsWithDescendants().find( ( clientId ) => editor.getBlockName( clientId ) === name );
	return id ? editor.getBlockAttributes( id ).panelsData || null : null;
}, LAYOUT_BLOCK );

const blockText = async ( page ) => {
	const layout = await blockLayout( page );
	const widget = layout && Array.isArray( layout.widgets ) ? layout.widgets.find( ( w ) => w.panels_info && w.panels_info.class === 'Panels_E2E_Text_Widget' ) : null;
	return widget ? widget.text : null;
};

const storedText = async ( admin ) => {
	const layout = await storedLayout( admin );
	const widget = layout ? layout.widgets.find( ( w ) => w.panels_info && w.panels_info.class === 'Panels_E2E_Text_Widget' ) : null;
	return widget ? widget.text : null;
};

const hasUnsavedWidgetAreas = ( page ) => page.evaluate( () => wp.data.select( 'core/edit-widgets' ).getEditedWidgetAreas().length > 0 );

const updateButton = ( page ) => page.locator( '.edit-widgets-header__actions .components-button.is-primary' );

// Wait for the widgets screen to send its save, then for the save to finish.
const expectWidgetsSave = async ( page, save ) => {
	const request = page.waitForRequest( ( r ) => /\/batch\/v1|\/wp\/v2\/widgets/.test( decodeURIComponent( r.url() ) ) && r.method() !== 'GET', { timeout: 10000 } );
	await save();
	await request;
	await page.waitForFunction( () => ! wp.data.select( 'core/edit-widgets' ).isSavingWidgetAreas(), null, { timeout: 20000 } );
};

/**
 * Open the block widgets screen with the test widget area expanded and the Layout Block's builder
 * showing. Returns the builder root.
 */
const openWidgetsScreen = async ( page ) => {
	await page.goto( siteUrl( 'wp-admin/widgets.php' ) );
	await page.waitForFunction( () => window.wp && wp.data && wp.data.select( 'core/edit-widgets' ) && wp.data.select( 'core/edit-widgets' ).getWidgetAreas() );
	await page.evaluate( ( sidebar ) => {
		const prefs = wp.data.dispatch( 'core/preferences' );
		if ( prefs ) {
			prefs.set( 'core/edit-widgets', 'welcomeGuide', false );
		}
		wp.data.dispatch( 'core/edit-widgets' ).setIsWidgetAreaOpen( sidebar, true );
	}, SIDEBAR );
	const overlay = page.locator( '.components-modal__screen-overlay' );
	for ( let i = 0; i < 5 && await overlay.count(); i++ ) {
		await page.keyboard.press( 'Escape' );
		await page.waitForTimeout( 300 );
	}

	// The block opens in preview mode or edit mode, as the site's setting says. Switch it to edit mode.
	await page.waitForFunction( ( name ) => {
		const editor = wp.data.select( 'core/block-editor' );
		return editor.getClientIdsWithDescendants().some( ( clientId ) => editor.getBlockName( clientId ) === name );
	}, LAYOUT_BLOCK, { timeout: 30000 } );
	const clientId = await page.evaluate( ( name ) => {
		const editor = wp.data.select( 'core/block-editor' );
		return editor.getClientIdsWithDescendants().find( ( id ) => editor.getBlockName( id ) === name );
	}, LAYOUT_BLOCK );
	const root = page.locator( `[data-block="${ clientId }"] .siteorigin-panels-layout-block-container` ).first();
	await expect( root ).toBeAttached( { timeout: 30000 } );
	if ( await root.isHidden() ) {
		await page.evaluate( ( id ) => wp.data.dispatch( 'core/block-editor' ).selectBlock( id ), clientId );
		await page.getByRole( 'button', { name: 'Edit layout.' } ).click();
	}
	await expect( root.locator( '.so-builder-toolbar' ) ).toBeVisible( { timeout: 30000 } );
	await expect( root.locator( '.so-widget' ).first() ).toBeVisible();

	return root;
};

// Change the text widget and close its dialog with Done. Wait until the change has left the
// builder: either it is in the block, or the layout request carrying it has been sent.
const editText = async ( page, root, hold, text ) => {
	const sentBefore = hold.sent();
	await setWidgetText( root, root.locator( '.so-widget' ).first(), text, page );
	await expect.poll( async () => hold.sent() > sentBefore || ( await blockText( page ) ) === text, { timeout: 10000 } ).toBe( true );
};

test.describe( 'Layout Block on the block widgets screen', () => {
	let admin;
	let ctx;
	let hold;
	const saved = {};

	test.beforeAll( async () => {
		admin = await adminLogin();
		for ( const name of OPTIONS ) {
			saved[ name ] = await uiOption( admin, name );
		}
		await uiOption( admin, 'panels_e2e_classic_widgets', { exists: false } );
	} );

	test.afterAll( async () => {
		for ( const name of OPTIONS ) {
			const old = saved[ name ];
			await uiOption( admin, name, old.exists ? { value: old.value } : { exists: false } );
			expect( await uiOption( admin, name ), `${ name } is restored` ).toEqual( old );
		}
		await admin.context.dispose();
	} );

	test.beforeEach( async ( { browser } ) => {
		await seedWidgetArea( admin, layoutOf( [ textWidget( 'A' ) ] ) );
		expect( await storedText( admin ) ).toBe( 'A' );
		ctx = await newLoggedInPage( browser, process.env.WP_USERNAME, process.env.WP_PASSWORD );
		hold = await holdLayoutRequests( ctx.page );
	} );

	test.afterEach( async () => {
		if ( ctx ) {
			expectNoPageErrors( ctx.errors );
			await ctx.context.close();
			ctx = null;
		}
	} );

	test( 'the save shortcut right after Done stores the edit', async () => {
		const { page } = ctx;
		const root = await openWidgetsScreen( page );
		await editText( page, root, hold, 'B' );

		await expectWidgetsSave( page, () => page.keyboard.press( 'ControlOrMeta+s' ) );
		expect( await storedText( admin ) ).toBe( 'B' );
	} );

	test( 'Update right after Done stores the edit, and a reload shows it', async () => {
		const { page } = ctx;
		const root = await openWidgetsScreen( page );
		await editText( page, root, hold, 'B' );

		await expectWidgetsSave( page, () => updateButton( page ).click() );
		expect( await storedText( admin ) ).toBe( 'B' );

		await hold.release();
		await openWidgetsScreen( page );
		expect( await blockText( page ) ).toBe( 'B' );
	} );

	test( 'right after Done the widget area has unsaved changes', async () => {
		const { page } = ctx;
		const root = await openWidgetsScreen( page );
		expect( await hasUnsavedWidgetAreas( page ) ).toBe( false );
		await editText( page, root, hold, 'B' );

		// The unsaved-changes warning on leaving the screen reads this same state.
		expect( await hasUnsavedWidgetAreas( page ) ).toBe( true );
	} );

	test( 'an edit back to the saved text is kept over an earlier answer', async () => {
		const { page } = ctx;
		const root = await openWidgetsScreen( page );
		await editText( page, root, hold, 'B' );
		await editText( page, root, hold, 'A' );

		// Any layout request still waiting now gets its answer, the one for "B" last.
		await hold.release();
		await page.waitForTimeout( 500 );
		expect( await blockText( page ) ).toBe( 'A' );

		// The builder marks an edited widget as raw, so the area can stay unsaved here. Save it if so.
		if ( await hasUnsavedWidgetAreas( page ) ) {
			await expectWidgetsSave( page, () => updateButton( page ).click() );
		}
		expect( await storedText( admin ) ).toBe( 'A' );
	} );
} );

/**
 * Widgets Bundle fields whose values have been lost when their sanitizers ran again over stored
 * output (posts, media, select, icon, font). Each is stored once, then sent through its own form in
 * the builder and saved, twice in one session. The stored values must not change. The run mounts the
 * Widgets Bundle (PANELS_E2E_WIDGETS_BUNDLE_ROOT); without it this test fails rather than skips.
 */
test.describe( 'Widgets Bundle fields in a Layout Block on the block widgets screen', () => {
	let admin;
	let ctx;
	let attachmentId;
	const saved = {};

	// The field values to compare, by widget.
	const fieldValues = ( layout ) => {
		const byClass = ( name ) => layout.widgets.find( ( w ) => w.panels_info && w.panels_info.class === name ) || {};
		const button = byClass( 'SiteOrigin_Widget_Button_Widget' );
		const carousel = byClass( 'SiteOrigin_Widget_PostCarousel_Widget' );
		const grid = byClass( 'SiteOrigin_Widgets_ImageGrid_Widget' );

		return {
			buttonIcon: button.button_icon && button.button_icon.icon_selected,
			buttonAlign: button.design && button.design.align,
			buttonFont: button.design && button.design.font,
			// The posts field's form adds its own defaults to the query, so compare the keys it was given.
			carouselPosts: typeof carousel.posts === 'string' ? Object.fromEntries( [ 'post_type', 'orderby', 'order', 'posts_per_page' ].map( ( key ) => [ key, new URLSearchParams( carousel.posts ).get( key ) ] ) ) : carousel.posts,
			carouselDefaultThumbnail: carousel.default_thumbnail,
			gridImages: ( grid.images || [] ).map( ( image ) => image.image ),
		};
	};

	test.beforeAll( async () => {
		admin = await adminLogin();
		for ( const name of OPTIONS ) {
			saved[ name ] = await uiOption( admin, name );
		}
		await uiOption( admin, 'panels_e2e_classic_widgets', { exists: false } );

		const button = await rest( admin, 'GET', '/wp/v2/widget-types/sow-button' );
		expect( button.status, 'the Widgets Bundle is active (set PANELS_E2E_WIDGETS_BUNDLE_ROOT)' ).toBe( 200 );
		const active = saved.siteorigin_widgets_active.exists && saved.siteorigin_widgets_active.value ? saved.siteorigin_widgets_active.value : {};
		await uiOption( admin, 'siteorigin_widgets_active', { value: { ...active, button: true, 'post-carousel': true, 'image-grid': true } } );

		// One image for the media fields.
		const png = Buffer.from( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64' );
		const media = await admin.context.post( siteUrl( 'wp-json/wp/v2/media' ), {
			headers: { 'X-WP-Nonce': admin.nonce, 'Content-Disposition': 'attachment; filename="panels-e2e-1405.png"', 'Content-Type': 'image/png' },
			data: png,
		} );
		expect( media.status(), await media.text() ).toBe( 201 );
		attachmentId = ( await media.json() ).id;
	} );

	test.afterAll( async () => {
		if ( ctx ) {
			await ctx.context.close();
		}
		if ( attachmentId ) {
			await rest( admin, 'DELETE', `/wp/v2/media/${ attachmentId }`, { params: { force: true } } );
		}
		for ( const name of OPTIONS ) {
			const old = saved[ name ];
			await uiOption( admin, name, old.exists ? { value: old.value } : { exists: false } );
			expect( await uiOption( admin, name ), `${ name } is restored` ).toEqual( old );
		}
		await admin.context.dispose();
	} );

	test( 'field values survive two saves in one session and render on the front end', async ( { browser } ) => {
		const info = ( name, id ) => ( { class: name, grid: 0, cell: 0, id, style: {} } );
		const layout = layoutOf( [
			textWidget( 'A', 0 ),
			{
				text: 'Go 1405',
				url: 'https://example.com/',
				button_icon: { icon_selected: 'fontawesome-sow-fas-star', icon_color: '', icon: '' },
				design: { align: 'left', font: 'Arvo', theme: 'flat', button_color: '#41a9d5', text_color: '#ffffff' },
				panels_info: info( 'SiteOrigin_Widget_Button_Widget', 1 ),
			},
			{
				title: 'Carousel 1405',
				default_thumbnail: attachmentId,
				posts: 'post_type=post&orderby=title&order=ASC&posts_per_page=3',
				panels_info: info( 'SiteOrigin_Widget_PostCarousel_Widget', 2 ),
			},
			{
				images: [ { image: attachmentId, title: 'Image 1405', url: '' } ],
				panels_info: info( 'SiteOrigin_Widgets_ImageGrid_Widget', 3 ),
			},
		] );
		await seedWidgetArea( admin, layout, { paragraph: true } );
		const seeded = fieldValues( await storedLayout( admin ) );
		expect( seeded.gridImages, 'the seeded image grid holds the image' ).toEqual( [ attachmentId ] );

		ctx = await newLoggedInPage( browser, process.env.WP_USERNAME, process.env.WP_PASSWORD );
		const { page } = ctx;
		const hold = await holdLayoutRequests( page );
		const root = await openWidgetsScreen( page );

		// Send each Widgets Bundle widget through its form: open it, let it load, close with Done.
		for ( let i = 1; i <= 3; i++ ) {
			const dialog = await openWidgetDialog( root.locator( '.so-widget' ).nth( i ), page );
			await expect( dialog.locator( '.siteorigin-widget-form' ).first() ).toBeVisible( { timeout: 20000 } );
			await expect( dialog.locator( '.so-sidebar .so-visual-styles .style-section-wrapper' ).first() ).toBeAttached( { timeout: 15000 } );
			await closeDialog( page );
			await expectOpenDialogs( page, 0 );
		}
		await editText( page, root, hold, 'B' );

		// Save at once. If the builder still waits on its layout request, let it answer first: the
		// area has nothing to save until then.
		if ( ! ( await hasUnsavedWidgetAreas( page ) ) ) {
			await hold.release();
		}
		await expectWidgetsSave( page, () => updateButton( page ).click() );
		expect( await storedText( admin ) ).toBe( 'B' );
		expect( fieldValues( await storedLayout( admin ) ), 'after the first save' ).toEqual( seeded );

		// A second save in the same session, from an edit to another block in the area.
		await page.evaluate( () => {
			const editor = wp.data.select( 'core/block-editor' );
			const id = editor.getClientIdsWithDescendants().find( ( clientId ) => editor.getBlockName( clientId ) === 'core/paragraph' );
			wp.data.dispatch( 'core/block-editor' ).updateBlockAttributes( id, { content: 'Paragraph two' } );
		} );
		await expectWidgetsSave( page, () => updateButton( page ).click() );
		expect( fieldValues( await storedLayout( admin ) ), 'after the second save' ).toEqual( seeded );
		await hold.release();

		const front = await page.request.get( siteUrl( '' ) );
		expect( front.status() ).toBe( 200 );
		const html = await front.text();
		expect( html ).toContain( 'Go 1405' );
		expect( html ).toContain( 'Paragraph two' );
		expect( html ).not.toMatch( /Fatal error|<b>Warning<\/b>|<b>Notice<\/b>|Warning: |Notice: / );

		expectNoPageErrors( ctx.errors );
	} );
} );
