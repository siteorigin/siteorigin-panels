<?php
/** Exercise WordPress revision entry points, old JSON layouts and failed snapshots. */
use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\Conversion;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\Revisions;
use SiteOrigin\Panels\Sources;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use an administrator on a disposable site with revisions enabled.' );
}

$checks  = 0;
$expect  = static function ( $ok, $label ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	++$checks;
};
$id      = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_title'   => 'Water on the trail',
		'post_content' => 'Before Page Builder',
		'post_status'  => 'draft',
	)
);
$read    = static function ( $post ) {
	return get_post_meta( $post, 'panels_data', true );
};
$direct  = static function () use ( $id ) {
	return wp_insert_post( wp_slash( _wp_post_revision_data( get_post( $id ) ) ), true );
};
$doc     = array(
	'grids'      => array( array( 'cells' => 1 ) ),
	'grid_cells' => array(
		array(
			'grid'   => 0,
			'weight' => 1,
		),
	),
	'widgets'    => array(
		array(
			'text'        => 'Månen and the sea',
			'panels_info' => array(
				'class' => 'WP_Widget_Text',
				'grid'  => 0,
				'cell'  => 0,
			),
		),
	),
	'custom'     => array(
		'class' => 'My\\Editor\\Example',
		'label' => '誰の “trail”',
		'query' => 's=woods&author=3',
	),
);
$json    = wp_json_encode( $doc, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
$encoded = wp_json_encode( $json );
$native  = static function ( $keys, $type ) {
	if ( $type === 'page' ) {
		$keys[] = 'panels_data';
	}
	return array_unique( $keys );
};
$fail    = static function ( $decision, $post_id, $key ) {
	return $key === 'panels_data' && wp_is_post_revision( $post_id ) ? false : $decision;
};
$viewer  = get_current_user_id();
$preview = $GLOBALS['wp_query']->is_preview;
try {
	$expect( $id && wp_revisions_enabled( get_post( $id ) ), 'Test requires a page with revisions.' );
	$plain = _wp_put_post_revision( $id );
	$expect( $plain && ! is_wp_error( $plain ), 'Could not save a plain revision.' );
	update_post_meta( $id, 'panels_data', wp_slash( $doc ) );
	$copied = $direct();
	$expect( ! is_wp_error( $copied ) && $read( $copied ) === $doc, 'An importer using wp_insert_post did not get a layout snapshot.' );
	$expect( has_action( 'save_post', array( Revisions::single(), 'save_post' ) ) === 11, 'The legacy revision hook must be removable.' );
	update_post_meta( $id, 'panels_data', wp_slash( $json ) );
	Admin::snapshot( $copied );
	$expect( $read( $copied ) === $doc, 'Running a second hook changed a saved revision.' );
	$one = _wp_put_post_revision( $id );
	$expect( $read( $one ) === $json, 'Single-encoded JSON changed on save.' );
	$diff = Revisions::single()->revisions_field( '', 'panels_data_field', get_post( $one ) );
	$expect( strpos( $diff, 'Månen and the sea' ) !== false, 'The comparison screen lost JSON layout text.' );
	update_post_meta( $id, 'panels_data', wp_slash( $encoded ) );
	$two = _wp_put_post_revision( $id );
	$expect( $read( $two ) === $encoded, 'Double-encoded JSON changed on save.' );
	$expect( count( get_post_meta( $two, 'panels_data' ) ) === 1, 'Both hooks wrote the same metadata.' );
	$observed = array();
	$index    = static function ( $restored ) use ( $id, $read, &$observed ) {
		if ( $restored === $id ) {
			$observed[] = $read( $restored );
		}
	};
	add_action( 'wp_restore_post_revision', $index, 11 );
	wp_restore_post_revision( $one );
	$expect( $read( $id ) === $json, 'Restoring the first JSON revision changed its bytes.' );
	wp_restore_post_revision( $two );
	remove_action( 'wp_restore_post_revision', $index, 11 );
	$expect( $observed === array( $json, $encoded ), 'A revision listener indexed the previous layout.' );
	$expect( $read( $id ) === $encoded, 'Restoring the second JSON revision lost the layout.' );
	$auto = _wp_put_post_revision( $id, true );
	$expect( wp_is_post_autosave( $auto ) && ! metadata_exists( 'post', $auto, 'panels_data' ) && ! metadata_exists( 'post', $auto, '_so_layout_revision' ), 'An autosave inherited a stale layout.' );
	update_metadata( 'post', $auto, 'panels_data', wp_slash( $doc ) );
	Admin::snapshot( $auto );
	$expect( $read( $auto ) === $doc, 'An older per-author autosave was replaced.' );
	$GLOBALS['wp_query']->is_preview = true;
	$previewRevision                 = _wp_put_post_revision( $id );
	$GLOBALS['wp_query']->is_preview = $preview;
	$expect( ! metadata_exists( 'post', $previewRevision, 'panels_data' ) && ! metadata_exists( 'post', $previewRevision, '_so_layout_revision' ), 'Rendering a preview created layout metadata.' );
	$old = Documents::read( $id );
	$expect( Conversion::run( $id, 'refresh', true ) === $id, 'Classic copy refresh failed.' );
	$expect( $read( $id ) === $encoded && strpos( get_post_field( 'post_content', $id, 'raw' ), 'Månen and the sea' ) !== false, 'Refreshing HTML changed the stored layout or lost the readable text.' );
	$expect( Documents::restore( $id ) === $id && Documents::read( $id ) === $old, 'Refresh cannot be reversed exactly.' );
	$expect( Conversion::run( $id, 'block', true ) === $id && $read( $id ) === '', 'Conversion to a block failed.' );
	$expect( Documents::restore( $id ) === $id && Documents::read( $id ) === $old, 'Restoring a conversion lost the original JSON.' );
	$bad = _wp_put_post_revision( $id );
	update_metadata( 'post', $bad, 'panels_data', '{"grids":[' );
	wp_restore_post_revision( $bad );
	$expect( $read( $id ) === $encoded, 'An incomplete snapshot cleared the live layout.' );
	$expect( get_transient( 'so_panels_message_' . $viewer ), 'Restoring an incomplete snapshot needs a warning.' );
	$missing = _wp_put_post_revision( $id );
	delete_metadata( 'post', $missing, 'panels_data' );
	wp_restore_post_revision( $missing );
	$expect( $read( $id ) === $encoded, 'A missing layout was mistaken for an intentional removal.' );
	add_filter( 'update_post_metadata', $fail, 10, 3 );
	$blocked = _wp_put_post_revision( $id );
	remove_filter( 'update_post_metadata', $fail );
	$expect( ! metadata_exists( 'post', $blocked, 'panels_data' ), 'The simulated write failure did not run.' );
	wp_restore_post_revision( $blocked );
	$expect( $read( $id ) === $encoded, 'A failed snapshot removed a valid layout.' );

	// An importer can commit an independent layout in the middle of a restore.
	$newer                       = $doc;
	$newer['widgets'][0]['text'] = 'A later independent change';
	$ran                         = false;
	$save                        = static function ( $mid, $target, $key ) use ( $id, $newer, &$ran ) {
		if ( ! $ran && $key === 'panels_data' && (int) $target === $id ) {
			$ran = true;
			update_post_meta( $id, 'panels_data', wp_slash( $newer ) );
			update_post_meta( $id, Sources::ARCHIVED, 1 );
		}
	};
	add_action( 'updated_post_meta', $save, 10, 3 );
	try {
		$failed = Documents::restoreRevision( $id, $one );
	} finally {
		remove_action( 'updated_post_meta', $save, 10 );
	}
	wp_cache_delete( $id, 'post_meta' );
	$expect( $ran && is_wp_error( $failed ), 'Report a competing revision write.' );
	$expect( $read( $id ) === $newer && get_post_meta( $id, Sources::ARCHIVED, true ), 'Keep a newer layout and its archive status after an interrupted restore.' );
	update_post_meta( $id, 'panels_data', wp_slash( $encoded ) );
	delete_post_meta( $id, Sources::ARCHIVED );
	if ( function_exists( 'wp_post_revision_meta_keys' ) ) {
		add_filter( 'wp_post_revision_meta_keys', $native, 10, 2 );
		$registered = _wp_put_post_revision( $id );
		$expect( get_post_meta( $registered, 'panels_data' ) === array( $encoded ), 'A field revisioned by WordPress must have exactly one value.' );
		update_post_meta( $id, 'panels_data', wp_slash( $doc ) );
		wp_restore_post_revision( $registered );
		$expect( $read( $id ) === $encoded, 'Native revisioned metadata failed to restore.' );
		remove_filter( 'wp_post_revision_meta_keys', $native );
	}
	update_post_meta( $id, Sources::ARCHIVED, 1 );
	wp_restore_post_revision( $plain );
	$expect( ! metadata_exists( 'post', $id, 'panels_data' ) && ! metadata_exists( 'post', $id, Sources::ARCHIVED ), 'Restoring a plain revision retained a layout or an archive flag.' );
} finally {
	remove_filter( 'wp_post_revision_meta_keys', $native );
	remove_filter( 'update_post_metadata', $fail );
	$GLOBALS['wp_query']->is_preview = $preview;
	delete_transient( 'so_panels_message_' . $viewer );
	if ( $id ) {
		wp_delete_post( $id, true );
	}
}
WP_CLI::success( "$checks revision compatibility checks passed." );
