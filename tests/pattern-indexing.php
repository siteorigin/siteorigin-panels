<?php
/** Exercise only isolated content created by this run. */
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Compatibility;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Excerpts;
use SiteOrigin\Panels\IndexPatterns;
use SiteOrigin\Panels\Seo;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use WP-CLI and an administrator on an isolated test site.' );
}
$checks    = 0;
$expect    = static function ( $passed, $details ) use ( &$checks ) {
	if ( ! $passed ) {
		throw new RuntimeException( $details );
	}
	++$checks;
};
$owner     = get_current_user_id();
$created   = array();
$seed      = static function ( $body, $type = 'wp_block', $fields = array() ) use ( &$created ) {
	$id = wp_insert_post(
		$fields + array(
			'post_type'   => $type,
			'post_title'  => 'Shared section for a coastal guide',
			'post_status' => 'publish',
		),
		true
	);
	if ( is_wp_error( $id ) || ! $id ) {
		throw new RuntimeException( 'No post for the content test.' );
	}
	$created[] = $id;
	if ( Blocks::storePrepared( $id, $body ) !== $id ) {
		throw new RuntimeException( 'Could not write the test pattern.' );
	}
	return $id;
};
$ref       = static function ( $id, $values = array() ) {
	return get_comment_delimited_block_content( 'core/block', array( 'ref' => $id ) + $values, '' );
};
$layout    = static function ( $caption, $path ) {
	$doc = array(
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
					'class' => 'WP_Widget_Text',
					'grid'  => 0,
					'cell'  => 0,
				),
				'text'        => '<p>' . $caption . '</p><img src="' . esc_url( home_url( $path ) ) . '" alt="">',
				'visual'      => true,
			),
		),
	);
	// Old self-closing Layout blocks cannot be indexed from a static fallback.
	return get_comment_delimited_block_content( Editor::BLOCK, array( 'panelsData' => $doc ), '' );
};
$group     = static function ( $body, $attrs = array() ) {
	return get_comment_delimited_block_content( 'core/group', $attrs, '<div class="wp-block-group">' . $body . '</div>' );
};
$heading   = static function ( $name ) {
	return get_comment_delimited_block_content(
		'core/heading',
		array(
			'metadata' => array(
				'name'     => $name,
				'bindings' => array( '__default' => array( 'source' => 'core/pattern-overrides' ) ),
			),
		),
		'<h2>A green valley</h2>'
	);
};
$unrelated = 0;
$testBlock = register_block_type(
	'so-test/walk-index',
	array(
		'render_callback' => static function () use ( &$unrelated ) {
			++$unrelated;
			return 'A dynamic tour';
		},
	)
);
if ( ! $testBlock ) {
	throw new RuntimeException( 'Could not register the unrelated block.' );
}
try {
	$trail    = $layout( 'Follow the steep ridge.', '/ridge.jpg' );
	$locked   = $layout( 'Unlisted route.', '/closed.jpg' );
	$hidden   = array( 'siteoriginPremium' => array( 'disable_logged_out' => true ) );
	$leaf     = $seed( $trail );
	$intro    = '<!-- wp:paragraph --><p>Visitor information.</p><!-- /wp:paragraph -->';
	$cover    = $seed( $group( $ref( $leaf ) ) );
	$single   = $seed( $ref( $cover ), 'page' );
	$withLead = $seed( $intro . $ref( $cover ), 'page' );
	$plain    = $seed( $ref( $seed( $intro ) ), 'page' );
	$expect( get_the_excerpt( $single ) === 'Follow the steep ridge.', 'No excerpt for a Layout inside two patterns.' );
	foreach ( array( 'block', 'core/block' ) as $name ) {
		$reference = "<!--\r\nwp:" . $name . "\t" . wp_json_encode( array( 'ref' => $leaf ) ) . ' /-->';
		$expect( get_the_excerpt( $seed( $reference, 'page' ) ) === 'Follow the steep ridge.', 'The stored pattern delimiter can include whitespace.' );
	}
	$expect( get_the_excerpt( $withLead ) === 'Visitor information.', 'Pattern text took over the native lead.' );
	$expect( Seo::analysis( 'Already handled', $plain ) === 'Already handled' && Seo::media( 'Other source', $plain ) === 'Other source', 'A native-only pattern replaced the provider result.' );

	$private  = $seed( $locked, 'wp_block', array( 'post_status' => 'private' ) );
	$password = $seed( $locked, 'wp_block', array( 'post_password' => 'coast' ) );
	$draft    = $seed( $locked, 'wp_block', array( 'post_status' => 'draft' ) );
	$other    = $seed( $locked, 'page' );
	$members  = $seed( $locked );
	update_post_meta(
		$members,
		'siteorigin_premium_meta',
		array(
			'toggle_visibility' => array(
				'target' => 'content',
				'action' => 'disable_logged_out',
			),
		)
	);
	$gated    = $seed( $group( '<p>Unlisted lookout.</p>' . $locked, $hidden ) );
	$active   = $seed( $locked );
	$omitted  = $ref( $private ) . $ref( $password ) . $ref( $draft ) . $ref( $other ) . $ref( $members ) . $ref( $gated );
	$omitted .= $ref( $active, $hidden ) . $group( $ref( $active ), $hidden ) . $ref( -1 ) . $ref( 'unknown' ) . $ref( array( $active ) );
	$nested   = $seed( $group( $ref( $cover ) . $heading( 'Lookout' ) ) . $omitted . '<!-- wp:so-test/walk-index /-->' );
	$first    = $ref( $nested, array( 'content' => array( 'Lookout' => array( 'content' => 'North <em>point</em>' ) ) ) );
	$second   = $ref( $nested, array( 'content' => array( 'Lookout' => array( 'content' => 'South point' ) ) ) );
	$body     = $intro . $first . $group( $second ) . $ref( $nested ) . '<p>End of walk.</p>';
	$host     = $seed( $body, 'page' );
	$blocked  = $seed( $omitted, 'page' );
	$expect( Excerpts::forPost( '', get_post( $blocked ) ) === '', 'A hidden pattern became an excerpt.' );
	$expect( Seo::images( array(), $blocked ) === array(), 'A hidden pattern contributed media.' );

	$cycle = $seed( $intro );
	$loop  = $seed( $ref( $cycle ) . $trail );
	$expect( Blocks::storePrepared( $cycle, $ref( $loop ) ) === $cycle, 'Could not set up circular references.' );
	$cycleHost = $seed( $ref( $cycle ) . $ref( $cycle ), 'page' );
	$expect( substr_count( Seo::analysis( '', $cycleHost ), 'Follow the steep ridge.' ) === 2, 'A cycle defeated the per-instance guard.' );
	$many = IndexPatterns::layouts( str_repeat( $ref( $leaf ), IndexPatterns::MAX_REFERENCES + 1 ) );
	$expect( count( $many ) === IndexPatterns::MAX_REFERENCES + 1 && ! empty( $many[ IndexPatterns::MAX_REFERENCES - 1 ]['innerBlocks'] ) && ! end( $many )['innerBlocks'], 'The pattern reader failed to enforce a total reference limit.' );
	$observe   = static function ( $id ) {
		$post = get_post( $id );
		return array( $post->post_content, $post->post_modified_gmt, get_post_meta( $id ), array_keys( wp_get_post_revisions( $id ) ) );
	};
	$tracked   = array( $host, $leaf, $cover, $nested, $cycle );
	$baseline  = array_map( $observe, $tracked );
	$unrelated = 0;
	$binding   = function_exists( 'get_block_bindings_source' ) && get_block_bindings_source( 'core/pattern-overrides' );
	foreach ( array( $owner, 0 ) as $reader ) {
		wp_set_current_user( $reader );
		$content = Seo::analysis( 'Provider text', $host );
		$expect( substr_count( $content, 'Follow the steep ridge.' ) === 3, 'Missing a repeated instance or unexpected extra copy.' );
		$expect( strpos( $content, 'Visitor information.' ) !== false && strpos( $content, 'End of walk.' ) !== false, 'Native paragraphs were lost.' );
		$expect( strpos( $content, 'Unlisted' ) === false && strpos( $content, 'closed.jpg' ) === false, 'Conditional or unpublished content was indexed.' );
		$expect( substr_count( $content, 'A green valley' ) === ( $binding ? 1 : 3 ), 'Pattern defaults or per-instance overrides were misplaced.' );
		if ( $binding ) {
			$expect( substr_count( $content, 'North <em>point</em>' ) === 1 && substr_count( $content, 'South point' ) === 1, 'A named override crossed pattern instances.' );
		}
		$existing = array( array( 'src' => home_url( '/beside.jpg' ) ) );
		$urls     = array_column( Seo::images( $existing, $host ), 'src' );
		$expect( $urls === array( home_url( '/beside.jpg' ), home_url( '/ridge.jpg' ) ), 'Image indexing missed a pattern, duplicated media or lost a provider entry.' );
		$expect( $unrelated === 0 && ! Seo::indexing(), 'Analysis ran a dynamic sibling or left the renderer in analysis mode.' );
	}
	wp_set_current_user( $owner );
	$expect( array_map( $observe, $tracked ) === $baseline, 'Reading a pattern changed post data, metadata, timestamps or revisions.' );
	if ( $binding ) {
		$photo     = get_comment_delimited_block_content(
			'core/image',
			array(
				'metadata' => array(
					'name'     => 'Bay',
					'bindings' => array(
						'url' => array( 'source' => 'core/pattern-overrides' ),
						'alt' => array( 'source' => 'core/pattern-overrides' ),
					),
				),
			),
			'<figure class="wp-block-image"><img src="' . esc_url( home_url( '/default.jpg' ) ) . '" alt="Default image"/></figure>'
		);
		$pictures  = $seed( $photo . $ref( $leaf ) );
		$view      = array(
			'url' => home_url( '/harbour.jpg' ),
			'alt' => 'Harbour lookout',
		);
		$projected = $seed( $ref( $pictures, array( 'content' => array( 'Bay' => $view ) ) ), 'page' );
		$expect( array_column( Seo::images( array(), $projected ), 'src' ) === array( home_url( '/harbour.jpg' ), home_url( '/ridge.jpg' ) ), 'Pattern image override disagreed with the visitor-facing image.' );
		$expect( strpos( Seo::analysis( '', $projected ), 'alt="Harbour lookout"' ) !== false, 'Image alt override missing from the reading view.' );
		$expect( get_post_field( 'post_content', $pictures, 'raw' ) === $photo . $ref( $leaf ), 'Per-instance media changed the pattern.' );
	}
	$providers = Compatibility::seo();
	if ( $providers['yoast'] ) {
		$parser = new WPSEO_Sitemap_Image_Parser();
		$expect( in_array( home_url( '/ridge.jpg' ), array_column( $parser->get_images( get_post( $single ) ), 'src' ), true ), 'The Yoast image parser missed a synced Layout.' );
	}
	if ( $providers['rankMath'] ) {
		$parser = new RankMath\Sitemap\Image_Parser();
		$expect( in_array( home_url( '/ridge.jpg' ), array_column( $parser->get_images( get_post( $single ) ), 'src' ), true ), 'The Rank Math image parser missed a synced Layout.' );
	}
	if ( $providers['seopress'] ) {
		$text = apply_filters( 'seopress_content_analysis_word_count_content', '', $single ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$expect( strpos( $text, 'Follow the steep ridge.' ) !== false, 'The SEOPress word count missed a synced Layout.' );
	}
} finally {
	wp_set_current_user( $owner );
	unregister_block_type( 'so-test/walk-index' );
	foreach ( array_reverse( $created ) as $id ) {
		wp_delete_post( $id, true );
	}
}
WP_CLI::success( $checks . ' checks for search and excerpts in synced patterns.' );
