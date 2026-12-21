<?php
/** Exercise copies inside Gutenberg documents with independent block owners. */
use SiteOrigin\Panels\BlockCopies;
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Conversion;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\IndexPatterns;
use SiteOrigin\Panels\Layouts;
use SiteOrigin\Panels\Library;
use SiteOrigin\Panels\Rollback;
use SiteOrigin\Panels\Sources;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Run as an administrator on a disposable site.' );
}
$checks  = 0;
$expect  = static function ( $ok, $description ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $description );
	}
	++$checks;
};
$created = array();
$owner   = get_current_user_id();
$early   = null;
$late    = null;
try {
	$id = wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_status' => 'draft',
			'post_title'  => 'Mixed document',
		)
	);
	$expect( $id > 0, 'Create the test page.' );
	$created[]                    = $id;
	$put                          = static function ( $text ) use ( $id ) {
		// Simulate an existing imported page, before any v3 save hooks ran.
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_content' => $text ), array( 'ID' => $id ) );
		clean_post_cache( $id );
		if ( get_post_field( 'post_content', $id, 'raw' ) !== $text ) {
			throw new RuntimeException( 'Could not store the exact test fixture.' );
		}
	};
	$doc                          = array(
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
					'class'     => 'WP_Widget_Text',
					'grid'      => 0,
					'cell'      => 0,
					'widget_id' => 'cove',
				),
				'text'        => 'Cape "fynbos" • مدخل \\ Path',
				'options'     => (object) array( '0' => new stdClass() ),
			),
		),
	);
	$attrs                        = array(
		'panelsData' => $doc,
		'metadata'   => array( 'name' => 'Cove' ),
		'extra'      => new stdClass(),
	);
	$make                         = static function ( $attrs ) {
		return get_comment_delimited_block_content( Editor::BLOCK, $attrs, '' );
	};
	$public                       = $make( $attrs );
	$secret                       = $doc;
	$secret['widgets'][0]['text'] = 'Ranger-only map';
	$private                      = $make( array( 'panelsData' => $secret ) );
	$encoded                      = $make( array( 'panelsData' => wp_json_encode( $doc ) ) );
	$top                          = "<!-- wp:paragraph  -->\r\n<p>Before.. &amp; after 🐦</p>\r\n<!-- /wp:paragraph -->\n"
		. '<!-- wp:partner/example   {"identity":{},"ids":{"0":[]},"feed":"a=1\u0026b=2"} /-->' . "\r\n";
	$group                        = '<!-- wp:group {"siteoriginPremium":{"disable_logged_out":true}} --><div class="wp-block-group">';
	$end                          = '</div><!-- /wp:group -->';
	$tail                         = "\n<!-- wp:heading {\"level\":3} -->\n<h3>Sunrise</h3>\n<!-- /wp:heading -->";
	$original                     = $top . $public . $group . $private . $end . $encoded . $tail;
	// An XML export can retain line breaks and tabs within the comment delimiter.
	foreach ( array( "\n", "\r\n", '  ', "\t", " \t\n" ) as $space ) {
		$opening = '<!--' . $space . 'wp:' . Editor::BLOCK . $space . serialize_block_attributes( $attrs );
		$spaced  = $opening . ' /-->';
		$put( $spaced );
		$expect( parse_blocks( $spaced )[0]['blockName'] === Editor::BLOCK, 'WordPress must recognize this spelling.' );
		$expect( Conversion::describe( $id )['source'] === 'block' && Sources::blocks( $spaced ), 'A spaced Layout must never be wrapped in a classic widget.' );
		$expect( count( Layouts::single()->get_qualifying_block_layouts( get_post( $id ) ) ) === 1 && IndexPatterns::layouts( $spaced ), 'Read the same block through the layout API and indexers.' );
		$withCopy = Blocks::block( $doc, $attrs );
		$copy     = '<!--' . $space . 'wp:' . Editor::BLOCK . $space . serialize_block_attributes( $withCopy['attrs'] );
		$full     = $copy . ' -->' . $withCopy['innerHTML'] . '<!--' . $space . '/wp:' . Editor::BLOCK . ' -->';
		$expect( Rollback::prepare( $full, $count ) === $copy . ' /-->' && 1 === $count, 'A rollback must preserve the original opening whitespace and JSON.' );
	}
	$library = Library::single()->query( 'clone_page', 'Mixed document', 1 );
	$expect( in_array( $id, array_column( $library['items'], 'id' ), true ), 'The page can be found before the template library paginates results.' );
	$update = wp_update_post(
		wp_slash(
			array(
				'ID'           => $id,
				'post_content' => $spaced . $tail,
			)
		),
		true
	);
	$edited = get_post_field( 'post_content', $id, 'raw' );
	$expect( $update === $id && $edited === $spaced . $tail, 'A neighboring edit keeps the original Layout delimiter and data.' );
	$update = wp_update_post(
		wp_slash(
			array(
				'ID'           => $id,
				'post_content' => str_replace( 'fynbos', 'seagrass', $edited ),
			)
		),
		true
	);
	$edited = get_post_field( 'post_content', $id, 'raw' );
	$expect( $update === $id && strpos( $edited, 'class="so-content"' ) !== false && strpos( $edited, 'seagrass' ) !== false && substr( $edited, -strlen( $tail ) ) === $tail, 'Saving a changed Layout with unusual delimiters refreshes only the Layout.' );
	$put( $top . $group . $spaced . $end );
	$inside = Conversion::describe( $id );
	$expect( $inside['source'] === 'mixed' && $inside['copies']->conditional() && ! Layouts::single()->get_qualifying_block_layouts( get_post( $id ) ), 'A nested block can be refreshed but never targeted as a top-level layout.' );
	$put( '<pre>&lt;!-- wp:' . Editor::BLOCK . ' /--&gt;</pre>' );
	$expect( Conversion::describe( $id )['source'] === 'content', 'An escaped code example remains prose.' );
	$put( $original );
	$plan = Conversion::describe( $id );
	$expect( $plan['source'] === 'mixed' && array_keys( $plan['choices'] ) === array( 'refresh' ), 'Only a copy refresh can change this mixed page.' );
	$expect( $plan['rows'] === 3 && $plan['widgets'] === 3 && $plan['copies']->conditional(), 'Include the Layout inside a restricted ancestor in the summary.' );
	$expect( is_wp_error( Conversion::run( $id, 'builder', true ) ) && is_wp_error( Conversion::run( $id, 'portable', true ) ), 'Never replace an entire mixed document.' );
	$draft = Conversion::run( $id, 'refresh', false, $plan['token'] );
	$expect( is_int( $draft ) && $draft !== $id && get_post_status( $draft ) === 'draft', 'Refresh into an independent draft.' );
	$created[] = $draft;
	$expect( get_post_field( 'post_content', $id, 'raw' ) === $original && ! metadata_exists( 'post', $id, Documents::BACKUP ), 'A draft leaves the original untouched.' );
	$body = get_post_field( 'post_content', $draft, 'raw' );
	$expect( strpos( $body, $top ) === 0 && substr( $body, -strlen( $tail ) ) === $tail, 'Preserve sibling bytes, spacing, Unicode and JSON types.' );
	$expect( strpos( $body, $group ) !== false && strpos( $body, $end ) !== false, 'Keep the exact group comments.' );
	$expect( substr_count( $body, 'class="so-content"' ) === 2, 'Both public layouts received a readable copy.' );
	$expect( substr_count( $body, 'Ranger-only map' ) === 1, 'The restricted text can occur only in its existing layout data.' );
	$expect( strpos( $body, '"options":{"0":{}}' ) !== false && strpos( $body, '"extra":{}' ) !== false, 'Preserve empty and numerically keyed objects.' );
	$expect( strpos( $body, '"panelsData":"' ) !== false, 'Keep JSON-encoded panel data in its original representation.' );
	$collapsed = Rollback::prepare( $body, $count );
	$expect( $count === 2 && strpos( $collapsed, '"panelsData":"' ) !== false && strpos( $collapsed, 'class="so-content"' ) === false, 'A refreshed historical JSON layout can still be prepared for the older editor.' );
	$expect( ! metadata_exists( 'post', $draft, 'panels_data' ), 'The draft stays a block document.' );

	$put( $original . "\n" );
	$expect( is_wp_error( Conversion::run( $id, 'refresh', true, $plan['token'] ) ), 'A stale review cannot replace a changed sibling.' );
	$put( $original );
	$expect( Conversion::run( $id, 'refresh', true ) === $id, 'Refresh the original after review.' );
	$expect( get_post_field( 'post_content', $id, 'raw' ) === $body, 'An in-place refresh produces exactly what was reviewed.' );
	$backup = get_post_meta( $id, Documents::BACKUP, true );
	$expect( $backup['content'] === $original, 'Save the complete original for restoration.' );
	$expect( Conversion::run( $id, 'refresh', true ) === $id && get_post_meta( $id, Documents::BACKUP, true ) === $backup, 'A second refresh is a no-op and keeps the first backup.' );
	$put( $body . $tail );
	$review = Conversion::describe( $id );
	$expect( ! isset( $review['choices']['restore'] ) && isset( $review['warnings']['restore'] ), 'A fresh review cannot offer to overwrite later edits.' );
	$expect( is_wp_error( Documents::restore( $id ) ) && Documents::read( $id )['content'] === $body . $tail && get_post_meta( $id, Documents::BACKUP, true ) === $backup, 'Retain both a newer document and the earlier snapshot.' );
	$put( $body );
	$meta = get_post_meta( $id, 'siteorigin_premium_meta', true );
	update_post_meta( $id, 'siteorigin_premium_meta', array( 'toggle_visibility' => array( 'target' => 'logged_in' ) ) );
	$expect( is_wp_error( Documents::restore( $id ) ), 'A visibility policy can change independently of the page body.' );
	if ( '' === $meta ) {
		delete_post_meta( $id, 'siteorigin_premium_meta' );
	} else {
		update_post_meta( $id, 'siteorigin_premium_meta', wp_slash( $meta ) );
	}
	$expect( Conversion::run( $id, 'restore', true ) === $id && get_post_field( 'post_content', $id, 'raw' ) === $original, 'Restore the exact original, including legacy self-closing blocks.' );
	$backup = get_post_meta( $id, Documents::BACKUP, true );

	$early = static function ( $raw ) {
		return str_replace( 'Sunrise', 'Noon', $raw );
	};
	add_filter( 'content_save_pre', $early, 100 );
	$result = Conversion::run( $id, 'refresh', true );
	remove_filter( 'content_save_pre', $early, 100 );
	$expect( is_wp_error( $result ) && $result->get_error_code() === 'so_refresh_filtered', 'Catch changes by an early save filter.' );
	$expect( Documents::read( $id )['content'] === $original && get_post_meta( $id, Documents::BACKUP, true ) === $backup, 'A rejected save leaves the content and recovery snapshot in place.' );
	$late = static function ( $data, $post ) use ( $id ) {
		if ( (int) ( $post['ID'] ?? 0 ) === $id ) {
			$data['post_content'] = str_replace( 'Sunrise', 'Late afternoon', $data['post_content'] );
		}
		return $data;
	};
	add_filter( 'wp_insert_post_data', $late, 600, 2 );
	$result = Conversion::run( $id, 'refresh', true );
	remove_filter( 'wp_insert_post_data', $late, 600 );
	$expect( is_wp_error( $result ) && $result->get_error_code() === 'so_refresh_filtered', 'A later filter cannot change a neighboring heading either.' );
	$expect( Documents::read( $id )['content'] === $original && get_post_meta( $id, Documents::BACKUP, true ) === $backup, 'Retain the previous document and snapshot after a late conflict.' );
	$expect( Conversion::run( $id, 'refresh', true ) === $id && Documents::read( $id )['content'] === $body, 'Remove the temporary guards after a failed save.' );

	$button    = '<!-- wp:sowb/siteorigin-widget-button-widget {"widgetClass":"SiteOrigin_Widget_Button_Widget","widgetData":{"text":"See the map","url":"/map/"}} /-->';
	$mirror    = '<!-- wp:siteorigin-premium/mirror {"slug":"trail-information"} /-->';
	$neighbors = $top . $button . "\r\n" . $mirror . $tail;
	$put( $neighbors . $public );
	$observed = array();
	$watch    = static function ( $data, $fields ) use ( $id, $draft, &$observed ) {
		if ( (int) ( $fields['ID'] ?? 0 ) === $id && 'page' === $data['post_type'] ) {
			$text       = wp_unslash( $data['post_content'] );
			$observed[] = array(
				BlockCopies::preservesSiblings( $id, $text ),
				BlockCopies::preservesSiblings( $id, $text . ' ' ),
				BlockCopies::preservesSiblings( $draft, $text ),
			);
		}
		return $data;
	};
	add_filter( 'wp_insert_post_data', $watch, 1, 2 );
	try {
		$expect( Conversion::run( $id, 'refresh', true ) === $id, 'Other plugins must leave the reviewed document intact.' );
		$refreshed = Documents::read( $id )['content'];
		$expect( strpos( $refreshed, $neighbors ) === 0 && false !== strpos( $refreshed, 'class="so-content"' ), 'Prepare only Page Builder content.' );
		$expect( ! BlockCopies::preservesSiblings( $id, $refreshed ), 'The companion scope must close after a successful save.' );
		$expect( Conversion::run( $id, 'restore', true ) === $id && Documents::read( $id )['content'] === $neighbors . $public, 'Return every original delimiter, including dynamic neighbors.' );
	} finally {
		remove_filter( 'wp_insert_post_data', $watch, 1 );
	}
	$expect( $observed === array_fill( 0, 2, array( true, false, false ) ), 'Only the precise copied page and reviewed restore are eligible.' );
	$expect( ! BlockCopies::preservesSiblings( $id, $neighbors . $public ), 'Restore must release the companion scope.' );

	// A revision listener or a second editor may update the page after review.
	$other   = $neighbors . $public . $tail;
	$replace = static function ( $mid, $postId, $key ) use ( $put, $other, $id ) {
		if ( $id === $postId && Documents::BACKUP === $key ) {
			$put( $other );
		}
	};
	$backup  = get_post_meta( $id, Documents::BACKUP, true );
	add_action( 'updated_post_meta', $replace, 10, 3 );
	try {
		$result = Conversion::run( $id, 'refresh', true );
	} finally {
		remove_action( 'updated_post_meta', $replace, 10 );
	}
	$expect( is_wp_error( $result ) && $result->get_error_code() === 'so_conversion_stale' && Documents::read( $id )['content'] === $other, 'Keep an edit arriving during backup.' );
	$expect( get_post_meta( $id, Documents::BACKUP, true ) === $backup, 'The failed operation did not replace an earlier undo.' );

	$broken = array(
		'changed human content' => get_comment_delimited_block_content( Editor::BLOCK, $attrs, '<p>Handwritten replacement</p>' ),
		'bad data'              => $make( array( 'panelsData' => 'unknown' ) ),
		'truncated comment'     => str_replace( ' /-->', ' -->', $public ),
		'child blocks'          => get_comment_delimited_block_content( Editor::BLOCK, $attrs, $top ),
	);
	foreach ( $broken as $reason => $invalid ) {
		$input = $top . $public . $invalid;
		$put( $input );
		$expect( is_wp_error( Conversion::run( $id, 'refresh', true ) ) && Documents::read( $id )['content'] === $input, 'Reject the complete refresh for ' . $reason );
	}
	$put( $original );
	wp_set_current_user( 0 );
	$expect( is_wp_error( Conversion::run( $id, 'refresh', true ) ), 'Require permission on the original post.' );
	WP_CLI::success( "$checks mixed copy refresh checks passed." );
} finally {
	wp_set_current_user( $owner );
	if ( $early ) {
		remove_filter( 'content_save_pre', $early, 100 );
	}
	if ( $late ) {
		remove_filter( 'wp_insert_post_data', $late, 600 );
	}
	foreach ( $created as $id ) {
		wp_delete_post( $id, true );
	}
}
