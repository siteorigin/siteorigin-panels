<?php
/** Run with wp eval-file tests/revisions.php --user=<administrator>. */
use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Settings;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use an administrator on a disposable site with revisions enabled.' );
}

$checks   = 0;
$expect   = static function ( $ok, $name ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $name );
	}
	++$checks;
};
$saved    = get_option( Settings::OPTION, null );
$owner    = get_current_user_id();
$before   = $_POST;
$original = '<p>An older page. Backslashes \\ and ‘quotes’.</p>';
$id       = wp_insert_post(
	wp_slash(
		array(
			'post_type'    => 'page',
			'post_title'   => 'Revision round trip',
			'post_content' => $original,
			'post_status'  => 'draft',
		)
	)
);
$latest   = static function () use ( $id ) {
	$versions = wp_get_post_revisions(
		$id,
		array(
			'orderby'     => 'ID',
			'order'       => 'DESC',
			'numberposts' => 1,
		)
	);
	return (int) key( $versions );
};
try {
	$expect( $id && wp_revisions_enabled( get_post( $id ) ), 'Revisions are required' );
	Settings::single()->set( 'copy-content', true );
	$doc   = array(
		'grids'      => array(
			array(
				'cells' => 1,
				'label' => 'First version',
			),
		),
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
				'title'       => 'Twilight',
				'text'        => 'First version',
			),
		),
		'other'      => array(
			'path'    => '\\SiteOrigin\\Data',
			'unicode' => 'Água 文',
		),
	);
	$first = Admin::single()->save( $id, $doc );
	$one   = $latest();
	$expect( get_post_meta( $one, 'panels_data', true ) === $first, 'Latest revision has the corresponding layout' );
	$expect( get_post_meta( $id, Documents::BACKUP, true )['content'] === $original, 'Pre-builder content saved exactly' );
	$next                      = $first;
	$next['grids'][0]['label'] = 'Changed label only';
	$second                    = Admin::single()->save( $id, $next );
	$two                       = $latest();
	$expect( $two > $one && get_post_meta( $two, 'panels_data', true ) === $second, 'Layout-only update creates a revision' );
	Admin::single()->save( $id, $next );
	$expect( $latest() === $two, 'No revision for an unchanged submission' );
	$classic = Documents::read( $id );
	Admin::single()->save( $id, $second, 'block' );
	$converted    = Documents::read( $id );
	$blockVersion = $latest();
	$expect( $converted['layout'] === '' && has_block( Editor::BLOCK, $converted['content'] ), 'Converted' );
	$expect( ! metadata_exists( 'post', $blockVersion, 'panels_data' ), 'Block revision has no classic metadata' );
	$expect( Documents::restore( $id ) === $id && Documents::read( $id ) === $classic, 'Restore prior content and exact layout' );
	$expect( Documents::restore( $id ) === $id && Documents::read( $id ) === $converted, 'Reversing the restore is lossless' );
	wp_restore_post_revision( $one );
	$expect( get_post_meta( $id, 'panels_data', true ) === $first, 'WordPress revision restores first layout' );
	wp_restore_post_revision( $blockVersion );
	$expect( Documents::read( $id ) === $converted, 'WordPress revision returns to layout block' );
	$_POST = array(
		'_sopanels_nonce' => wp_create_nonce( 'so-panels-' . $id ),
		'panels_data'     => 'null',
	);
	wp_update_post(
		array(
			'ID'           => $id,
			'post_content' => 'A stale hidden content field',
		)
	);
	$expect( Documents::read( $id ) === $converted, 'An incomplete form does not replace the live Gutenberg content' );
	$_POST = array();
	$state = Documents::read( $id );
	$fail  = static function ( $decision, $post_id, $key ) {
		return $key === 'panels_data' ? false : $decision;
	};
	add_filter( 'update_post_metadata', $fail, 10, 3 );
	try {
		$failed = Documents::write( $id, $first, 'New post body', true );
		$expect( is_wp_error( $failed ) && Documents::read( $id ) === $state, 'Failed metadata write retains the previous document' );
	} finally {
		remove_filter( 'update_post_metadata', $fail, 10 );
	}
	wp_set_current_user( 0 );
	$expect( is_wp_error( Documents::restore( $id ) ) && Documents::read( $id ) === $state, 'Restoring requires edit rights' );
} finally {
	wp_set_current_user( $owner );
	$_POST = $before;
	delete_transient( 'so_panels_message_' . $owner );
	wp_delete_post( $id, true );
	$saved === null ? delete_option( Settings::OPTION ) : update_option( Settings::OPTION, $saved );
}
WP_CLI::success( "$checks revision checks passed." );
