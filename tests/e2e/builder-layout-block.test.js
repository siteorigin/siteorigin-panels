/**
 * SiteOrigin Layout Block in the block editor: add a row and widgets in the block's builder, save, and
 * check the stored block attribute, the front-end page and a reload. Runs as an administrator and as
 * an author. Then, with the block's layout requests held, check that saving stays locked until every
 * request has its answer, that the newest edit wins, and that a failed answer keeps the layout.
 */
const { expect, test } = require( '@playwright/test' );

const {
	addRow,
	addWidget,
	adminLogin,
	closeDialog,
	createBrowserUser,
	createPost,
	deletePost,
	deleteUser,
	expectNoPageErrors,
	expectOpenDialogs,
	holdLayoutRequests,
	layoutBlock,
	newLoggedInPage,
	openWidgetDialog,
	rawStorage,
	setWidgetText,
	siteUrl,
} = require( './builder-helpers' );

const TEXTS = [ 'Block text one', 'Block text two' ];

// The Layout Block render id is made with uniqid() when no builder_id is stored.
const withoutRenderId = ( value ) => JSON.stringify( value ).replace( /\bgb(\d*)-[0-9a-f]{13}\b/g, 'gb$1-UNIQID' );

/**
 * The document that holds the block canvas: the editor-canvas iframe when the editor is iframed.
 */
const canvasOf = async ( page ) => ( await page.locator( 'iframe[name="editor-canvas"]' ).count() )
	? page.frameLocator( 'iframe[name="editor-canvas"]' )
	: page;

// A first visit can open the welcome guide or another editor modal over the canvas. Close them.
const closeEditorModals = async ( page ) => {
	await page.evaluate( () => {
		const prefs = window.wp.data.dispatch( 'core/preferences' );
		if ( prefs ) {
			prefs.set( 'core/edit-post', 'welcomeGuide', false );
			prefs.set( 'core', 'enableChoosePatternModal', false );
		}
	} );
	const overlay = page.locator( '.components-modal__screen-overlay' );
	for ( let i = 0; i < 5; i++ ) {
		await page.waitForTimeout( 500 );
		if ( ! ( await overlay.count() ) ) {
			return;
		}
		await page.keyboard.press( 'Escape' );
	}
	await expect( overlay ).toHaveCount( 0 );
};

const waitForEditor = ( page ) => page.waitForFunction( () => window.wp && wp.data && wp.data.select( 'core/editor' ) && wp.data.select( 'core/editor' ).getCurrentPostId() && wp.data.select( 'core/block-editor' ) );

// The builder sends each change to the server and locks saving until the answer is in the block.
const waitForBlockLayout = ( page, widgetCount ) => page.waitForFunction( ( count ) => {
	const block = wp.data.select( 'core/block-editor' ).getBlocks().find( ( b ) => b.name === 'siteorigin-panels/layout-block' );
	const pd = block && block.attributes.panelsData;
	return !! pd && Array.isArray( pd.widgets ) && pd.widgets.filter( ( w ) => w.text ).length === count && ! wp.data.select( 'core/editor' ).isPostSavingLocked();
}, widgetCount, { timeout: 20000 } );

const waitForSaved = ( page ) => page.waitForFunction( () => {
	const editor = wp.data.select( 'core/editor' );
	return ! editor.isSavingPost() && ! editor.isAutosavingPost() && editor.didPostSaveRequestSucceed() && ! editor.isEditedPostDirty();
}, null, { timeout: 30000 } );

