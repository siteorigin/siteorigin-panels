<?php
/** Real registry, screen and asset queues as used by earlier extension callbacks. */
use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Plugin;
use SiteOrigin\Panels\Settings;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a disposable WordPress site and a local administrator.' );
}
$checks      = 0;
$expect      = static function ( $condition, $name ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( $name );
	}
	++$checks;
};
$theme       = static function () {
	return 'twentysixteen';
};
$options     = static function () {
	return array(
		'add-widget-class' => true,
		'display-teaser'   => true,
		'use-classic'      => true,
		'post-types'       => array( 'page' ),
	);
};
$settings    = Settings::single();
$blocks      = SiteOrigin_Panels_Compat_Layout_Block::single();
$screen      = get_current_screen();
$old_styles  = $GLOBALS['wp_styles'] ?? null;
$old_scripts = $GLOBALS['wp_scripts'] ?? null;
$page        = $GLOBALS['pagenow'] ?? null;
$type        = $GLOBALS['typenow'] ?? null;
$enabled     = array();
$hide        = static function ( $value ) use ( &$enabled ) {
	$enabled[ current_filter() ] = func_get_args();
	return false;
};
$controls    = array( 'so_panels_show_add_new_dropdown_for_type', 'so_panels_show_classic_admin_notice', 'siteorigin_premium_upgrade_teaser' );
try {
	add_filter( 'pre_option_stylesheet', $theme );
	$expect( ! apply_filters( 'siteorigin_panels_default_add_widget_class', true ), 'Twenty Sixteen inherited a second widget border.' );
	add_filter( 'pre_option_' . Settings::OPTION, $options );
	$settings->clear_cache();
	$expect( $settings->get( 'add-widget-class' ) === true, 'Theme default took priority over a saved setting.' );
	$admin = Admin::single();
	foreach ( $controls as $hook ) {
		add_filter( $hook, $hide, 99, 2 );
	}
	set_current_screen( 'edit-page' );
	$admin->add_panels_add_new_button();
	$expect( ( $enabled[ $controls[0] ] ?? null ) === array( true, 'page' ), 'An extension can hide the second Add New choice for a specific post type.' );
	$expect( ! wp_script_is( 'so-panels-post-list' ), 'Hiding the Add New option should skip its assets.' );
	set_current_screen( 'page' );
	get_current_screen()->is_block_editor( false );
	$GLOBALS['pagenow'] = 'post-new.php';
	$GLOBALS['typenow'] = 'page';
	ob_start();
	try {
		$admin->admin_notices();
		$expect( isset( $enabled[ $controls[1] ] ) && false === strpos( ob_get_contents(), 'data-so-classic-notice' ), 'Respect an extension hiding the Classic notice.' );
	} finally {
		ob_end_clean();
	}
	$expect( ! Plugin::display_premium_teaser(), 'The Premium promotion can be hidden by an extension.' );
	$expect( isset( $enabled[ $controls[2] ] ) !== defined( 'SITEORIGIN_PREMIUM_VERSION' ), 'Offer the promotion filter only when Premium is absent.' );
	$GLOBALS['pagenow'] = $page;
	$GLOBALS['typenow'] = $type;
	foreach ( $controls as $hook ) {
		remove_filter( $hook, $hide, 99 );
	}
	remove_filter( 'pre_option_' . Settings::OPTION, $options );
	remove_filter( 'pre_option_stylesheet', $theme );
	$settings->clear_cache();
	$expect( ! $settings->add_widget_class( false ), 'False default was ignored.' );

	$registered = WP_Block_Type_Registry::get_instance()->get_registered( Editor::BLOCK );
	$expect( $registered && is_callable( $registered->render_callback ), 'Layout block not registered.' );
	$expect( $registered === $blocks->register_layout_block(), 'Repeat registration replaced a live block definition.' );
	$expect( 10 === has_action( 'init', array( $blocks, 'register_layout_block' ) ), 'Missing layout registration hook.' );
	$expect( 10 === has_action( 'enqueue_block_editor_assets', array( $blocks, 'enqueue_layout_block_editor_assets' ) ), 'Missing assets callback.' );

	set_current_screen( 'dashboard' );
	// Vantage also registers a callback at priority 10 and legitimately returns #main.
	$expect( 10 === has_filter( 'siteorigin_panels_full_width_container', array( $blocks, 'override_container' ) ), 'Missing block editor width callback.' );
	$expect( '.shell' === $blocks->override_container( '.shell' ), 'A non-editor screen lost its theme container.' );
	if ( function_exists( 'vantage_panels_add_full_width_container' ) ) {
		$expect( '#main' === apply_filters( 'siteorigin_panels_full_width_container', '.shell' ), 'Vantage theme container was ignored.' );
	}
	foreach ( array( 'post', 'page', 'wp_block' ) as $type ) {
		$expect( 10 === has_filter( 'rest_pre_insert_' . $type, array( $blocks, 'server_side_validation' ) ), 'Layout write callback missing for ' . $type );
	}
	$widget = array( 'style' => array( 'tablet_margin' => '12px' ) );
	$expect( '12px' === apply_filters( 'filter_widget_tablet_margin', false, $widget, 0, array(), 7 ), 'The original tablet filter did not receive the widget.' );
	$expect( '12px' === apply_filters( 'siteorigin_panels_css_tablet_mobile_margin', false, $widget, 0, array(), 7 ), 'Tablet rendering lost the saved margin.' );
	$settings->add_help_tab();
	$expect( ! get_current_screen()->get_help_tab( 'panels-help-tab' ), 'Settings help appeared outside the plugin.' );
	$settings->admin_scripts( 'index.php' );
	$blocks->enqueue_layout_block_editor_assets();
	$expect( ! wp_script_is( 'so-panels-preferences' ) && ! wp_style_is( 'so-panels-preferences' ) && ! wp_script_is( Editor::SCRIPT ), 'Unrelated admin view enqueued settings or editor assets.' );

	set_current_screen( 'settings_page_siteorigin_panels' );
	$settings->add_help_tab();
	$tab = get_current_screen()->get_help_tab( 'panels-help-tab' );
	$expect( ! empty( $tab['content'] ) && ! empty( $tab['title'] ), 'Page Builder settings help missing.' );
	$settings->admin_scripts( 'settings_page_siteorigin_panels' );
	$expect( wp_script_is( 'so-panels-preferences' ) && wp_style_is( 'so-panels-preferences' ), 'Missing settings controls.' );

	set_current_screen( 'page' );
	get_current_screen()->is_block_editor( true );
	$expect( 0 === has_action( 'enqueue_block_editor_assets', array( Editor::class, 'blockAttributes' ) ), 'The block schema must be available at registration time.' );
	Editor::blockAttributes();
	Editor::blockAttributes();
	$hook = 'siteorigin-block-attributes-v1';
	$expect( array( 'wp-hooks' ) === wp_scripts()->registered[ $hook ]->deps, 'The block schema depends on wp-blocks or on a later bundle.' );
	$expect( 1 === count( array_keys( wp_scripts()->registered['wp-blocks']->deps, $hook, true ) ), 'Expected one shared schema for the editor.' );
	$expect( '.editor-styles-wrapper' === $blocks->override_container( '.shell' ), 'The block editor must size stretched rows against the canvas.' );
	$has_palette = wp_script_is( 'wp-commands', 'registered' );
	$expect( ! in_array( 'wp-commands', wp_scripts()->registered[ Editor::SCRIPT ]->deps, true ), 'The generic editor registration requested the block command palette.' );
	$blocks->enqueue_layout_block_editor_assets();
	$expect( wp_script_is( Editor::SCRIPT ) && wp_style_is( Editor::SCRIPT ), 'Editor controls missing in a block context.' );
	$before = wp_scripts()->get_data( Editor::SCRIPT, 'before' );
	$blocks->enqueue_layout_block_editor_assets();
	$palette = array_keys( wp_scripts()->registered[ Editor::SCRIPT ]->deps, 'wp-commands', true );
	$expect( count( $palette ) === ( $has_palette ? 1 : 0 ), 'Block editor commands must load exactly once where WordPress provides the command palette.' );
	$expect( $before && $before === wp_scripts()->get_data( Editor::SCRIPT, 'before' ), 'Repeated editor action replaced the shared configuration.' );
	WP_CLI::success( "$checks admin screen checks passed." );
} finally {
	foreach ( $controls as $hook ) {
		remove_filter( $hook, $hide, 99 );
	}
	$GLOBALS['pagenow'] = $page;
	$GLOBALS['typenow'] = $type;
	remove_filter( 'pre_option_' . Settings::OPTION, $options );
	remove_filter( 'pre_option_stylesheet', $theme );
	$settings->clear_cache();
	$GLOBALS['current_screen'] = $screen;
	$GLOBALS['wp_styles']      = $old_styles;
	$GLOBALS['wp_scripts']     = $old_scripts;
}
