<?php
/** An indexer sees a shared summary even when this particular visitor can read the whole page. */
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\IndexPatterns;
use SiteOrigin\Panels\SharedDescriptions;
use SiteOrigin\Panels\SharedPhotos;

return static function ( array $layout, callable $create, callable $expect ) {
	$copy    = serialize_block( Blocks::block( $layout ) );
	$public  = '<!-- wp:paragraph --><p>Public footpath</p><!-- /wp:paragraph -->';
	$hidden  = '<!-- wp:group {"metadata":{"blockVisibility":false}} --><div class="wp-block-group">Secret cliff path%s</div><!-- /wp:group -->';
	$pattern = $create( $copy, array( 'post_type' => 'wp_block' ) );
	$ref     = '<!-- wp:block {"ref":' . $pattern . '} /-->';
	$group   = sprintf( $hidden, $ref ) . $public;
	$open    = get_post( $create( $copy . $public ) );
	$regular = get_post( $create( sprintf( $hidden, $public ) ) );
	$host    = get_post( $create( $group, array( 'post_excerpt' => 'Public guide &amp; timetable' ) ) );
	$expect( SharedDescriptions::owns( $open ) && ! SharedDescriptions::restricted( false, $open, $open->post_content ), 'A normal layout must retain automatic descriptions and schema.' );
	$expect( ! SharedDescriptions::owns( $regular ) && ! SharedDescriptions::restricted( false, $regular, $regular->post_content ), 'A Group on a page without Page Builder belongs to core.' );
	$expect( SharedDescriptions::restricted( true, $regular, '' ), 'A previous provider can withhold an unrelated page.' );
	$expect( SharedDescriptions::owns( $host ) && IndexPatterns::hasLayout( $group ) && null === IndexPatterns::layouts( $group ), 'A reference hidden by its parent identifies the source without giving out its text.' );
	$expect( apply_filters( 'siteorigin_premium_shared_source_restricted', false, $host, $host->post_content ), 'The Premium reader missed a hidden synced Layout.' );
	$render = do_blocks( $group );
	$expect( false !== strpos( $render, 'Public footpath' ) && false === strpos( $render, 'Cliff walk' ) && false === strpos( $render, 'Secret cliff' ), 'Core or a cached synced reference printed its hidden Group.' );
	$expect( false !== strpos( do_blocks( $ref ), 'Cliff walk' ), 'Hiding one reference also hid the second public use of the same pattern.' );

	$rest = require __DIR__ . '/preview-response.php';
	$rest( $host, $open, $regular, $expect );
	$manual = new SharedDescriptions( $host );
	$before = get_post_meta( $host->ID, 'panels_data', true );
	foreach ( SharedDescriptions::FIELDS as $provider => $keys ) {
		foreach ( $keys as $channel => $key ) {
			$expect( 'Public guide & timetable' === $manual->description( $provider, $channel, 'Private stop' ), 'An automatic description replaced the authored excerpt.' );
		}
		foreach ( $keys as $channel => $key ) {
			update_post_meta( $host->ID, $key, 'Café &amp; "Gardens" — ' . $channel );
		}
		$expect( 'Café & "Gardens" — 0' === $manual->description( $provider, 0, 'Café & "Gardens" — 2' ), 'A social field replaced the primary description.' );
		$expect( 'Café & "Gardens" — 1' === $manual->description( $provider, 1, 'Café & "Gardens" — 0' ), 'A primary description displaced an explicit Facebook description.' );
		$twitter = 'rankMath' === $provider ? 1 : 2;
		$expect( 'Café & "Gardens" — ' . $twitter === $manual->description( $provider, 2, 'Café & "Gardens" — 0' ), 'Twitter ignored the selected network.' );
		if ( 'rankMath' === $provider ) {
			update_post_meta( $host->ID, 'rank_math_twitter_use_facebook', 'off' );
			$expect( 'Café & "Gardens" — 2' === $manual->description( $provider, 2, '' ), 'Did not honor an independent Rank Math Twitter description.' );
		}
		foreach ( $keys as $key ) {
			update_post_meta( $host->ID, $key, 'Summary %%excerpt%%' );
		}
		foreach ( array( 'Summary %excerpt%', 'See #post_content', 'A [toggle_visibility]fragment', '{{content}}', '<!-- wp:paragraph -->Hidden', array( 'corrupt' ) ) as $token ) {
			// Old imports need not have passed the currently active plugin's save filters.
			$import = static function ( $value, $id, $key ) use ( $host, $keys, $token ) {
				return $host->ID === $id && $keys[0] === $key ? array( $token ) : $value;
			};
			add_filter( 'get_post_metadata', $import, PHP_INT_MAX, 3 );
			try {
				$expect( 'Public guide & timetable' === $manual->description( $provider, 0, 'Cliff walk' ), 'Substitution or malformed metadata could restore hidden text.' );
			} finally {
				remove_filter( 'get_post_metadata', $import, PHP_INT_MAX );
			}
		}
	}
	$expect( '' === $manual->description( 'unknown', 0, 'Private' ) && '' === $manual->description( 'yoast', 3, 'Private' ), 'An unregistered network passed through.' );

	$mediaParent = $create( $public );
	$fileName    = 'panels-virtual-' . wp_generate_password( 16, false ) . '.png';
	$url         = wp_get_upload_dir()['baseurl'] . '/' . $fileName;
	$file        = $create(
		'',
		array(
			'post_type'      => 'attachment',
			'post_mime_type' => 'image/png',
			'post_status'    => 'inherit',
			'post_parent'    => $mediaParent,
			'guid'           => $url,
		)
	);
	add_post_meta( $file, '_wp_attached_file', $fileName, true );
	try {
		$key      = '_yoast_wpseo_opengraph-image';
		$external = 'https://images.example.org/trails.png?size=800&view=wide';
		update_post_meta( $host->ID, $key, $external );
		$original = (object) array(
			'open_graph_images' => array( array( 'url' => 'hidden.png' ) ),
			'twitter_image'     => 'hidden-twitter.png',
		);
		$preview  = $manual->presentation( $original );
		$expect( $external === $preview->open_graph_images[0]['url'] && '' === $preview->twitter_image, 'Use only an explicitly selected image on a conditional page.' );
		$expect( $preview !== $original && 'hidden.png' === $original->open_graph_images[0]['url'], 'A social read modified the shared provider object.' );
		update_post_meta( $host->ID, $key . '-id', (string) $file );
		$expect( (string) $file === get_post_meta( $host->ID, $key . '-id', true ), 'The provider did not persist the selected attachment ID.' );
		$expect( $url === $manual->presentation( $original )->open_graph_images[0]['url'], 'A public attachment must follow the saved ID.' );
		$expect( $url === SharedPhotos::custom( $host->ID, $url ), 'An explicit public image URL disappeared.' );
		wp_update_post(
			array(
				'ID'          => $mediaParent,
				'post_status' => 'private',
			)
		);
		$expect( ! $manual->presentation( $original )->open_graph_images, 'A stale URL bypassed the privacy of an attachment parent.' );
		foreach ( array( $url, $url . '?v=3', str_replace( '.png', '-320x100.png#fragment', $url ), 'data:invalid', '//invalid.test/one.jpg', 'https://example.org/%%photo%%', 'https://foo:bar@example.org/', array( 'secret' ) ) as $input ) {
			$expect( '' === SharedPhotos::custom( $host->ID, $input ), 'Invalid or private photo survived in shared metadata.' );
		}
		$expect( $external === get_post_meta( $host->ID, $key, true ) && $before === get_post_meta( $host->ID, 'panels_data', true ), 'A shared preview wrote back to the document.' );
	} finally {
		delete_post_meta( $file, '_wp_attached_file', $fileName );
	}
	update_post_meta(
		$host->ID,
		'siteorigin_premium_meta',
		array(
			'toggle_visibility' => array(
				'action' => 'disable_logged_out',
				'target' => 'content',
			),
		)
	);
	update_post_meta( $host->ID, '_aioseo_twitter_description', 'Explicit headline' );
	update_post_meta( $host->ID, '_aioseo_twitter_image', 'https://example.org/trails.png' );
	$closed = new SharedDescriptions( get_post( $host->ID ) );
	$tags   = $closed->tags(
		array(
			'twitter:description' => 'Saved headline',
			'twitter:image'       => 'photo',
			'twitter:image:alt'   => 'Caption',
			'twitter:video:width' => 800,
			'twitter:card'        => 'summary',
		)
	);
	$expect( array( 'twitter:card' => 'summary' ) === $tags && ! $closed->rankAttachment(), 'Whole-document privacy takes precedence over manual text, images and video.' );
	$expect( $host->post_content === get_post( $host->ID )->post_content, 'Social checks rewrote the saved pattern reference.' );
};
