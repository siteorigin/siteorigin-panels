<?php
/** Run on a disposable site as an administrator, with and without SEO providers. */
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Audience;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Excerpts;
use SiteOrigin\Panels\Plugin;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a local site with disposable posts.' );
}
$checks  = 0;
$expect  = static function ( $actual, $wanted, $description ) use ( &$checks ) {
	if ( $actual !== $wanted ) {
		throw new RuntimeException( $description . ' ' . wp_json_encode( $actual ) );
	}
	++$checks;
};
$prior   = $GLOBALS['post'] ?? null;
$query   = $GLOBALS['wp_query'];
$widget  = static function ( $row, $body, $class = 'WP_Widget_Text' ) {
	return array(
		'title'       => 'Widget label',
		'text'        => $body,
		'panels_info' => array(
			'grid'  => $row,
			'cell'  => 0,
			'class' => $class,
		),
	);
};
$base    = array(
	'grids'      => array_fill( 0, 3, array( 'cells' => 1 ) ),
	'grid_cells' => array_map(
		static function ( $row ) {
			return array(
				'grid'   => $row,
				'weight' => 1,
			);
		},
		array( 0, 1, 2 )
	),
);
$length  = static function () {
	return 6;
};
$tail    = static function () {
	return ' [more]';
};
$custom  = static function ( $classes ) {
	$classes[] = 'Travel_Copy';
	return $classes;
};
$index   = static function ( $label, $text ) {
	return '<small>' . esc_html( $text ) . '</small>';
};
$counter = 0;
add_shortcode(
	'so_excerpt_test',
	static function () use ( &$counter ) {
		++$counter;
		return 'Dynamic';
	}
);
// A Related Posts section can install its own Blog widget length at 1000
// while rendering a single post. Keep this fixture's six-word limit stable.
add_filter( 'excerpt_length', $length, PHP_INT_MAX );
add_filter( 'excerpt_more', $tail, 1000 );
$ids = array();
try {
	$make            = static function ( $content = '' ) use ( &$ids ) {
		$id = wp_insert_post(
			wp_slash(
				array(
					'post_title'   => 'Excerpt test',
					'post_status'  => 'draft',
					'post_content' => $content,
				)
			)
		);
		if ( ! $id ) {
			throw new RuntimeException( 'Could not create test post.' );
		}
		$ids[] = $id;
		return $id;
	};
	$classic         = $make();
	$other           = $make( '<p>Unrelated article.</p>' );
	$GLOBALS['post'] = get_post( $other );
	$set             = static function ( ...$widgets ) use ( $base, $classic ) {
		$doc = $base + array( 'widgets' => $widgets );
		update_post_meta( $classic, 'panels_data', wp_slash( $doc ) );
		return $doc;
	};
	$set( $widget( 0, 'The first notes.' ), $widget( 1, 'Another line from our walker.' ), $widget( 2, 'Ignore this.' ) );
	$expect( get_the_excerpt( $classic ), 'The first notes. Another line from [more]', 'Use the requested post and WordPress length.' );
	$expect( get_the_excerpt( $other ), 'Unrelated article.', 'Ordinary article unaffected.' );
	$expect( Plugin::single()->generate_post_excerpt( 'Explicit words', $classic ), 'Explicit words', 'Respect authored excerpts.' );
	$set( $widget( 0, 'Lower case', 'wp_widget_text' ) );
	$expect( get_the_excerpt( $classic ), 'Lower case', 'A core widget class was stored in a different case.' );
	$set( $widget( 2, 'Third' ), $widget( 1, 'Second' ), $widget( 2, 'Last' ) );
	$expect( get_the_excerpt( $classic ), 'Second', 'Only the first two rows participate, including unsorted exports.' );
	$set( $widget( 0, '<p>Blue sky</p><p>Green sea</p> [so_excerpt_test]' ) );
	$expect( get_the_excerpt( $classic ), 'Blue sky Green sea', 'Separate paragraphs and remove shortcodes.' );
	$expect( $counter, 0, 'No shortcode executed.' );
	$set( $widget( 0, '黑色', 'WP_Widget_Black_Studio_TinyMCE' ), $widget( 1, 'مدينة', 'SiteOrigin_Widget_Editor_Widget' ) );
	$expect( get_the_excerpt( $classic ), '黑色 مدينة', 'Preserve multilingual widget content.' );
	$set( $widget( 0, 'Unregistered article', 'Travel_Copy' ) );
	$expect( get_the_excerpt( $classic ), '', 'No automatic excerpt from unknown widget settings.' );
	add_filter( 'siteorigin_panels_excerpt_widgets', $custom );
	$expect( get_the_excerpt( $classic ), 'Unregistered article', 'Allow a custom text widget.' );
	remove_filter( 'siteorigin_panels_excerpt_widgets', $custom );
	// The text widget can run shortcodes before WordPress sees its More marker.
	// Neither the visible text after the cut nor the restricted link label
	// belongs in a teaser. The single post still needs both public sections.
	$breakId = $make();
	$expect(
		wp_update_post(
			array(
				'ID'          => $breakId,
				'post_status' => 'publish',
			)
		),
		$breakId,
		'Publish a temporary archive item.'
	);
	$cut    = 'Inshore [toggle_visibility logged="in"]Crossing permit <!--more View route--> Inner rate[/toggle_visibility] Outshore';
	$before = $base + array( 'widgets' => array( $widget( 0, $cut ), $widget( 1, 'Last ferry' ) ) );
	update_post_meta( $breakId, 'panels_data', wp_slash( $before ) );
	$admin                   = get_current_user_id();
	$primary                 = $GLOBALS['wp_the_query'];
	$loop                    = new WP_Query();
	$loop->post              = get_post( $breakId );
	$loop->queried_object    = $loop->post;
	$loop->queried_object_id = $breakId;
	$GLOBALS['post']         = $loop->post;
	$GLOBALS['wp_query']     = $loop;
	$GLOBALS['wp_the_query'] = $loop;
	$defaultLink             = '';
	$observe                 = static function ( $link ) use ( &$defaultLink ) {
		$defaultLink = $link;
		return $link;
	};
	add_filter( 'the_content_more_link', $observe, -1000 );
	try {
		foreach ( array( 0, $admin ) as $viewer ) {
			wp_set_current_user( $viewer );
			$loop->is_single   = false;
			$loop->is_singular = false;
			$expect( get_the_excerpt( $breakId ), 'Inshore', 'A shared excerpt stops at a More marker inside a restricted range.' );
			$defaultLink = '';
			$teaser      = apply_filters( 'the_content', '' );
			$expect( strpos( $teaser, 'Inshore' ) !== false && strpos( $defaultLink, '#more-' . $breakId ) !== false && strpos( $defaultLink, 'View route' ) === false, true, 'Offer a public link before a theme customizes it.' );
			$expect( preg_match( '~View route|Outshore|Inner rate|Last ferry|toggle_visibility~', $teaser ), 0, 'Keep the restricted label and continuation out of the archive.' );
			$loop->is_single   = true;
			$loop->is_singular = true;
			$whole             = apply_filters( 'the_content', '' );
			$expect( strpos( $whole, 'id="more-' . $breakId . '"' ) !== false && strpos( $whole, 'Outshore' ) !== false && strpos( $whole, 'Last ferry' ) !== false, true, 'Restore the complete public article around the anchor.' );
			$allowed = $viewer && Audience::provider() && shortcode_exists( 'toggle_visibility' );
			$expect( strpos( $teaser, 'Crossing permit' ) !== false, $allowed, 'Only the intended audience gets the first restricted phrase.' );
			$expect( strpos( $whole, 'Inner rate' ) !== false, $allowed, 'The second restricted phrase shares the same audience.' );
		}
	} finally {
		remove_filter( 'the_content_more_link', $observe, -1000 );
		wp_set_current_user( $admin );
		$GLOBALS['wp_the_query'] = $primary;
		$GLOBALS['post']         = get_post( $other );
		$GLOBALS['wp_query']     = $query;
	}
	$expect( get_post_meta( $breakId, 'panels_data', true ), $before, 'Shortcode and link handling do not rewrite the layout.' );
	$doc = $set( $widget( 0, 'Start.<!--more The next hill--> Hidden.' ), $widget( 1, 'Also hidden.' ) );
	$expect( get_the_excerpt( $classic ), 'Start.', 'Honor More markers.' );
	$GLOBALS['post']     = get_post( $classic );
	$GLOBALS['wp_query'] = new WP_Query();
	$defaultLink         = '';
	add_filter( 'the_content_more_link', $observe, -1000 );
	try {
		$archive = Plugin::single()->generate_post_content( '' );
	} finally {
		remove_filter( 'the_content_more_link', $observe, -1000 );
	}
	$expect( strpos( $defaultLink, 'The next hill</a>' ) !== false && strpos( $defaultLink, '#more-' . $classic ) !== false && strpos( $archive, 'Hidden' ) === false, true, 'Archive links use the author label and hide the rest.' );
	add_filter( 'the_content_more_link', $index, 100, 2 );
	$expect( strpos( Plugin::single()->generate_post_content( '' ), '<small>The next hill</small>' ) !== false, true, 'Themes may change the link.' );
	remove_filter( 'the_content_more_link', $index, 100 );
	$GLOBALS['wp_query']->is_singular = true;
	$single                           = Plugin::single()->generate_post_content( '' );
	$expect( strpos( $single, 'id="more-' . $classic . '"' ) !== false && strpos( $single, 'Also hidden.' ) !== false, true, 'Singular pages include the anchor and full body.' );
	$expect( get_the_excerpt( $other ), 'Unrelated article.', 'A global builder post cannot replace a different article in an index.' );
	$locked                = get_post( $classic );
	$locked->post_password = 'temporary';
	$expect( Excerpts::forPost( '', $locked ), '', 'No password-protected content.' );
	$block  = get_comment_delimited_block_content( Editor::BLOCK, array( 'panelsData' => $doc ), '' );
	$target = $make();
	Blocks::storePrepared( $target, $block );
	$expect( get_the_excerpt( $target ), 'Start.', 'Released self-closing block.' );
	$group = '<!-- wp:group --><div class="wp-block-group">' . serialize_block( Blocks::block( $doc ) ) . '</div><!-- /wp:group -->';
	Blocks::storePrepared( $target, $group );
	$expect( get_the_excerpt( $target ), 'Start.', 'Layout block in a Group.' );
	Blocks::storePrepared( $target, '<!-- wp:paragraph --><p>Earlier introduction.</p><!-- /wp:paragraph -->' . $group );
	update_post_meta( $target, 'panels_data', $doc );
	$expect( get_the_excerpt( $target ), 'Earlier introduction.', 'Leading native content wins over a stale classic layout and later blocks.' );
	$expect( get_post_meta( $classic, 'panels_data', true ), $doc, 'No metadata changes during excerpt generation.' );
} finally {
	$GLOBALS['post']     = $prior;
	$GLOBALS['wp_query'] = $query;
	remove_filter( 'excerpt_length', $length, PHP_INT_MAX );
	remove_filter( 'excerpt_more', $tail, 1000 );
	remove_filter( 'siteorigin_panels_excerpt_widgets', $custom );
	remove_filter( 'the_content_more_link', $index, 100 );
	remove_shortcode( 'so_excerpt_test' );
	foreach ( $ids as $id ) {
		wp_delete_post( $id, true );
	}
}
WP_CLI::success( "$checks excerpt checks passed." );
