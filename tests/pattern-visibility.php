<?php
/** A synced pattern can have its own audience on a page with no rules. */
use SiteOrigin\Panels\Audience;
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Excerpts;
use SiteOrigin\Panels\Seo;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a local disposable WordPress site as an administrator.' );
}
$owner     = get_current_user_id();
$previous  = $GLOBALS['post'] ?? null;
$created   = array();
$checks    = 0;
$expect    = static function ( $condition, $why ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( $why );
	}
	++$checks;
};
$create    = static function ( $body, $extra = array() ) use ( &$created, $expect ) {
	$id = wp_insert_post(
		$extra + array(
			'post_type'   => 'wp_block',
			'post_title'  => 'Tidal window',
			'post_status' => 'publish',
		),
		true
	);
	$expect( is_int( $id ) && $id > 0, 'Prepare a new fixture.' );
	$created[] = $id;
	$expect( Blocks::storePrepared( $id, $body ) === $id, 'Install the original pattern body.' );
	return $id;
};
$reference = static function ( $id, $extra = array() ) {
	return get_comment_delimited_block_content( 'core/block', array( 'ref' => $id ) + $extra, '' );
};
$wrap      = static function ( $body, $extra = array() ) {
	return get_comment_delimited_block_content( 'core/group', $extra, '<div class="wp-block-group">' . $body . '</div>' );
};
$count     = 0;
$probe     = register_block_type(
	'so-test/private-note',
	array(
		'render_callback' => static function () use ( &$count ) {
			++$count;
			return 'Night crossing';
		},
	)
);
$expect( (bool) $probe, 'Set up a tracked dynamic block.' );
try {
	$layout          = serialize_block(
		Blocks::block(
			array(
				'grids'      => array( array( 'cells' => 1 ) ),
				'grid_cells' => array(
					array(
						'grid'   => 0,
						'weight' => 1,
					),
				),
				'widgets'    => array(
					array(
						'panels_info' => array(
							'grid'  => 0,
							'cell'  => 0,
							'class' => 'WP_Widget_Text',
						),
						'text'        => 'Crew arrival',
					),
				),
			)
		)
	);
	$intro           = '<!-- wp:paragraph --><p>Public guide</p><!-- /wp:paragraph -->';
	$inside          = '<!-- wp:paragraph --><p>Member key</p><!-- /wp:paragraph -->' . $layout . '<!-- wp:so-test/private-note /-->';
	$leaf            = $create( $inside );
	$outer           = $create( $wrap( $reference( $leaf ) ) );
	$pageBody        = $intro . $reference( $outer ) . $intro;
	$host            = $create( $pageBody, array( 'post_type' => 'page' ) );
	$zero            = $create( $inside, array( 'post_password' => '0' ) );
	$private         = $create( $inside, array( 'post_status' => 'private' ) );
	$draft           = $create( $inside, array( 'post_status' => 'draft' ) );
	$GLOBALS['post'] = get_post( $host );
	$read            = static function ( $s, $public ) use ( $expect ) {
		foreach ( array( 'Crew arrival', 'Member key', 'Night crossing' ) as $value ) {
			$expect( ( strpos( $s, $value ) !== false ) === $public, 'Unexpected visibility for ' . $value . ' in a referenced pattern.' );
		}
	};
	$read( do_blocks( $pageBody ), true );
	$expect( $count === 1, 'Render a public pattern just once.' );
	$rule = array(
		'toggle_visibility' => array(
			'target' => 'content',
			'action' => 'disable_logged_out',
		),
	);
	update_post_meta( $leaf, 'siteorigin_premium_meta', $rule );
	wp_set_current_user( 0 );
	$count = 0;
	$expect( Audience::document( $leaf ) && ! Audience::document( $host ), 'Only the leaf carries a document condition.' );
	$shown = do_blocks( $pageBody );
	$read( $shown, false );
	$expect( substr_count( $shown, 'Public guide' ) === 2 && ! $count, 'Do not call the inner blocks for a hidden reference. Keep public siblings.' );
	foreach ( array( $leaf, $zero, $private, $draft, $host ) as $restricted ) {
		$block = parse_blocks( $reference( $restricted ) )[0];
		$expect( render_block( $block ) === '', 'Do not display a protected or unrelated document.' );
		$expect( apply_filters( 'pre_render_block', 'Cached summary', $block, null ) === '', 'A cached result cannot bypass the pattern rule.' );
		$expect( ( new WP_Block( $block ) )->render() === '', 'Direct block rendering must observe the same rule.' );
	}
	$expect( Excerpts::forPost( '', get_post( $host ) ) === '' && Seo::images( array(), $host ) === array(), 'Keep the shared audience out of index copies.' );
	$request  = new WP_REST_Request( 'GET', '/wp/v2/pages/' . $host );
	$response = rest_do_request( $request );
	$expect( $response->get_status() === 200, 'Read the public host as a guest.' );
	$html = $response->get_data()['content']['rendered'] ?? '';
	$expect( substr_count( $html, 'Public guide' ) === 2, 'The REST response keeps the surrounding text.' );
	$read( $html, false );
	wp_set_current_user( $owner );
	if ( ! has_filter( 'siteorigin_premium_document_visible' ) ) {
		$read( do_blocks( $pageBody ), false );
		$allow = static function ( $ok, $post ) use ( $leaf ) {
			return $post instanceof WP_Post && $post->ID === $leaf;
		};
		add_filter( 'siteorigin_premium_document_visible', $allow, 10, 2 );
		try {
			$read( do_blocks( $pageBody ), true );
		} finally {
			remove_filter( 'siteorigin_premium_document_visible', $allow, 10 );
		}
	}
	$expect( get_post_meta( $leaf, 'siteorigin_premium_meta', true ) === $rule, 'Retain the original stored rule.' );
	delete_post_meta( $leaf, 'siteorigin_premium_meta' );
	$read( do_blocks( $pageBody ), true );
	if ( ! has_filter( 'siteorigin_premium_block_visible' ) ) {
		$hidden = array( 'siteoriginPremium' => array( 'disable_logged_out' => true ) );
		$count  = 0;
		$read( do_blocks( $reference( $leaf, $hidden ) ), false );
		$read( do_blocks( $wrap( $wrap( $reference( $leaf ) ), $hidden ) ), false );
		$expect( $count === 0, 'Conditional reference and ancestor remain inactive without a rule provider.' );
	}
	$expect( get_post( $host )->post_content === $pageBody && get_post( $leaf )->post_content === $inside, 'Rendering never rewrites the source or host.' );
	WP_CLI::success( "$checks pattern visibility checks passed." );
} finally {
	wp_set_current_user( $owner );
	$GLOBALS['post'] = $previous;
	foreach ( array_reverse( $created ) as $id ) {
		wp_delete_post( $id, true );
	}
	unregister_block_type( 'so-test/private-note' );
}
