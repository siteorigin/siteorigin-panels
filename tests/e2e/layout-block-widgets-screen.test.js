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
	holdLayoutRequests,
	layoutBlock,
	newLoggedInPage,
	openWidgetDialog,
	rest,
	setWidgetText,
	siteUrl,
	uiOption,
} = require( './builder-helpers' );

const SIDEBAR = 'panels-e2e-sidebar';
const OPTIONS = [ 'panels_e2e_classic_widgets', 'sidebars_widgets', 'widget_block' ];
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

	// Copy Content sends the same layout request from the builder itself (view/builder.js
	// handleContentChange()). Turn it off, so every held request is the block's own.
	await page.evaluate( () => {
		window.panelsOptions.copy_content = false;
	} );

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

	test( 'leaving the screen right after Done warns about unsaved changes', async () => {
		const { page } = ctx;
		const root = await openWidgetsScreen( page );
		expect( await hasUnsavedWidgetAreas( page ) ).toBe( false );
		await editText( page, root, hold, 'B' );

		// The edit is in the block while every layout request still waits for its answer.
		expect( await blockText( page ) ).toBe( 'B' );
		expect( await hasUnsavedWidgetAreas( page ) ).toBe( true );

		// A reload asks first.
		const dialog = page.waitForEvent( 'dialog', { timeout: 10000 } );
		const reload = page.reload();
		const warning = await dialog;
		expect( warning.type() ).toBe( 'beforeunload' );
		await warning.accept();
		await reload;
		expect( await storedText( admin ), 'nothing was saved' ).toBe( 'A' );
	} );

	test( 'an edit back to the saved text is kept over an earlier answer', async () => {
		const { page } = ctx;
		const root = await openWidgetsScreen( page );
		await hold.watch();
		await editText( page, root, hold, 'B' );
		await editText( page, root, hold, 'A' );

		// Any layout request still waiting now gets its answer, the one for "B" last.
		await hold.release();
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
 * output (posts, media, repeated media, select, icon, font). The widgets are ones the Widgets
 * Bundle turns on by default. Each is stored once, then sent through its own form in
 * the builder and saved, twice in one session. The stored values must stay the values entered, and
 * each widget must render them. Needs the Widgets Bundle (PANELS_E2E_WIDGETS_BUNDLE_ROOT), as the
 * Widgets Bundle integration run in CI sets.
 */
test.describe( 'Widgets Bundle fields in a Layout Block on the block widgets screen', () => {
	test.skip( ! process.env.PANELS_E2E_WIDGETS_BUNDLE_ROOT, 'Requires Widgets Bundle.' );

	let admin;
	let ctx;
	let attachmentId;
	let backgroundId;
	const carouselPostIds = [];
	const saved = {};

	// The field values to compare, by widget.
	const fieldValues = ( layout ) => {
		const byClass = ( name ) => layout.widgets.find( ( w ) => w.panels_info && w.panels_info.class === name ) || {};
		const button = byClass( 'SiteOrigin_Widget_Button_Widget' );
		const carousel = byClass( 'SiteOrigin_Widget_PostCarousel_Widget' );
		const slider = byClass( 'SiteOrigin_Widget_Slider_Widget' );

		return {
			buttonIcon: button.button_icon && button.button_icon.icon_selected,
			buttonAlign: button.design && button.design.align,
			buttonFont: button.design && button.design.font,
			// The posts field's form adds its own defaults to the query, so compare the keys it was given.
			carouselPosts: typeof carousel.posts === 'string' ? Object.fromEntries( [ 'post_type', 'post__in', 'orderby', 'order', 'posts_per_page' ].map( ( key ) => [ key, new URLSearchParams( carousel.posts ).get( key ) ] ) ) : carousel.posts,
			carouselDefaultThumbnail: carousel.default_thumbnail,
			sliderImages: ( slider.frames || [] ).map( ( frame ) => [ frame.background_image, frame.foreground_image ] ),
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

		// Two images for the media fields.
		const png = Buffer.from( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64' );
		const upload = async ( filename ) => {
			const media = await admin.context.post( siteUrl( 'wp-json/wp/v2/media' ), {
				headers: { 'X-WP-Nonce': admin.nonce, 'Content-Disposition': `attachment; filename="${ filename }"`, 'Content-Type': 'image/png' },
				data: png,
			} );
			expect( media.status(), await media.text() ).toBe( 201 );
			return ( await media.json() ).id;
		};
		attachmentId = await upload( 'panels-e2e-1405.png' );
		backgroundId = await upload( 'panels-e2e-1405-background.png' );

		// The carousel's posts: one with its own featured image, and one without, which the carousel
		// shows with the default thumbnail.
		for ( const data of [ { title: 'Carousel post 1405', featured_media: backgroundId }, { title: 'Carousel default 1405' } ] ) {
			const post = await rest( admin, 'POST', '/wp/v2/posts', { data: { status: 'publish', ...data } } );
			expect( post.status, JSON.stringify( post.body ) ).toBe( 201 );
			carouselPostIds.push( post.body.id );
		}

	} );

	test.afterAll( async () => {
		if ( ctx ) {
			await ctx.context.close();
		}
		for ( const id of carouselPostIds ) {
			await rest( admin, 'DELETE', `/wp/v2/posts/${ id }`, { params: { force: true } } );
		}
		for ( const id of [ attachmentId, backgroundId ] ) {
			if ( id ) {
				await rest( admin, 'DELETE', `/wp/v2/media/${ id }`, { params: { force: true } } );
			}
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
				posts: `post_type=post&post__in=${ carouselPostIds.join( ',' ) }&orderby=title&order=ASC&posts_per_page=3`,
				panels_info: info( 'SiteOrigin_Widget_PostCarousel_Widget', 2 ),
			},
			{
				frames: [ { background_image: backgroundId, foreground_image: attachmentId, url: '' } ],
				panels_info: info( 'SiteOrigin_Widget_Slider_Widget', 3 ),
			},
		] );
		const entered = {
			buttonIcon: 'fontawesome-sow-fas-star',
			buttonAlign: 'left',
			buttonFont: 'Arvo',
			carouselPosts: { post_type: 'post', post__in: carouselPostIds.join( ',' ), orderby: 'title', order: 'ASC', posts_per_page: '3' },
			carouselDefaultThumbnail: attachmentId,
			sliderImages: [ [ backgroundId, attachmentId ] ],
		};
		await seedWidgetArea( admin, layout, { paragraph: true } );
		expect( fieldValues( await storedLayout( admin ) ), 'as stored' ).toEqual( entered );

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
		expect( fieldValues( await storedLayout( admin ) ), 'after the first save' ).toEqual( entered );

		// A second save in the same session, from an edit to another block in the area.
		await page.evaluate( () => {
			const editor = wp.data.select( 'core/block-editor' );
			const id = editor.getClientIdsWithDescendants().find( ( clientId ) => editor.getBlockName( clientId ) === 'core/paragraph' );
			wp.data.dispatch( 'core/block-editor' ).updateBlockAttributes( id, { content: 'Paragraph two' } );
		} );
		const secondSave = page.waitForRequest( ( r ) => /\/batch\/v1/.test( decodeURIComponent( r.url() ) ) && r.method() === 'POST' );
		await expectWidgetsSave( page, () => updateButton( page ).click() );
		// The Layout Block widget is sent again: the block still holds the layout as edited, which
		// differs from the stored, sanitized one.
		expect( ( await secondSave ).postData() ).toContain( 'siteorigin-panels/layout-block' );
		expect( fieldValues( await storedLayout( admin ) ), 'after the second save' ).toEqual( entered );
		await hold.release();

		const front = await page.goto( siteUrl( '' ) );
		expect( front.status() ).toBe( 200 );
		const html = await front.text();
		expect( html ).not.toMatch( /Fatal error|<b>Warning<\/b>|<b>Notice<\/b>|Warning: |Notice: / );
		const area = page.locator( '#panels-e2e-sidebar' );
		await expect( area ).toContainText( 'Paragraph two' );

		// The button: its text, left alignment, star icon and font.
		const button = area.locator( '.so-widget-sow-button' );
		await expect( button ).toContainText( 'Go 1405' );
		await expect( button.locator( '.ow-button-base.ow-button-align-left' ) ).toHaveCount( 1 );
		await expect( button.locator( '[data-sow-icon]' ) ).toHaveCount( 1 );
		expect( await button.locator( 'a' ).first().evaluate( ( el ) => getComputedStyle( el ).fontFamily ) ).toContain( 'Arvo' );

		// The carousel: its title, and its post without a featured image shown with the default thumbnail.
		const carousel = area.locator( '.so-widget-sow-post-carousel' );
		await expect( carousel ).toContainText( 'Carousel 1405' );
		await expect( carousel ).toContainText( 'Carousel default 1405' );
		expect( await carousel.innerHTML() ).toMatch( /panels-e2e-1405\.png/ );

		// The slider: the foreground image and the background image.
		const slider = area.locator( '.so-widget-sow-slider' );
		await expect( slider.locator( 'img[src*="panels-e2e-1405.png"]' ).first() ).toBeAttached();
		expect( await slider.innerHTML() ).toContain( 'panels-e2e-1405-background' );

		expectNoPageErrors( ctx.errors );
	} );
} );
