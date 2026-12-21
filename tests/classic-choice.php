<?php
/** Exercise original post-type filters alongside core's newer per-post editor choice. */
use SiteOrigin\Panels\Settings;
use SiteOrigin\Panels\Html;
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Requires a disposable WordPress site and administrator.' );
}
$checks     = 0;
$expect     = static function ( $condition, $why ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( $why );
	}
	++$checks;
};
$controller = SiteOrigin_Panels_Admin::single();
$before     = array( $_GET, $_POST, $GLOBALS['pagenow'], $GLOBALS['typenow'] ?? null, $GLOBALS['post'] ?? null, get_current_screen() );
$classic    = true;
$settings   = static function ( $values ) use ( &$classic ) {
	return array_merge(
		$values,
		array(
			'post-types'                         => array( 'page' ),
			'use-classic'                        => $classic,
			'live-editor-quick-link-close-after' => true,
		)
	);
};
$dismissed  = static function ( $value, $id, $key ) {
	return $key === 'so_panels_hide_post_notice' ? '1' : $value;
};
$active     = static function ( $value, $id, $key ) {
	return $key === 'so_panels_hide_post_notice' ? '0' : $value;
};
$saved      = 0;
$draft      = 0;
try {
	add_filter( 'siteorigin_panels_settings', $settings, 99 );
	Settings::single()->clear_cache();
	$_GET               = array();
	$_POST              = array();
	$GLOBALS['pagenow'] = 'post-new.php';
	$GLOBALS['typenow'] = 'page';
	set_current_screen( 'page' );
	get_current_screen()->is_block_editor( false );
	$expect( ! apply_filters( 'use_block_editor_for_post_type', true, 'page' ), 'New page opened in the wrong editor.' );
	$expect( ! apply_filters( 'gutenberg_can_edit_post_type', true, 'page' ), 'Gutenberg preference ignored.' );
	$expect( $controller->show_classic_editor_for_panels( true, 'post' ), 'Unconfigured types lost Gutenberg.' );
	$controller->add_help_tab( 'post.php' );
	$tab = get_current_screen()->get_help_tab( 'panels-help-tab' );
	$expect( is_callable( $tab['callback'] ) && strpos( Html::capture( $tab['callback'] ), 'https://siteorigin.com/' ) !== false, 'Help tab not accessible.' );
	add_filter( 'get_user_metadata', $active, 10, 3 );
	$notice = Html::capture( array( $controller, 'admin_notices' ) );
	$expect( strpos( $notice, 'data-so-classic-notice' ) !== false && strpos( $notice, 'block-editor=1' ) !== false, 'Alternative editor link missing.' );
	remove_filter( 'get_user_metadata', $active );
	add_filter( 'get_user_metadata', $dismissed, 9, 3 );
	$expect( false === apply_filters( 'so_panels_show_classic_admin_notice', true ), 'Previously dismissed notice reappeared.' );
	remove_filter( 'get_user_metadata', $dismissed, 9 );
	$_GET['block-editor'] = '1';
	$expect( apply_filters( 'use_block_editor_for_post_type', true, 'page' ), 'Explicit request to use Gutenberg ignored.' );
	$expect( ! $controller->show_classic_editor_for_panels( false, 'page' ), 'An earlier block editor exclusion was overridden.' );
	$expect( false === strpos( Html::capture( array( $controller, 'admin_notices' ) ), 'data-so-classic-notice' ), 'Block editor displayed classic notice.' );
	$_GET    = array();
	$classic = false;
	Settings::single()->clear_cache();
	$expect( $controller->show_classic_editor_for_panels( true, 'page' ), 'Block-first preference ignored.' );
	$_GET['siteorigin-page-builder'] = '1';
	$expect( ! $controller->show_classic_editor_for_panels( true, 'page' ), 'Explicit classic request ignored.' );
	$_GET               = array();
	$GLOBALS['pagenow'] = 'edit.php';
	$expect( $controller->show_classic_editor_for_panels( true, 'page' ), 'Editor list lost Gutenberg.' );
	$GLOBALS['pagenow'] = 'post.php';
	$doc                = array(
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
					'id'    => 0,
				),
				'text'        => 'Return to the published page.',
			),
		),
	);
	$saved              = wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_status' => 'publish',
			'post_title'  => 'Live return',
		)
	);
	$draft              = wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_status' => 'draft',
			'post_title'  => 'Another draft',
		)
	);
	$expect( $saved && $draft, 'Could not create test pages.' );
	update_post_meta( $saved, 'panels_data', $doc );
	$GLOBALS['post'] = get_post( $saved );
	$_GET['post']    = (string) $draft;
	$expect( $controller->show_classic_editor_for_panels( true, 'page' ), 'Unrelated global post changed chosen editor.' );
	$_GET['post'] = (string) $saved;
	$expect( ! $controller->show_classic_editor_for_panels( true, 'page' ), 'Classic page lost its editor.' );
	$_POST = array(
		'_sopanels_nonce' => wp_create_nonce( 'so-panels-' . $saved ),
		'panels_data'     => wp_slash( wp_json_encode( $doc ) ),
		'so_live_editor'  => '1',
	);
	$controller->save_post( $saved );
	$callback = array( $controller, 'live_editor_redirect_after' );
	$expect( 10 === has_filter( 'redirect_post_location', $callback ), 'Live Editor return not scheduled.' );
	$expect( 'ignore' === $controller->live_editor_redirect_after( 'ignore', $draft ), 'Unrelated save was redirected.' );
	$expect( get_permalink( $saved ) === $controller->live_editor_redirect_after( 'stay', $saved ), 'Saved page did not redirect to its permalink.' );
	$expect( false === has_filter( 'redirect_post_location', $callback ), 'Return hook left behind after save.' );
	$expect( get_preview_post_link( $draft ) === $controller->live_editor_redirect_after( 'stay', $draft ), 'Draft did not redirect to a preview.' );
	$_POST = array();
	wp_update_post(
		array(
			'ID'           => $saved,
			'post_content' => '<!-- wp:paragraph --><p>Active page</p><!-- /wp:paragraph -->',
		)
	);
	$GLOBALS['post'] = get_post( $saved );
	$expect( $controller->show_classic_editor_for_panels( true, 'page' ), 'Block document was put back in the classic editor.' );
	WP_CLI::success( "$checks editor selection checks passed." );
} finally {
	remove_filter( 'get_user_metadata', $active );
	remove_filter( 'get_user_metadata', $dismissed, 9 );
	remove_filter( 'siteorigin_panels_settings', $settings, 99 );
	Settings::single()->clear_cache();
	list( $_GET, $_POST, $GLOBALS['pagenow'], $GLOBALS['typenow'], $GLOBALS['post'], $GLOBALS['current_screen'] ) = $before;
	foreach ( array( $saved, $draft ) as $id ) {
		if ( $id ) {
			wp_delete_post( $id, true );
		}
	}
}
