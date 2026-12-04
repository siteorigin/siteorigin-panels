/**
 * SiteOrigin Layout Block in templates and template parts: an edit made in the block's builder must
 * reach the block as soon as the widget dialog closes, and be stored when the template is saved.
 * The layout request is held for the whole test, so a template edit that still waits for it fails.
 * Blocks owned by a page or a synced pattern keep the layout request, with a numeric or empty post ID.
 * Runs as an administrator; the sanitizing tests add a second administrator without unfiltered_html,
 * through the shared listener state, so this spec runs in the listener project (playwright.config.js).
 * Every template, part, pattern, page and user made here is deleted by its ID after the run.
 */
const { expect, test } = require( '@playwright/test' );

const { adminLogin, deleteUser, layoutBlock, rest, siteUrl } = require( './helpers' );
const {
	closeDialog,
	createBrowserUser,
	expectNoPageErrors,
	expectOpenDialogs,
	holdLayoutRequests,
	newLoggedInPage,
	openWidgetDialog,
	setWidgetText,
} = require( './builder-helpers' );

const LAYOUT_BLOCK = 'siteorigin-panels/layout-block';
const cell = { grid: 0, index: 0, weight: 1, style: {} };
const layoutOf = ( widget ) => ( { widgets: [ widget ], grids: [ { cells: 1, style: {} } ], grid_cells: [ cell ] } );
const textLayout = ( text ) => layoutOf( { text, panels_info: { class: 'Panels_E2E_Text_Widget', grid: 0, cell: 0, id: 0, style: {} } } );
const htmlLayout = ( content ) => layoutOf( { title: '', content, panels_info: { class: 'WP_Widget_Custom_HTML', grid: 0, cell: 0, id: 0, style: {} } } );

// The panelsData of every Layout Block in stored block markup, outermost first.
const storedLayouts = ( markup ) => [ ...String( markup || '' ).matchAll( /<!-- wp:siteorigin-panels\/layout-block (\{.*?\}) \/-->/gs ) ]
	.map( ( match ) => JSON.parse( match[ 1 ] ).panelsData || null );

const storedContent = async ( admin, route, id ) => {
	const response = await rest( admin, 'GET', `/wp/v2/${ route }/${ id }`, { params: { context: 'edit' } } );
	expect( response.status, JSON.stringify( response.body ).slice( 0, 300 ) ).toBe( 200 );

	return response.body.content.raw;
};

const storedText = async ( admin, route, id ) => {
	const layout = storedLayouts( await storedContent( admin, route, id ) )[ 0 ];
	const widget = layout && Array.isArray( layout.widgets ) ? layout.widgets[ 0 ] : null;

	return widget ? ( widget.text !== undefined ? widget.text : widget.content ) : null;
};

// WordPress major.minor from the admin body class, e.g. [ 7, 2 ].
const wpVersion = async ( page ) => page.evaluate( () => ( document.body.className.match( /\bbranch-(\d+)-(\d+)\b/ ) || [ 0, 0, 0 ] ).slice( 1 ).map( Number ) );
const atLeast = ( version, major, minor ) => version[ 0 ] > major || ( version[ 0 ] === major && version[ 1 ] >= minor );

// The editor canvas: an iframe in the site editor, the page itself in an editor that is not iframed.
const canvasOf = async ( page ) => ( await page.locator( 'iframe[name="editor-canvas"]' ).count() ? page.frameLocator( 'iframe[name="editor-canvas"]' ) : page );

const layoutBlockIds = ( page ) => page.evaluate( ( name ) => {
	const editor = wp.data.select( 'core/block-editor' );
	return editor.getClientIdsWithDescendants().filter( ( clientId ) => editor.getBlockName( clientId ) === name );
}, LAYOUT_BLOCK );

// The first widget's text (or Custom HTML content) in the Layout Block's attributes.
const blockText = ( page, clientId ) => page.evaluate( ( id ) => {
	const layout = wp.data.select( 'core/block-editor' ).getBlockAttributes( id ).panelsData;
	const widget = layout && Array.isArray( layout.widgets ) ? layout.widgets[ 0 ] : null;
	return widget ? ( widget.text !== undefined ? widget.text : widget.content ) : null;
}, clientId );