for ( const role of [ 'administrator', 'author' ] ) {
	test.describe( `Layout Block as ${ role }`, () => {
		// Each test builds on the one before it.
		test.describe.configure( { mode: 'serial' } );

		let admin;
		let user = null;
		let ctx;
		let postId;
		let stored;

		test.beforeAll( async ( { browser } ) => {
			admin = await adminLogin();
			let username = process.env.WP_USERNAME;
			let password = process.env.WP_PASSWORD;

			if ( role !== 'administrator' ) {
				user = await createBrowserUser( admin, role );
				( { username, password } = user );
			}

			ctx = await newLoggedInPage( browser, username, password );
		} );

		test.afterAll( async () => {
			if ( postId ) {
				await deletePost( admin, 'post', postId );
			}

			if ( user ) {
				await deleteUser( admin, user.userId );
			}

			if ( ctx ) {
				await ctx.context.close();
			}
			await admin.context.dispose();
		} );

		test( 'build a layout in the block and publish', async () => {
			const { page } = ctx;
			await page.goto( siteUrl( 'wp-admin/post-new.php?block-editor' ) );
			await waitForEditor( page );
			await closeEditorModals( page );
			postId = await page.evaluate( () => wp.data.select( 'core/editor' ).getCurrentPostId() );
			await page.evaluate( ( title ) => {
				wp.data.dispatch( 'core/editor' ).editPost( { title } );
				wp.data.dispatch( 'core/block-editor' ).insertBlock( wp.blocks.createBlock( 'siteorigin-panels/layout-block' ) );
			}, `Layout Block ${ role }` );

			const canvas = await canvasOf( page );
			const root = canvas.locator( '.siteorigin-panels-layout-block-container' );
			await expect( root.locator( '.so-builder-toolbar' ) ).toBeVisible( { timeout: 30000 } );

			// Dialogs open in the editor's top document, not in the canvas.
			const row = await addRow( root, 2, page );
			for ( let i = 0; i < TEXTS.length; i++ ) {
				const widget = await addWidget( root, row.locator( '.so-cells .cell' ).nth( i ), 'Panels_E2E_Text_Widget', page );
				await setWidgetText( root, widget, TEXTS[ i ], page );
			}
			await waitForBlockLayout( page, 2 );

			await page.locator( '.editor-post-publish-panel__toggle, .editor-post-publish-button' ).first().click();
			const confirm = page.locator( '.editor-post-publish-panel__header-publish-button button, .editor-post-publish-panel__header-publish-button .components-button' ).first();
			await confirm.click();
			await waitForSaved( page );
			expectNoPageErrors( ctx.errors );
		} );

		test( 'stored block attribute', async () => {
			const raw = await rawStorage( admin, postId );
			expect( raw.meta_rows, 'no panels_data post meta' ).toBe( 0 );
			expect( raw.blocks ).toHaveLength( 1 );
			stored = raw.blocks[ 0 ];
			expect( stored.grids ).toHaveLength( 1 );
			expect( stored.grid_cells ).toHaveLength( 2 );
			expect( stored.widgets.map( ( w ) => w.text ) ).toEqual( TEXTS );
			expect( stored.widgets.map( ( w ) => Number( w.panels_info.cell ) ) ).toEqual( [ 0, 1 ] );
		} );

		test( 'front-end page', async () => {
			const { page } = ctx;
			await page.goto( siteUrl( `?p=${ postId }` ) );
			for ( const text of TEXTS ) {
				await expect( page.locator( '.panels-e2e-text', { hasText: text } ) ).toHaveCount( 1 );
			}
			expectNoPageErrors( ctx.errors );
		} );

		test( 'reload, valid block, save again', async () => {
			const { page } = ctx;
			await page.goto( siteUrl( `wp-admin/post.php?post=${ postId }&action=edit` ) );
			await waitForEditor( page );
			await page.waitForFunction( () => wp.data.select( 'core/block-editor' ).getBlocks().length > 0 );

			const blocks = await page.evaluate( () => wp.data.select( 'core/block-editor' ).getBlocks().map( ( b ) => ( { name: b.name, isValid: b.isValid } ) ) );
			expect( blocks ).toEqual( [ { name: 'siteorigin-panels/layout-block', isValid: true } ] );

			const canvas = await canvasOf( page );
			const root = canvas.locator( '.siteorigin-panels-layout-block-container' );
			await expect( root.locator( '.so-row-container' ) ).toHaveCount( 1, { timeout: 30000 } );
			await expect( root.locator( '.so-cells .cell' ) ).toHaveCount( 2 );
			await expect( root.locator( '.so-widget' ) ).toHaveCount( 2 );
			for ( const text of TEXTS ) {
				await expect( root.locator( '.so-widget', { hasText: text } ) ).toHaveCount( 1 );
			}
			await expect( canvas.locator( '.block-editor-warning' ) ).toHaveCount( 0 );
			await expect( page.locator( '.block-editor-warning' ) ).toHaveCount( 0 );

			// Make the post dirty with a title change, then save with the editor's save control.
			await page.evaluate( () => wp.data.dispatch( 'core/editor' ).editPost( { title: wp.data.select( 'core/editor' ).getEditedPostAttribute( 'title' ) + ' again' } ) );
			await page.locator( '.editor-post-publish-button' ).first().click();
			await waitForSaved( page );

			const raw = await rawStorage( admin, postId );
			expect( raw.meta_rows ).toBe( 0 );
			expect( raw.blocks ).toHaveLength( 1 );
			expect( withoutRenderId( raw.blocks[ 0 ] ) ).toBe( withoutRenderId( stored ) );
			expectNoPageErrors( ctx.errors );
		} );
	} );
}

