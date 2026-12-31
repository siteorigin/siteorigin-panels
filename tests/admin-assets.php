<?php
/** Run on a disposable site to check legacy screen hooks against the real WordPress queues. */
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Settings;
use SiteOrigin\Panels\WidgetControls;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a local administrator on a disposable site.' );
}
$checks        = 0;
$expect        = static function ( $ok, $message ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
$initial       = get_current_screen();
$original_post = $GLOBALS['post'] ?? null;
$screen_page   = 0;
$admin         = SiteOrigin_Panels_Admin::single();
$dashboard     = SiteOrigin_Panels_Admin_Dashboard::single();
$settings      = Settings::single();
$active        = static function () {
	return array(
		'post-types'         => array( 'page' ),
		'use-classic'        => false,
		'admin-widget-count' => true,
	);
};
$shows         = 0;
$dropdown      = static function ( $enabled ) use ( &$shows ) {
	++$shows;
	return $enabled;
};
$script        = array( $admin, 'enqueue_admin_scripts' );
$style         = array( $admin, 'enqueue_admin_styles' );
$cssCalls      = did_action( 'siteorigin_panel_enqueue_admin_styles' );
$jsCalls       = did_action( 'siteorigin_panel_enqueue_admin_scripts' );
$setupCalls    = did_action( 'sidebar_admin_setup' );
$queued        = static function () {
	return in_array( Editor::SCRIPT, wp_scripts()->queue, true );
};
// Core prints its own scripts during these same actions.
$print = static function ( $hook ) {
	ob_start();
	try {
		do_action( $hook );
	} finally {
		ob_end_clean();
	}
};
try {
	add_filter( 'pre_option_' . Settings::OPTION, $active );
	$settings->clear_cache();
	foreach ( array( 'post.php', 'post-new.php', 'widgets.php', 'appearance_page_so_panels_home_page' ) as $name ) {
		$expect( has_action( 'admin_print_scripts-' . $name, $script ) === 10, "Missing script action on $name." );
		$expect( has_action( 'admin_print_styles-' . $name, $style ) === 10, "Missing style action on $name." );
	}
	$expect( has_action( 'admin_print_styles', array( $dashboard, 'enqueue_admin_styles' ) ) === 10, 'Dashboard styles can be detached.' );
	$expect( has_filter( 'display_post_states', array( $admin, 'add_panels_post_state' ) ) === 10, 'Restore the removable post state callback.' );
	$expect( has_filter( 'plugin_action_links_' . plugin_basename( SITEORIGIN_PANELS_BASE_FILE ), array( $admin, 'plugin_action_links' ) ) === 10, 'Restore the settings link callback.' );

	foreach ( array( 'widgets', 'customize', 'dashboard' ) as $base ) {
		set_current_screen( $base );
		WidgetControls::setup();
		$expect( $setupCalls === did_action( 'sidebar_admin_setup' ), 'Page Builder should leave sidebar setup to WordPress on ' . $base );
	}
	$dashboard->enqueue_admin_styles( '' );
	$expect( wp_style_is( 'so-panels-dashboard' ), 'The print action receives an empty suffix on the dashboard.' );
	$admin->enqueue_admin_scripts();
	$admin->enqueue_admin_styles();
	$expect( ! $queued() && ! wp_style_is( Editor::SCRIPT ), 'The dashboard should not load the editor.' );
	set_current_screen( 'post' );
	get_current_screen()->is_block_editor( false );
	Editor::admin( 'post-new.php' );
	$expect( ! $queued() && ! wp_style_is( Editor::SCRIPT ), 'Disabled post types should not load a classic editor.' );
	set_current_screen( 'edit-page' );
	add_filter( 'so_panels_show_add_new_dropdown_for_type', $dropdown );
	$admin->listAssets( 'edit.php' );
	$handle    = 'so-panels-post-list';
	$localized = wp_scripts()->get_data( $handle, 'data' );
	$expect( wp_script_is( $handle ) && wp_style_is( $handle ) && $localized, 'List controls need both the dropdown and column styles.' );
	$print( 'admin_print_scripts-edit.php' );
	$expect( $shows === 1 && wp_scripts()->get_data( $handle, 'data' ) === $localized, 'The print action duplicated the post dropdown.' );
	remove_filter( 'so_panels_show_add_new_dropdown_for_type', $dropdown );

	// On post.php WordPress supplies a real post. Other print callbacks
	// (including All in One SEO) read its ID, author and post type.
	$screen_page = wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_status' => 'draft',
			'post_title'  => 'Editor asset fixture',
		)
	);
	$expect( $screen_page > 0, 'A page is required to exercise the post editor screen.' );
	$GLOBALS['post'] = get_post( $screen_page );
	set_current_screen( 'page' );
	get_current_screen()->is_block_editor( false );
	add_filter( 'siteorigin_panels_is_admin_page', '__return_false' );
	Editor::admin( 'post.php' );
	$print( 'admin_print_styles-post.php' );
	$print( 'admin_print_scripts-post.php' );
	remove_filter( 'siteorigin_panels_is_admin_page', '__return_false' );
	$expect( ! $queued() && ! wp_style_is( Editor::SCRIPT ), 'The extension opt-out must run before either asset.' );
	remove_action( 'admin_print_scripts-post.php', $script );
	Editor::admin( 'post.php' );
	$expect( wp_style_is( Editor::SCRIPT ) && ! $queued(), 'Detaching the old scripts callback should keep the stylesheet.' );
	$expect( did_action( 'siteorigin_panel_enqueue_admin_styles' ) === $cssCalls + 1 && did_action( 'siteorigin_panel_enqueue_admin_scripts' ) === $jsCalls, 'Style-only load ran a script provider.' );
	add_action( 'admin_print_scripts-post.php', $script );
	$print( 'admin_print_scripts-post.php' );
	$expect( $queued(), 'An extension can still trigger the later print phase.' );
	$setupExpected = $setupCalls ?: 1;
	$expect( $setupExpected === did_action( 'sidebar_admin_setup' ), 'Older widget forms need their setup action in the page editor.' );
	WidgetControls::setup();
	$expect( $setupExpected === did_action( 'sidebar_admin_setup' ), 'Do not repeat an earlier widget setup.' );
	$expect( ! in_array( 'wp-commands', wp_scripts()->registered[ Editor::SCRIPT ]->deps, true ), 'Classic editing should not request the Gutenberg command palette.' );
	$before = wp_scripts()->get_data( Editor::SCRIPT, 'before' );
	wp_dequeue_script( Editor::SCRIPT );
	wp_dequeue_style( Editor::SCRIPT );
	Editor::admin( 'post.php' );
	$print( 'admin_print_styles-post.php' );
	$print( 'admin_print_scripts-post.php' );
	$expect( ! $queued() && ! wp_style_is( Editor::SCRIPT ), 'A late callback reversed a conflict manager dequeue.' );
	$expect( $before && $before === wp_scripts()->get_data( Editor::SCRIPT, 'before' ), 'The second phase appended editor data twice.' );
	$expect( did_action( 'siteorigin_panel_enqueue_admin_styles' ) === $cssCalls + 1 && did_action( 'siteorigin_panel_enqueue_admin_scripts' ) === $jsCalls + 1, 'Widget asset callbacks must run once.' );
	WP_CLI::success( "$checks admin asset hook checks passed." );
} finally {
	remove_filter( 'so_panels_show_add_new_dropdown_for_type', $dropdown );
	remove_filter( 'siteorigin_panels_is_admin_page', '__return_false' );
	remove_filter( 'pre_option_' . Settings::OPTION, $active );
	add_action( 'admin_print_scripts-post.php', $script );
	$settings->clear_cache();
	$GLOBALS['current_screen'] = $initial;
	$GLOBALS['post']           = $original_post;
	if ( $screen_page ) {
		wp_delete_post( $screen_page, true );
	}
}