const closeModals = async ( page ) => {
	for ( let i = 0; i < 5 && await page.locator( '.components-modal__screen-overlay' ).count(); i++ ) {
		await page.keyboard.press( 'Escape' );
		await page.waitForTimeout( 300 );
	}
};

// Wait until the editor shows at least one Layout Block, then turn Copy Content off: it sends the
// same layout request from the builder itself (view/builder.js), so every request is the block's own.
const waitForLayoutBlock = async ( page ) => {
	await page.waitForFunction( ( name ) => {
		const editor = window.wp && wp.data && wp.data.select( 'core/block-editor' );
		return editor && editor.getClientIdsWithDescendants().some( ( clientId ) => editor.getBlockName( clientId ) === name );
	}, LAYOUT_BLOCK, { timeout: 90000 } );
	await closeModals( page );
	await page.evaluate( () => {
		window.panelsOptions.copy_content = false;
	} );
};

const openSiteEditor = async ( page, postType, postId ) => {
	await page.goto( siteUrl( `wp-admin/site-editor.php?postType=${ postType }&postId=${ encodeURIComponent( postId ) }&canvas=edit` ) );
	await waitForLayoutBlock( page );
};

// Show the block's builder (it may open in preview mode) and return its root.
const builderRoot = async ( page, clientId ) => {
	const canvas = await canvasOf( page );
	const root = canvas.locator( `[data-block="${ clientId }"] .siteorigin-panels-layout-block-container` ).first();
	await expect( root ).toBeAttached( { timeout: 30000 } );
	if ( await root.isHidden() ) {
		await page.evaluate( ( id ) => wp.data.dispatch( 'core/block-editor' ).selectBlock( id ), clientId );
		await page.getByRole( 'button', { name: 'Edit layout.' } ).click();
	}
	await expect( root.locator( '.so-builder-toolbar' ) ).toBeVisible( { timeout: 30000 } );
	const widget = root.locator( '.so-widget' ).first();
	await expect( widget ).toBeVisible();
	// The site editor moves the canvas into place as it opens. Hover once the widget has stopped moving.
	await expect.poll( async () => {
		const a = await widget.boundingBox();
		await page.waitForTimeout( 250 );
		const b = await widget.boundingBox();
		return !! a && !! b && a.x === b.x && a.y === b.y && a.width === b.width;
	}, { timeout: 15000 } ).toBe( true );

	return root;
};

const editText = ( page, root, text ) => setWidgetText( root, root.locator( '.so-widget' ).first(), text, page );

const editHtml = async ( page, root, content ) => {
	const dialog = await openWidgetDialog( root.locator( '.so-widget' ).first(), page );
	await expect( dialog.locator( '.so-sidebar .so-visual-styles .style-section-wrapper' ).first() ).toBeAttached( { timeout: 15000 } );
	const field = dialog.locator( 'textarea[name$="[content]"]' );
	await expect( field ).toBeAttached( { timeout: 15000 } );
	await field.evaluate( ( el, value ) => {
		el.value = value;
		el.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	}, content );
	await closeDialog( page );
	await expectOpenDialogs( page, 0 );
};

// The edit is in the block right after Done, while every layout request is held.
const expectInBlockAtDone = async ( page, clientId, hold, expected ) => {
	await expect.poll( () => blockText( page, clientId ), { timeout: 3000 } ).toContain( expected );
	expect( hold.sent(), 'no layout request for a block in a template' ).toBe( 0 );
};

// Save with the site editor's Save button, then the save panel's Save when it opens.
const saveSiteEditor = async ( page ) => {
	await page.locator( '.edit-site-save-button__button, .editor-header__settings button:has-text("Save")' ).first().click();
	const panelSave = page.locator( '.entities-saved-states__panel button:has-text("Save"), .entities-saved-states__save-button' ).first();
	await panelSave.waitFor( { timeout: 4000 } ).then( () => panelSave.click() ).catch( () => {} );
	await page.waitForFunction( () => wp.data.select( 'core' ).__experimentalGetDirtyEntityRecords().length === 0, null, { timeout: 60000 } );
};