const LAYOUT_BLOCK = 'siteorigin-panels/layout-block';
const textLayout = ( text ) => ( {
	widgets: [ { text, panels_info: { class: 'Panels_E2E_Text_Widget', grid: 0, cell: 0, id: 0, style: {} } } ],
	grids: [ { cells: 1, style: {} } ],
	grid_cells: [ { grid: 0, index: 0, weight: 1, style: {} } ],
} );

const layoutBlockId = ( page ) => page.evaluate( ( name ) => {
	const editor = wp.data.select( 'core/block-editor' );
	return editor.getClientIdsWithDescendants().find( ( id ) => editor.getBlockName( id ) === name );
}, LAYOUT_BLOCK );

// The first text widget in the Layout Block's attribute, or null when the block has no layout.
const blockWidget = ( page ) => page.evaluate( ( name ) => {
	const editor = wp.data.select( 'core/block-editor' );
	const id = editor.getClientIdsWithDescendants().find( ( clientId ) => editor.getBlockName( clientId ) === name );
	const layout = id ? editor.getBlockAttributes( id ).panelsData : null;
	return layout && Array.isArray( layout.widgets ) ? layout.widgets.find( ( w ) => w.panels_info && w.panels_info.class === 'Panels_E2E_Text_Widget' ) || null : null;
}, LAYOUT_BLOCK );

const blockText = async ( page ) => {
	const widget = await blockWidget( page );
	return widget ? widget.text : null;
};

const savingLocked = ( page ) => page.evaluate( () => wp.data.select( 'core/editor' ).isPostSavingLocked() );

