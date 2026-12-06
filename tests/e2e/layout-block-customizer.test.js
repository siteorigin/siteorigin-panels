/**
 * SiteOrigin Layout Block in the Customizer's widget areas (Appearance > Customize > Widgets, block
 * widgets). An edit made in the block's builder must reach the widget setting as soon as the widget
 * dialog closes, so that Publish, the close button and the browser's leave warning all see it.
 * A Layout Block saved by, or previewed for, a user without unfiltered_html must never render a
 * script before Publish: not in the Customizer preview, a shared preview link, or a scheduled publish.
 * The e2e site runs a block theme, so the spec's cookie turns the Customizer's widgets on
 * (tests/playground/mu-plugins/panels-e2e-customizer.php). Every option, user and changeset this
 * file changes is restored or removed after the run.
 */
const { expect, test } = require( '@playwright/test' );

const { adminLogin, deleteUser, rest, siteUrl } = require( './helpers' );
const {
	browserLogin,
	closeDialog,
	createBrowserUser,
	expectNoPageErrors,
	expectOpenDialogs,
	holdLayoutRequests,
	layoutBlock,
	newLoggedInPage,
	openWidgetDialog,
	setWidgetText,
	uiOption,
} = require( './builder-helpers' );

const SIDEBAR = 'panels-e2e-sidebar';
const SETTING = 'widget_block[2]';
const OPTIONS = [ 'panels_e2e_classic_widgets', 'sidebars_widgets', 'widget_block' ];
const COOKIE = { name: 'panels_e2e_customizer_widgets', value: '1' };
const SCRIPT_MARKER = 'panelsE2eCustomizerScript';
// Whether page markup holds an executable script element carrying the marker. Core's own
// settings script carries the sanitized text as data, and some WordPress versions' kses keep a
// removed script's text outside any element; neither counts.
// A script element's own type attribute, read attribute by attribute so another attribute's value
// cannot pass for it.
const scriptType = ( attributes ) => {
	for ( const [ , name, value = '' ] of attributes.matchAll( /([^\s=>]+)(?:\s*=\s*("[^"]*"|'[^']*'|[^\s"'>]+))?/g ) ) {
		if ( name.toLowerCase() === 'type' ) {
			return value.replace( /^["']|["']$/g, '' ).trim().toLowerCase();
		}
	}

	return '';
};
const isDataScript = ( attributes, body ) => [ 'application/json', 'application/ld+json', 'text/template', 'text/html' ].includes( scriptType( attributes ) ) ||
	/^\s*var\s+_wpCustomize\w*Settings\s*=/.test( body );
const hasMarkedScript = ( html ) => [ ...html.matchAll( /<script\b([^>]*)>([\s\S]*?)<\/script\s*>/gi ) ]
	.some( ( [ , attributes, body ] ) => ! isDataScript( attributes, body ) && body.includes( SCRIPT_MARKER ) );
// Any script element in a stored block widget, written as markup or as block attribute JSON.
const SCRIPT_IN_STORAGE = /<script\b|\\u003cscript/i;

const cell = { grid: 0, index: 0, weight: 1, style: {} };
const layoutOf = ( widget ) => ( { widgets: [ widget ], grids: [ { cells: 1, style: {} } ], grid_cells: [ cell ] } );
const textLayout = ( text ) => layoutOf( { text, panels_info: { class: 'Panels_E2E_Text_Widget', grid: 0, cell: 0, id: 0, style: {} } } );
const htmlLayout = ( content ) => layoutOf( { title: '', content, panels_info: { class: 'WP_Widget_Custom_HTML', grid: 0, cell: 0, id: 0, style: {} } } );

// The first widget's text (or Custom HTML content) in a Layout Block's markup.
const layoutText = ( markup ) => {
	const match = String( markup || '' ).match( /<!-- wp:siteorigin-panels\/layout-block (\{.*\}) \/-->/s );
	if ( ! match ) {
		return null;
	}
	const widget = ( JSON.parse( match[ 1 ] ).panelsData || { widgets: [] } ).widgets[ 0 ];

	return widget ? ( widget.text !== undefined ? widget.text : widget.content ) : null;
};

const storedMarkup = async ( admin ) => {
	const option = ( await uiOption( admin, 'widget_block' ) ).value || {};

	return option[ 2 ] && option[ 2 ].content;
};

// Store a widget area that holds one Layout Block, block-2.
const seedWidgetArea = async ( admin, panelsData ) => {
	await uiOption( admin, 'widget_block', { value: { 2: { content: layoutBlock( panelsData ) }, _multiwidget: 1 } } );
	await uiOption( admin, 'sidebars_widgets', { value: { wp_inactive_widgets: [], [ SIDEBAR ]: [ 'block-2' ], array_version: 3 } } );
};

// The Layout Block's markup in the Customizer's widget setting.
const settingMarkup = ( page ) => page.evaluate( ( id ) => {
	const value = wp.customize( id ) ? wp.customize( id ).get() : null;
	if ( ! value ) {
		return null;
	}

	return value.raw_instance ? value.raw_instance.content : value.content;
}, SETTING );

const isSaved = ( page ) => page.evaluate( () => wp.customize.state( 'saved' ).get() );

const withCookie = async ( context ) => {
	await context.addCookies( [ { ...COOKIE, url: siteUrl( '' ) } ] );
};

/**
 * Open the Customizer on the test widget area, with the Layout Block's builder showing. Returns the
 * builder root.
 */
const openCustomizerOnce = async ( page, { copyContent = true } = {} ) => {
	await page.goto( siteUrl( `wp-admin/customize.php?autofocus[section]=sidebar-widgets-${ SIDEBAR }` ) );
	await page.waitForFunction( ( id ) => window.wp && wp.customize && wp.customize( id ) && wp.data && wp.data.select( 'core/block-editor' ), SETTING, { timeout: 60000 } );
	// Core renders a widget area's block editor only while its section is open. Ask for it to open
	// (autofocus may already be opening it); the wait below is for the block itself.
	await page.waitForFunction( ( sidebar ) => !! wp.customize.section( `sidebar-widgets-${ sidebar }` ), SIDEBAR, { timeout: 60000 } );
	await page.evaluate( ( sidebar ) => {
		wp.customize.section( `sidebar-widgets-${ sidebar }` ).expand();
	}, SIDEBAR );
	for ( let i = 0; i < 4; i++ ) {
		const gotIt = page.getByRole( 'button', { name: 'Got it' } );
		if ( await gotIt.isVisible().catch( () => false ) ) {
			await gotIt.click();
		}
		await page.waitForTimeout( 250 );
	}
	await page.waitForFunction( () => {
		const editor = wp.data.select( 'core/block-editor' );
		return editor.getClientIdsWithDescendants().some( ( id ) => editor.getBlockName( id ) === 'siteorigin-panels/layout-block' );
	}, null, { timeout: 60000 } );
	const clientId = await page.evaluate( () => {
		const editor = wp.data.select( 'core/block-editor' );
		return editor.getClientIdsWithDescendants().find( ( id ) => editor.getBlockName( id ) === 'siteorigin-panels/layout-block' );
	} );
	const root = page.locator( `[data-block="${ clientId }"] .siteorigin-panels-layout-block-container` ).first();
	await expect( root ).toBeAttached( { timeout: 30000 } );
	if ( await root.isHidden() ) {
		await page.evaluate( ( id ) => wp.data.dispatch( 'core/block-editor' ).selectBlock( id ), clientId );
		await page.getByRole( 'button', { name: 'Edit layout.' } ).click();
	}
	await expect( root.locator( '.so-builder-toolbar' ) ).toBeVisible( { timeout: 30000 } );
	await expect( root.locator( '.so-widget' ).first() ).toBeVisible();
	if ( ! copyContent ) {
		await page.evaluate( () => {
			window.panelsOptions.copy_content = false;
		} );
	}

	return root;
};

/**
 * Open the Customizer, trying a second time when the first load does not show the Layout Block:
 * the Playground site now and then drops a fresh login, or renders the widget area late.
 * `credentials` logs the page in again when it lands on the login screen.
 */
const openCustomizer = async ( page, options = {}, credentials = null ) => {
	try {
		return await openCustomizerOnce( page, options );
	} catch ( error ) {
		if ( credentials && page.url().includes( 'wp-login.php' ) ) {
			await browserLogin( page, credentials.username, credentials.password );
		}

		return openCustomizerOnce( page, options );
	}
};

const editText = ( page, root, text ) => setWidgetText( root, root.locator( '.so-widget' ).first(), text, page );

const editHtml = async ( page, root, content ) => {
	const dialog = await openWidgetDialog( root.locator( '.so-widget' ).first(), page );
	await expect( dialog.locator( '.so-sidebar .so-visual-styles .style-section-wrapper' ).first() ).toBeAttached( { timeout: 15000 } );
	const field = dialog.locator( 'textarea[name$="[content]"]' );
	await expect( field ).toBeAttached( { timeout: 15000 } );
	// In the Customizer the Custom HTML form runs the code editor, which writes its own content back
	// into the textarea; type into the editor there, and into the textarea elsewhere.
	await dialog.evaluate( ( el, value ) => {
		const editor = el.querySelector( '.CodeMirror' );
		if ( editor && editor.CodeMirror ) {
			editor.CodeMirror.setValue( value );
			editor.CodeMirror.save();
		}
		const textarea = el.querySelector( 'textarea[name$="[content]"]' );
		textarea.value = value;
		textarea.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	}, content );
	await closeDialog( page );
	await expectOpenDialogs( page, 0 );
};

// The edit is in the widget setting right after Done.
const expectInSettingAtDone = async ( page, expected ) => {
	await expect.poll( async () => layoutText( await settingMarkup( page ) ), { timeout: 3000 } ).toContain( expected );
};

const publish = async ( page ) => {
	await expect( page.locator( '#save' ) ).toBeEnabled();
	await page.locator( '#save' ).click();
	await page.waitForFunction( () => wp.customize.state( 'saved' ).get() && ! wp.customize.state( 'saving' ).get(), null, { timeout: 60000 } );
};

// Save the changeset with a status other than publish, as the Publish menu does. Returns its UUID.
const saveChangeset = ( page, status, date ) => page.evaluate( ( args ) => new Promise( ( resolve, reject ) => {
	if ( args.date ) {
		wp.customize.state( 'selectedChangesetDate' ).set( args.date );
	}
	wp.customize.state( 'selectedChangesetStatus' ).set( args.status );
	wp.customize.previewer.save().done( () => resolve( wp.customize.settings.changeset.uuid ) ).fail( reject );
} ), { status, date } );

// The Customizer preview's markup, once it shows the expected text.
// The Customizer preview. While it refreshes there are two iframes; wait for the new one alone.
const previewFrame = async ( page ) => {
	await expect( page.locator( '#customize-preview iframe' ) ).toHaveCount( 1, { timeout: 30000 } );

	return page.frameLocator( '#customize-preview iframe' );
};

// The preview's widget area markup, once it shows the text. Polled, since the preview can refresh
// again while it is read.
const previewHtml = async ( page, text ) => {
	let html = '';
	await expect.poll( async () => {
		html = await ( await previewFrame( page ) ).locator( `#${ SIDEBAR }` ).evaluate( ( el ) => el.innerHTML ).catch( () => '' );
		return html;
	}, { timeout: 30000 } ).toContain( text );

	return html;
};

test.describe( 'Layout Block in the Customizer', () => {
	// A first Customizer load can wait 60 seconds before openCustomizer tries again; leave room for both.
	test.describe.configure( { timeout: 180_000 } );

	let admin;
	let ctx;
	const saved = {};
	// The restricted user option before the run; null until it has been read.
	let savedRestricted = null;
	const users = [];
	// Changesets this run saved, by UUID; each test deletes its own.
	let changesets = [];

	test.beforeAll( async () => {
		admin = await adminLogin();
		for ( const name of OPTIONS ) {
			saved[ name ] = await uiOption( admin, name );
		}
		const snapshot = await rest( admin, 'POST', '/panels-e2e/v1/customizer', { data: {} } );
		expect( snapshot.status, JSON.stringify( snapshot.body ) ).toBe( 200 );
		expect( Number.isInteger( snapshot.body.restricted_user ), 'the restricted user option is read' ).toBe( true );
		savedRestricted = snapshot.body.restricted_user;
		await uiOption( admin, 'panels_e2e_classic_widgets', { exists: false } );
	} );

	test.afterAll( async () => {
		if ( savedRestricted !== null ) {
			const restored = await rest( admin, 'POST', '/panels-e2e/v1/customizer', { data: { restricted_user: savedRestricted } } );
			expect( restored.body.restricted_user, 'the restricted user option is restored' ).toBe( savedRestricted );
		}
		for ( const id of users ) {
			await deleteUser( admin, id );
		}
		for ( const name of OPTIONS ) {
			const old = saved[ name ];
			await uiOption( admin, name, old.exists ? { value: old.value } : { exists: false } );
			expect( await uiOption( admin, name ), `${ name } is restored` ).toEqual( old );
		}
		await admin.context.dispose();
	} );

	test.afterEach( async () => {
		const errors = ctx ? ctx.errors : [];
		try {
			if ( ctx ) {
				// The session's own changeset too: the Customizer resumes the latest draft.
				const own = await ctx.page.evaluate( () => window.wp && wp.customize && wp.customize.settings ? wp.customize.settings.changeset.uuid : null ).catch( () => null );
				if ( own ) {
					changesets.push( own );
				}
				await ctx.context.close();
			}
		} finally {
			ctx = null;
			// Every changeset is attempted, whatever happens to the others; then each must be gone.
			// An unsaved session changeset has no post, so it reads as gone too.
			const left = [];
			for ( const uuid of new Set( changesets ) ) {
				await rest( admin, 'POST', '/panels-e2e/v1/customizer', { data: { delete_changeset: uuid } } ).catch( () => null );
				const read = await rest( admin, 'POST', '/panels-e2e/v1/customizer', { data: { read_changeset: uuid } } ).catch( () => null );
				if ( ! read || read.status !== 404 ) {
					left.push( uuid );
				}
			}
			changesets = [];
			expect( left, 'every changeset the test saved is deleted' ).toEqual( [] );
			if ( savedRestricted !== null ) {
				const restored = await rest( admin, 'POST', '/panels-e2e/v1/customizer', { data: { restricted_user: savedRestricted } } );
				expect( restored.body.restricted_user, 'the restricted user option is restored' ).toBe( savedRestricted );
			}
		}
		expectNoPageErrors( errors );
	} );

	const openAsAdmin = async ( browser ) => {
		ctx = await newLoggedInPage( browser, process.env.WP_USERNAME, process.env.WP_PASSWORD );
		ctx.credentials = { username: process.env.WP_USERNAME, password: process.env.WP_PASSWORD };
		await withCookie( ctx.context );

		return ctx.page;
	};

	// A second administrator without unfiltered_html, as a multisite site administrator is.
	const openAsRestricted = async ( browser ) => {
		const user = await createBrowserUser( admin, 'administrator' );
		users.push( user.userId );
		const denied = await rest( admin, 'POST', '/panels-e2e/v1/customizer', { data: { restricted_user: user.userId } } );
		expect( denied.body.restricted_user ).toBe( user.userId );
		ctx = await newLoggedInPage( browser, user.username, user.password );
		ctx.credentials = user;
		await withCookie( ctx.context );

		return ctx.page;
	};

	test( 'an edit is a Customizer change as soon as the dialog closes', async ( { browser } ) => {
		await seedWidgetArea( admin, textLayout( 'A' ) );
		const page = await openAsAdmin( browser );
		const root = await openCustomizer( page, {}, ctx.credentials );
		// Copy Content stays on, as shipped; every layout request is held.
		const hold = await holdLayoutRequests( page );

		await editText( page, root, 'B' );
		await expectInSettingAtDone( page, 'B' );
		expect( await isSaved( page ) ).toBe( false );
		await expect( page.locator( '#save' ) ).toBeEnabled();

		// The close button asks first. The confirm opens during the click, so it is answered by a
		// handler set before the click.
		let asked = null;
		page.once( 'dialog', async ( dialog ) => {
			asked = dialog.type();
			await dialog.dismiss();
		} );
		await page.locator( '.customize-controls-close' ).click();
		await expect.poll( () => asked ).toBe( 'confirm' );
		await expect( page ).toHaveURL( /customize\.php/ );

		await publish( page );
		expect( layoutText( await storedMarkup( admin ) ) ).toBe( 'B' );
		await hold.release();
	} );

	test( 'the block sends no layout request of its own', async ( { browser } ) => {
		await seedWidgetArea( admin, textLayout( 'A' ) );
		const page = await openAsAdmin( browser );
		// With Copy Content off, any layout request would be the block's.
		const root = await openCustomizer( page, { copyContent: false }, ctx.credentials );
		const hold = await holdLayoutRequests( page );

		await editText( page, root, 'B' );
		await expectInSettingAtDone( page, 'B' );
		expect( hold.sent() ).toBe( 0 );
		await hold.release();
	} );

	test( 'leaving the page right after Done warns', async ( { browser } ) => {
		await seedWidgetArea( admin, textLayout( 'A' ) );
		const page = await openAsAdmin( browser );
		const root = await openCustomizer( page, {}, ctx.credentials );
		const hold = await holdLayoutRequests( page );

		await editText( page, root, 'B' );
		const dialog = page.waitForEvent( 'dialog', { timeout: 10000 } );
		const reload = page.reload();
		const warning = await dialog;
		expect( warning.type() ).toBe( 'beforeunload' );
		await warning.accept();
		await reload;
		expect( layoutText( await storedMarkup( admin ) ), 'nothing was published' ).toBe( 'A' );
		await hold.release();
	} );

	test( 'an edit survives switching sections before Publish', async ( { browser } ) => {
		await seedWidgetArea( admin, textLayout( 'A' ) );
		const page = await openAsAdmin( browser );
		const root = await openCustomizer( page, {}, ctx.credentials );
		const hold = await holdLayoutRequests( page );

		await editText( page, root, 'B' );
		await page.evaluate( ( sidebar ) => new Promise( ( resolve ) => {
			wp.customize.section( 'title_tagline' ).expand( {
				completeCallback: () => wp.customize.section( `sidebar-widgets-${ sidebar }` ).expand( { completeCallback: resolve } ),
			} );
		} ), SIDEBAR );
		await expectInSettingAtDone( page, 'B' );

		await publish( page );
		expect( layoutText( await storedMarkup( admin ) ) ).toBe( 'B' );
		await hold.release();
	} );

	test( 'a user without unfiltered_html never previews or publishes a script', async ( { browser } ) => {
		await seedWidgetArea( admin, htmlLayout( '<p>Old</p>' ) );
		const page = await openAsRestricted( browser );
		const root = await openCustomizer( page, {}, ctx.credentials );

		await editHtml( page, root, `<p>Kept text</p><script>window.${ SCRIPT_MARKER } = 1;</script>` );

		// The Customizer preview.
		const html = await previewHtml( page, 'Kept text' );
		expect( hasMarkedScript( html ) ).toBe( false );

		// A shared preview link, opened logged out.
		const uuid = await saveChangeset( page, 'draft' );
		changesets.push( uuid );
		// The draft keeps the layout (#1484).
		const draft = await rest( admin, 'POST', '/panels-e2e/v1/customizer', { data: { read_changeset: uuid } } );
		expect( draft.body.status ).toBe( 'draft' );
		expect( JSON.stringify( draft.body.data[ SETTING ] ) ).toContain( 'Kept text' );
		const anonymous = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		try {
			await withCookie( anonymous );
			const response = await anonymous.request.get( siteUrl( `?customize_changeset_uuid=${ uuid }` ) );
			const body = await response.text();
			expect( body ).toContain( 'Kept text' );
			expect( hasMarkedScript( body ) ).toBe( false );
		} finally {
			await anonymous.close();
		}

		// The same draft, previewed by an administrator who has unfiltered_html.
		const capable = await newLoggedInPage( browser, process.env.WP_USERNAME, process.env.WP_PASSWORD );
		try {
			await withCookie( capable.context );
			const response = await capable.context.request.get( siteUrl( `?customize_changeset_uuid=${ uuid }` ) );
			const body = await response.text();
			expect( body ).toContain( 'Kept text' );
			expect( hasMarkedScript( body ), 'the author lacks unfiltered_html, so the stricter rule applies' ).toBe( false );
		} finally {
			await capable.context.close();
		}

		// Publish.
		await saveChangeset( page, 'publish' );
		await page.waitForFunction( () => wp.customize.state( 'saved' ).get(), null, { timeout: 60000 } );
		const stored = await storedMarkup( admin );
		expect( layoutText( stored ) ).toContain( 'Kept text' );
		expect( stored ).not.toMatch( SCRIPT_IN_STORAGE );
	} );

	test( 'a bare ampersand from a user without unfiltered_html survives the preview and Publish', async ( { browser } ) => {
		await seedWidgetArea( admin, textLayout( 'A' ) );
		const page = await openAsRestricted( browser );
		const root = await openCustomizer( page, {}, ctx.credentials );

		await editText( page, root, 'Fish & chips' );
		await expectInSettingAtDone( page, 'Fish & chips' );
		await expect.poll( async () => ( await previewFrame( page ) ).locator( `#${ SIDEBAR }` ).innerText().catch( () => '' ), { timeout: 30000 } ).toContain( 'Fish & chips' );
		const frame = await previewFrame( page );
		await expect( frame.locator( `#${ SIDEBAR }` ) ).not.toContainText( 'Fish &amp; chips' );

		await publish( page );
		expect( layoutText( await storedMarkup( admin ) ) ).toBe( 'Fish & chips' );
	} );

	test( 'a scheduled changeset from a user without unfiltered_html publishes no script', async ( { browser } ) => {
		await seedWidgetArea( admin, htmlLayout( '<p>Old</p>' ) );
		const page = await openAsRestricted( browser );
		const root = await openCustomizer( page, {}, ctx.credentials );

		await editHtml( page, root, `<p>Kept text</p><script>window.${ SCRIPT_MARKER } = 1;</script>` );
		await expectInSettingAtDone( page, 'Kept text' );
		const uuid = await saveChangeset( page, 'future', '2099-01-01 00:00:00' );
		changesets.push( uuid );

		const published = await rest( admin, 'POST', '/panels-e2e/v1/customizer', { data: { publish_changeset: uuid } } );
		expect( published.status, JSON.stringify( published.body ) ).toBe( 200 );
		expect( published.body.before ).toBe( 'future' );
		const stored = await storedMarkup( admin );
		expect( layoutText( stored ) ).toContain( 'Kept text' );
		expect( stored ).not.toMatch( SCRIPT_IN_STORAGE );
	} );
} );