// The first layout request's post_id, read when it is sent.
const layoutRequestPostId = ( page ) => page.waitForRequest( ( request ) => request.url().includes( 'admin-ajax.php' ) && ( request.postData() || '' ).includes( 'action=so_panels_builder_content_json' ), { timeout: 15000 } )
	.then( ( request ) => new URLSearchParams( request.postData() ).get( 'post_id' ) );

test.describe( 'Layout Block in templates and template parts', () => {
	test.setTimeout( 240000 );

	let admin;
	let theme;
	let ctx;
	const created = { templates: [], 'template-parts': [], blocks: [], pages: [], users: [] };

	const make = async ( route, data ) => {
		const response = await rest( admin, 'POST', `/wp/v2/${ route }`, { data } );
		expect( response.status, JSON.stringify( response.body ).slice( 0, 300 ) ).toBe( 201 );
		created[ route ].push( response.body.id );

		return response.body.id;
	};
	const slug = ( name ) => `panels-e2e-${ name }-${ Date.now() }`;

	test.beforeAll( async () => {
		admin = await adminLogin();
		theme = ( await rest( admin, 'GET', '/wp/v2/themes', { params: { status: 'active' } } ) ).body[ 0 ].stylesheet;
	} );

	test.afterAll( async () => {
		await rest( admin, 'POST', '/panels-e2e/v1/state', { data: { mode: 'pass', deny_unfiltered_html: 0 } } );
		for ( const [ route, ids ] of Object.entries( created ) ) {
			for ( const id of ids ) {
				if ( route === 'users' ) {
					await deleteUser( admin, id );
				} else {
					await rest( admin, 'DELETE', `/wp/v2/${ route }/${ id }`, { params: { force: 'true' } } );
				}
			}
		}
		await admin.context.dispose();
	} );

	test.beforeEach( async ( { browser } ) => {
		ctx = await newLoggedInPage( browser, process.env.WP_USERNAME, process.env.WP_PASSWORD );
	} );

	test.afterEach( async () => {
		if ( ctx ) {
			expectNoPageErrors( ctx.errors );
			await ctx.context.close();
			ctx = null;
		}
	} );

	test( 'a custom template stores the edit made in the site editor', async () => {
		const { page } = ctx;
		const id = await make( 'templates', { slug: slug( 'template' ), title: 'Panels e2e template', content: layoutBlock( textLayout( 'Start' ) ) } );
		await openSiteEditor( page, 'wp_template', id );
		const hold = await holdLayoutRequests( page );
		const [ clientId ] = await layoutBlockIds( page );
		await editText( page, await builderRoot( page, clientId ), 'Template edit' );
		await expectInBlockAtDone( page, clientId, hold, 'Template edit' );

		await saveSiteEditor( page );
		expect( await storedText( admin, 'templates', id ) ).toBe( 'Template edit' );
		await openSiteEditor( page, 'wp_template', id );
		expect( await blockText( page, ( await layoutBlockIds( page ) )[ 0 ] ) ).toBe( 'Template edit' );
	} );

	test( 'a template part stores the edit made in the site editor', async () => {
		const { page } = ctx;
		const id = await make( 'template-parts', { slug: slug( 'part' ), title: 'Panels e2e part', area: 'uncategorized', content: layoutBlock( textLayout( 'Start' ) ) } );
		await openSiteEditor( page, 'wp_template_part', id );
		const hold = await holdLayoutRequests( page );
		const [ clientId ] = await layoutBlockIds( page );
		await editText( page, await builderRoot( page, clientId ), 'Part edit' );
		await expectInBlockAtDone( page, clientId, hold, 'Part edit' );

		await saveSiteEditor( page );
		expect( await storedText( admin, 'template-parts', id ) ).toBe( 'Part edit' );
	} );

	test( 'a template part placed in a template stores the edit', async () => {
		const { page } = ctx;
		const partSlug = slug( 'nested-part' );
		const partId = await make( 'template-parts', { slug: partSlug, title: 'Panels e2e nested part', area: 'uncategorized', content: layoutBlock( textLayout( 'Start' ) ) } );
		const templateId = await make( 'templates', { slug: slug( 'with-part' ), title: 'Panels e2e with part', content: `<!-- wp:template-part {"slug":"${ partSlug }","theme":"${ theme }"} /-->` } );
		await openSiteEditor( page, 'wp_template', templateId );
		let [ clientId ] = await layoutBlockIds( page );
		const disabled = await page.evaluate( ( id ) => {
			const editor = wp.data.select( 'core/block-editor' );
			return !! editor.getBlockEditingMode && editor.getBlockEditingMode( id ) === 'disabled';
		}, clientId );
		if ( disabled ) {
			// The editor shows the part read-only inside the template and opens it to edit it.
			await page.evaluate( ( id ) => wp.data.select( 'core/block-editor' ).getSettings().onNavigateToEntityRecord( { postId: id, postType: 'wp_template_part' } ), partId );
			await waitForLayoutBlock( page );
			await expect.poll( () => page.evaluate( () => {
				const editSite = wp.data.select( 'core/edit-site' );
				return wp.data.select( 'core/editor' ).getCurrentPostType() || ( editSite && editSite.getEditedPostType ? editSite.getEditedPostType() : null );
			} ) ).toBe( 'wp_template_part' );
			[ clientId ] = await layoutBlockIds( page );
		}
		const hold = await holdLayoutRequests( page );
		await editText( page, await builderRoot( page, clientId ), 'Nested part edit' );
		await expectInBlockAtDone( page, clientId, hold, 'Nested part edit' );

		await saveSiteEditor( page );
		expect( await storedText( admin, 'template-parts', partId ) ).toBe( 'Nested part edit' );
		await openSiteEditor( page, 'wp_template', templateId );
		expect( await blockText( page, ( await layoutBlockIds( page ) )[ 0 ] ) ).toBe( 'Nested part edit' );
	} );

	test( 'a template opened with Edit template in the post editor stores the edit', async () => {
		const { page } = ctx;
		const templateSlug = slug( 'page-template' );
		const templateId = await make( 'templates', { slug: templateSlug, title: 'Panels e2e page template', content: layoutBlock( textLayout( 'Start' ) ) } );
		const pageId = await make( 'pages', { title: 'Panels e2e template page', status: 'draft', template: templateSlug, content: '<!-- wp:paragraph --><p>Page body</p><!-- /wp:paragraph -->' } );
		await page.goto( siteUrl( `wp-admin/post.php?post=${ pageId }&action=edit` ) );
		await page.waitForFunction( () => window.wp && wp.data && wp.data.select( 'core/editor' ) && wp.data.select( 'core/editor' ).getCurrentPostId(), null, { timeout: 90000 } );
		await closeModals( page );
		// Edit template, as the template menu in the page's sidebar does.
		await page.evaluate( ( id ) => {
			const navigate = wp.data.select( 'core/block-editor' ).getSettings().onNavigateToEntityRecord;
			if ( typeof navigate === 'function' ) {
				navigate( { postId: id, postType: 'wp_template' } );
			} else {
				wp.data.dispatch( 'core/edit-post' ).setIsEditingTemplate( true );
			}
		}, templateId );
		await waitForLayoutBlock( page );
		const hold = await holdLayoutRequests( page );
		const [ clientId ] = await layoutBlockIds( page );
		await editText( page, await builderRoot( page, clientId ), 'Edit template edit' );
		await expectInBlockAtDone( page, clientId, hold, 'Edit template edit' );

		await page.evaluate( ( id ) => wp.data.dispatch( 'core' ).saveEditedEntityRecord( 'postType', 'wp_template', id ), templateId );
		await page.waitForFunction( ( id ) => ! wp.data.select( 'core' ).hasEditsForEntityRecord( 'postType', 'wp_template', id ), templateId, { timeout: 60000 } );
		expect( await storedText( admin, 'templates', templateId ) ).toBe( 'Edit template edit' );
	} );

	test( 'the save shortcut right after Done stores the template edit', async () => {
		const { page } = ctx;
		const id = await make( 'templates', { slug: slug( 'shortcut' ), title: 'Panels e2e shortcut', content: layoutBlock( textLayout( 'Start' ) ) } );
		await openSiteEditor( page, 'wp_template', id );
		await holdLayoutRequests( page );
		const [ clientId ] = await layoutBlockIds( page );
		const root = await builderRoot( page, clientId );
		const saved = page.waitForRequest( ( request ) => decodeURIComponent( request.url() ).includes( '/wp/v2/templates/' ) && request.method() !== 'GET', { timeout: 15000 } );
		await editText( page, root, 'Shortcut edit' );
		if ( ! atLeast( await wpVersion( page ), 6, 3 ) ) {
			// WordPress 6.2 handles the editor's shortcuts only while focus is inside the editor, and
			// closing the builder's dialog leaves it outside. Focus the block first, as a person would.
			await ( await canvasOf( page ) ).locator( `[data-block="${ clientId }"]` ).first().focus();
		}
		await page.keyboard.press( 'ControlOrMeta+s' );
		const panelSave = page.locator( '.entities-saved-states__panel button:has-text("Save"), .entities-saved-states__save-button' ).first();
		await panelSave.waitFor( { timeout: 3000 } ).then( () => panelSave.click() ).catch( () => {} );

		expect( ( await saved ).postData() || '', 'the template save carries the edit' ).toContain( 'Shortcut edit' );
		await page.waitForFunction( () => wp.data.select( 'core' ).__experimentalGetDirtyEntityRecords().length === 0, null, { timeout: 60000 } );
		expect( await storedText( admin, 'templates', id ) ).toBe( 'Shortcut edit' );
	} );

	// A user without unfiltered_html: the save sanitizes the layout. Runs on a custom template (an
	// update) and on the theme's page template customised for the first time (an insert).
	for ( const kind of [ 'custom template', 'first customisation of a theme template' ] ) {
		test( `a user without unfiltered_html cannot store a script in a template: ${ kind }`, async ( { browser } ) => {
			const user = await createBrowserUser( admin, 'administrator' );
			created.users.push( user.userId );
			const denied = await rest( admin, 'POST', '/panels-e2e/v1/state', { data: { mode: 'pass', deny_unfiltered_html: user.userId } } );
			expect( denied.status ).toBe( 200 );
			const restricted = await newLoggedInPage( browser, user.username, user.password );
			const { page } = restricted;
			let id;
			try {
				if ( kind === 'custom template' ) {
					id = await make( 'templates', { slug: slug( 'sanitize' ), title: 'Panels e2e sanitize', content: layoutBlock( htmlLayout( '<p>Old</p>' ) ) } );
					await openSiteEditor( page, 'wp_template', id );
				} else {
					id = `${ theme }//page`;
					const before = await rest( admin, 'GET', `/wp/v2/templates/${ id }`, { params: { context: 'edit' } } );
					expect( before.body.source, 'the theme template is not customised yet' ).toBe( 'theme' );
					await page.goto( siteUrl( `wp-admin/site-editor.php?postType=wp_template&postId=${ encodeURIComponent( id ) }&canvas=edit` ) );
					await page.waitForFunction( () => window.wp && wp.data && wp.data.select( 'core/block-editor' ) && wp.data.select( 'core/block-editor' ).getBlockCount() > 0, null, { timeout: 90000 } );
					// The person's earlier step: a Layout Block added to the template.
					await page.evaluate( ( panelsData ) => wp.data.dispatch( 'core/block-editor' ).insertBlocks( wp.blocks.createBlock( 'siteorigin-panels/layout-block', { panelsData } ), 0 ), htmlLayout( '<p>Old</p>' ) );
					await waitForLayoutBlock( page );
				}
				const hold = await holdLayoutRequests( page );
				const [ clientId ] = await layoutBlockIds( page );
				await editHtml( page, await builderRoot( page, clientId ), '<p>Kept text</p><script>window.panelsE2eScript = 1;</script>' );
				await expectInBlockAtDone( page, clientId, hold, '<script>' );

				await saveSiteEditor( page );
				const markup = await storedContent( admin, 'templates', id );
				const layout = storedLayouts( markup )[ 0 ];
				expect( layout && layout.widgets[ 0 ].panels_info.class, 'the widget is stored' ).toBe( 'WP_Widget_Custom_HTML' );
				expect( layout.widgets[ 0 ].content ).toContain( 'Kept text' );
				expect( markup ).not.toMatch( /<script|\\u003cscript/i );
				expectNoPageErrors( restricted.errors );
			} finally {
				await restricted.context.close();
				await rest( admin, 'POST', '/panels-e2e/v1/state', { data: { mode: 'pass', deny_unfiltered_html: 0 } } );
				if ( id && kind !== 'custom template' ) {
					const after = await rest( admin, 'GET', `/wp/v2/templates/${ id }`, { params: { context: 'edit' } } );
					if ( after.body.source === 'custom' ) {
						// Revert the customisation this test made.
						await rest( admin, 'DELETE', `/wp/v2/templates/${ id }`, { params: { force: 'true' } } );
					}
				}
			}
		} );
	}

	test( 'a synced pattern used in a template keeps the layout request, with no template ID', async () => {
		const { page } = ctx;
		const patternId = await make( 'blocks', { title: 'Panels e2e pattern', status: 'publish', content: layoutBlock( textLayout( 'Start' ) ) } );
		const templateId = await make( 'templates', { slug: slug( 'with-pattern' ), title: 'Panels e2e with pattern', content: `<!-- wp:block {"ref":${ patternId }} /-->` } );
		await openSiteEditor( page, 'wp_template', templateId );
		let [ clientId ] = await layoutBlockIds( page );
		const disabled = await page.evaluate( ( id ) => {
			const editor = wp.data.select( 'core/block-editor' );
			return !! editor.getBlockEditingMode && editor.getBlockEditingMode( id ) === 'disabled';
		}, clientId );
		if ( disabled ) {
			// The editor shows the pattern read-only inside the template and opens it to edit it.
			await openSiteEditor( page, 'wp_block', patternId );
			[ clientId ] = await layoutBlockIds( page );
		}
		const hold = await holdLayoutRequests( page );
		const postId = layoutRequestPostId( page );
		await editText( page, await builderRoot( page, clientId ), 'Pattern edit' );
		expect( await postId, 'a numeric or empty post ID' ).toMatch( /^\d*$/ );
		expect( hold.sent() ).toBe( 1 );
		await hold.watch();
		await hold.release();
		await expect.poll( () => blockText( page, clientId ) ).toBe( 'Pattern edit' );

		await saveSiteEditor( page );
		expect( await storedText( admin, 'blocks', patternId ) ).toBe( 'Pattern edit' );
	} );

	test( 'a page opened in the site editor keeps the layout request with its own ID', async () => {
		const { page } = ctx;
		const pageId = await make( 'pages', { title: 'Panels e2e site editor page', status: 'publish', content: layoutBlock( textLayout( 'Start' ) ) } );
		await page.goto( siteUrl( 'wp-admin/site-editor.php' ) );
		test.skip( ! atLeast( await wpVersion( page ), 6, 3 ), 'The site editor lists pages from WordPress 6.3.' );
		await openSiteEditor( page, 'page', pageId );
		const hold = await holdLayoutRequests( page );
		const postId = layoutRequestPostId( page );
		const [ clientId ] = await layoutBlockIds( page );
		await editText( page, await builderRoot( page, clientId ), 'Page edit' );
		expect( await postId ).toBe( String( pageId ) );
		expect( hold.sent() ).toBe( 1 );
		await hold.watch();
		await hold.release();
		await expect.poll( () => blockText( page, clientId ) ).toBe( 'Page edit' );

		await saveSiteEditor( page );
		expect( await storedText( admin, 'pages', pageId ) ).toBe( 'Page edit' );
	} );
} );