test.describe( 'Layout Block layout requests in the post editor', () => {
	let admin;
	let ctx;
	let hold;
	let postId;
	let root;

	test.beforeAll( async () => {
		admin = await adminLogin();
	} );

	test.afterAll( async () => {
		await admin.context.dispose();
	} );

	test.beforeEach( async ( { browser } ) => {
		postId = await createPost( admin, 'post', { title: 'Layout Block requests', content: layoutBlock( textLayout( 'A' ) ) } );
		ctx = await newLoggedInPage( browser, process.env.WP_USERNAME, process.env.WP_PASSWORD );
		const { page } = ctx;
		hold = await holdLayoutRequests( page );
		await page.goto( siteUrl( `wp-admin/post.php?post=${ postId }&action=edit` ) );
		await waitForEditor( page );
		await closeEditorModals( page );
		await page.waitForFunction( ( name ) => {
			const editor = wp.data.select( 'core/block-editor' );
			return editor.getClientIdsWithDescendants().some( ( id ) => editor.getBlockName( id ) === name );
		}, LAYOUT_BLOCK );

		// The block opens in preview mode or edit mode, as the site's setting says. Switch it to edit mode.
		const clientId = await layoutBlockId( page );
		const canvas = await canvasOf( page );
		root = canvas.locator( `[data-block="${ clientId }"] .siteorigin-panels-layout-block-container` ).first();
		await expect( root ).toBeAttached( { timeout: 30000 } );
		if ( await root.isHidden() ) {
			await page.evaluate( ( id ) => wp.data.dispatch( 'core/block-editor' ).selectBlock( id ), clientId );
			await page.getByRole( 'button', { name: 'Edit layout.' } ).click();
		}
		await expect( root.locator( '.so-widget' ).first() ).toBeVisible( { timeout: 30000 } );
		expect( await blockText( page ) ).toBe( 'A' );

		// Copy Content sends the same layout request from the builder itself (view/builder.js
		// handleContentChange()). Turn it off, so every held request is the block's own.
		await page.evaluate( () => {
			window.panelsOptions.copy_content = false;
		} );
		await hold.watch();
		expect( await savingLocked( page ) ).toBe( false );
	} );

	test.afterEach( async () => {
		if ( ctx ) {
			expectNoPageErrors( ctx.errors );
			await ctx.context.close();
			ctx = null;
		}
		if ( postId ) {
			await deletePost( admin, 'post', postId );
			postId = null;
		}
	} );

	// Change the text widget and close its dialog with Done, then wait for its layout request.
	const editText = async ( page, text ) => {
		const sentBefore = hold.sent();
		await setWidgetText( root, root.locator( '.so-widget' ).first(), text, page );
		await expect.poll( () => hold.sent(), { timeout: 10000 } ).toBeGreaterThan( sentBefore );
	};

	test( 'saving stays locked until every layout request has its answer', async () => {
		const { page } = ctx;
		await editText( page, 'B' );
		await editText( page, 'C' );
		expect( await savingLocked( page ) ).toBe( true );

		// Answer every request but the newest, oldest first.
		while ( hold.held() > 1 ) {
			await hold.releaseOne();
		}
		expect( await savingLocked( page ), 'one request still waits' ).toBe( true );

		await hold.releaseOne();
		await expect.poll( () => savingLocked( page ) ).toBe( false );
		expect( await blockText( page ) ).toBe( 'C' );
	} );

	test( 'an older answer arriving last does not replace a newer edit', async () => {
		const { page } = ctx;
		await editText( page, 'B' );
		await editText( page, 'C' );

		await hold.release();
		await expect.poll( () => savingLocked( page ) ).toBe( false );
		expect( await blockText( page ) ).toBe( 'C' );
	} );

	test( 'an edit back to the first text is kept over an earlier answer', async () => {
		const { page } = ctx;
		await editText( page, 'B' );
		await editText( page, 'A' );

		await hold.release();
		await expect.poll( () => savingLocked( page ) ).toBe( false );
		expect( await blockText( page ) ).toBe( 'A' );

		// Saved and stored as "A".
		await page.evaluate( () => wp.data.dispatch( 'core/editor' ).savePost() );
		await waitForSaved( page );
		const raw = await rawStorage( admin, postId );
		expect( raw.blocks ).toHaveLength( 1 );
		expect( raw.blocks[ 0 ].widgets.map( ( w ) => w.text ) ).toEqual( [ 'A' ] );
	} );

	test( 'a failed answer keeps the layout and unlocks saving', async () => {
		const { page } = ctx;

		// The shape the server answers with when it cannot read the layout.
		await editText( page, 'B' );
		await hold.release( { fulfill: { status: 200, contentType: 'application/json', body: JSON.stringify( { post_content: '', preview: '', sanitized_panels_data: '' } ) } } );
		await expect.poll( () => savingLocked( page ) ).toBe( false );
		expect( await blockText( page ), 'the layout is kept' ).toBe( 'A' );

		await editText( page, 'C' );
		await hold.release( { fulfill: { status: 500, contentType: 'text/html', body: 'Server error' } } );
		await expect.poll( () => savingLocked( page ) ).toBe( false );
		expect( await blockText( page ), 'the layout is kept' ).toBe( 'A' );

		// The next edit goes through.
		await editText( page, 'D' );
		await hold.release();
		await expect.poll( () => blockText( page ) ).toBe( 'D' );
	} );

	test( 'two edits to a widget style both reach the block', async () => {
		const { page } = ctx;
		for ( const value of [ 'panels-e2e-one', 'panels-e2e-two' ] ) {
			const sentBefore = hold.sent();
			const dialog = await openWidgetDialog( root.locator( '.so-widget' ).first(), page );
			const classField = dialog.locator( 'input[name="style[class]"]' );
			await expect( classField ).toBeAttached( { timeout: 15000 } );
			await classField.evaluate( ( el, v ) => {
				el.value = v;
				el.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			}, value );
			await closeDialog( page );
			await expectOpenDialogs( page, 0 );
			await expect.poll( () => hold.sent(), { timeout: 10000 } ).toBeGreaterThan( sentBefore );
			await hold.release();
			await expect.poll( async () => {
				const widget = await blockWidget( page );
				return widget && widget.panels_info.style ? widget.panels_info.style.class : null;
			} ).toBe( value );
		}
	} );
} );
