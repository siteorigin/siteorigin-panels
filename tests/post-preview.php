<?php
/** Use WordPress's preview form and native autosave revisions, including two distinct authors. */
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\Plugin;
use SiteOrigin\Panels\PostPreview;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'This test requires a local site and an administrator.' );
}
require_once ABSPATH . 'wp-admin/includes/post.php';
$checks     = 0;
$expect     = static function ( $condition, $details ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( $details );
	}
	++$checks;
};
$owner      = get_current_user_id();
$oldQuery   = $GLOBALS['wp_query'];
$original   = $GLOBALS['post'] ?? null;
$beforeGet  = $_GET;
$beforePost = $_POST;
$copies     = array();
$id         = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_title'   => 'Per-author preview',
		'post_content' => 'Saved copy',
		'post_status'  => 'publish',
	),
	true
);
$expect( ! is_wp_error( $id ), 'Could not create a temporary published page.' );
$second = wp_insert_user(
	array(
		'user_login' => 'preview_' . wp_generate_uuid4(),
		'user_pass'  => wp_generate_password(),
		'role'       => 'editor',
	)
);
$doc    = array(
	'grids'      => array(
		array(
			'cells' => 1,
			'style' => array( 'background' => '#21759b' ),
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
			'text'        => 'North shore',
		),
	),
);
try {
	$expect( ! is_wp_error( $second ), 'Could not create the second preview user.' );
	update_post_meta( $id, 'panels_data', $doc );
	$version                                    = Documents::read( $id );
	$page                                       = get_post( $id );
	$GLOBALS['post']                            = $page;
	$query                                      = new WP_Query();
	$query->is_singular                         = true;
	$query->queried_object                      = $page;
	$query->queried_object_id                   = $id;
	$GLOBALS['wp_query']                        = $query;
	$changed                                    = $doc;
	$changed['widgets'][0]['text']              = 'East shore';
	$changed['grids'][0]['style']['background'] = '#116233';
	$_POST                                      = array(
		'wp-preview'      => 'dopreview',
		'ID'              => $id,
		'post_ID'         => (string) $id,
		'post_type'       => 'page',
		'post_status'     => 'publish',
		'post_author'     => $owner,
		'post_title'      => 'Temporary page title',
		'content'         => 'Native autosave',
		'_sopanels_nonce' => wp_create_nonce( 'so-panels-' . $id ),
		'panels_data'     => wp_slash( wp_json_encode( $changed ) ),
	);
	$preview                                    = post_preview();
	$expect( $preview && strpos( $preview, 'so_layout_preview=' ) !== false, 'The native preview link has no separate layout.' );
	parse_str( wp_parse_url( $preview, PHP_URL_QUERY ), $params );
	$copies[] = 'so_preview_' . $owner . '_' . $id . '_' . $params['so_layout_preview'];
	$_GET     = $params;
	$_POST    = array();
	$expect( PostPreview::layout( $id ) === $doc, 'The public page changed outside a preview request.' );
	$query->is_preview = true;
	$expect( PostPreview::layout( $id ) === $changed, 'The submitting editor lost the new layout.' );
	$expect( strpos( Plugin::single()->generate_post_content( 'Fallback' ), 'East shore' ) !== false, 'Body preview did not use the submitted layout.' );
	Plugin::single()->generate_post_css();
	$expect( strpos( Plugin::renderer()->pending_css(), '#116233' ) !== false, 'Styles and preview body were generated from different layouts.' );
	$authorSave = wp_get_post_autosave( $id, $owner );
	$expect( $authorSave && Plugin::single()->get_post_id() === $authorSave->ID, 'Native revision ID was not available to themes.' );
	wp_set_current_user( $second );
	$expect( PostPreview::layout( $id ) === $doc && Plugin::single()->get_post_id() === $id, 'A coauthor was shown another editor’s private preview.' );
	$other = _wp_put_post_revision( $page, true );
	$expect( $other && ! is_wp_error( $other ), 'Could not create an independent second autosave.' );
	$theirLayout                       = $doc;
	$theirLayout['widgets'][0]['text'] = 'West shore';
	update_metadata( 'post', $other, 'panels_data', $theirLayout );
	$expect( PostPreview::layout( $id ) === $theirLayout, 'A previous-generation autosave was ignored.' );
	update_metadata( 'post', $other, 'panels_data', wp_slash( wp_json_encode( $theirLayout ) ) );
	$expect( PostPreview::layout( $id ) === $theirLayout, 'A JSON autosave was ignored.' );
	wp_set_current_user( 0 );
	$expect( PostPreview::layout( $id ) === $doc, 'Anonymous visitors must see the last saved layout.' );
	wp_set_current_user( $owner );
	$_GET = array();
	$expect( PostPreview::layout( $id ) === $doc && Plugin::single()->get_post_id() === $authorSave->ID, 'A second author displaced the first editor’s own autosave.' );
	$expect( Documents::read( $id ) === $version, 'Preview modified the published document.' );
	WP_CLI::success( "$checks native preview checks passed." );
} finally {
	wp_set_current_user( $owner );
	$_GET                = $beforeGet;
	$_POST               = $beforePost;
	$GLOBALS['wp_query'] = $oldQuery;
	$GLOBALS['post']     = $original;
	foreach ( $copies as $copy ) {
		delete_transient( $copy );
	}
	wp_delete_post( $id, true );
	if ( ! is_wp_error( $second ) ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $second );
	}
}
