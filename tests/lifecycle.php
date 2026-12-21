<?php
/** Exercise fresh installs, upgrades, nested version listeners and cache invalidation. */
use SiteOrigin\Panels\CssMode;
use SiteOrigin\Panels\CssPreview;
use SiteOrigin\Panels\Plugin;
use SiteOrigin\Panels\Settings;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use an administrator on a disposable site.' );
}
$checks  = 0;
$expect  = static function ( $ok, $description ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $description );
	}
	++$checks;
};
$plugin  = Plugin::single();
$initial = 'siteorigin_panels_initial_version';
$active  = 'siteorigin_panels_active_version';
$form    = $_POST;
$opts    = array();
foreach ( array( $initial, $active, Settings::OPTION, CssMode::MARKER, CssMode::OPTION, 'siteorigin_panels_display', 'siteorigin_panels_post_types' ) as $key ) {
	$opts[ $key ] = get_option( $key, null );
}
$observed = array();
$listener = static function ( $old, $next ) use ( $plugin, $active, &$observed ) {
	$observed[] = array( $old, $next, get_option( $active ) );
	$plugin->version_check();
};
$ref      = static function () {
	return 'agency & team';
};
$keys     = array( 'siteorigin_panels_widgets', 'siteorigin_panels_widget_dialog_tabs' );
$cache    = array();
$page     = 'siteorigin_panels_layouts_directory_siteorigin_page_2';
foreach ( array_merge( $keys, array( $page ) ) as $key ) {
	$cache[ $key ] = get_transient( $key );
}
try {
	foreach ( $opts as $key => $value ) {
		delete_option( $key );
	}
	if ( function_exists( 'wp_prime_option_caches' ) ) {
		$history = array(
			$initial         => '2.39.0',
			$active          => SITEORIGIN_PANELS_VERSION,
			CssMode::MARKER  => '1',
			Settings::OPTION => array( 'mobile-width' => 790 ),
		);
		foreach ( $history as $key => $value ) {
			add_option( $key, $value, '', false );
			wp_cache_delete( $key, 'options' );
		}
		$callback = array( Settings::class, 'prime' );
		$priority = has_action( 'plugins_loaded', $callback );
		$expect( $priority !== false && $priority < -100, 'Style history must be ready before the companion plugins select a mode.' );
		$before = get_num_queries();
		call_user_func( $callback );
		foreach ( $history as $key => $value ) {
			$expect( get_option( $key ) === $value, 'The option changed during cache priming.' );
		}
		$expect( get_num_queries() - $before <= 1, 'The first mode check and the layout settings should share a read.' );
		$expect( get_option( CssMode::OPTION ) === false && siteorigin_panels_css_mode() === 'legacy', 'Priming selected an explicit mode on an upgraded site.' );
		add_option( CssMode::OPTION, 'modern', '', false );
		$expect( siteorigin_panels_css_mode() === 'modern', 'A setting changed after the initial read stayed stale.' );
		foreach ( array_keys( $history + array( CssMode::OPTION => null ) ) as $key ) {
			delete_option( $key );
		}
	}
	// A network-activated plugin can first load on a new site through plugins_loaded.
	$settings = Settings::single();
	$plugin->version_check();
	$settings->set( 'mobile-width', 835 );
	$expect( ! siteorigin_panels_setting( 'use-classic' ) && get_option( $initial ) === SITEORIGIN_PANELS_VERSION, 'An unrelated first edit must not switch a new site to Classic.' );
	delete_option( $initial );
	delete_option( $active );
	delete_option( Settings::OPTION );

	// Settings from before the combined option can survive without a version.
	$legacy = array(
		'margin-bottom'  => 47,
		'parallax-delay' => 230,
		'post-types'     => array( 'post' ),
		'partner'        => array( 'nested' => 'Côte & 岸' ),
	);
	$types  = array( 'page', 'early_type' );
	update_option( 'siteorigin_panels_display', $legacy );
	$expect( $settings->get( 'margin-bottom' ) === 47, 'Read an old display option without saving it.' );
	update_option( 'siteorigin_panels_post_types', $types );
	$expect( in_array( 'early_type', $settings->get( 'post-types' ), true ), 'An updated legacy post type list invalidates the settings cache.' );
	Plugin::activate();
	$plugin->version_check();
	Plugin::activate();
	$expected = array_replace( $legacy, array( 'post-types' => $types ) );
	$defaults = $settings->settings_defaults( array() );
	$expect( Settings::stored() === $expected && get_option( Settings::OPTION, null ) === null, 'Activation and reads must leave the old settings untouched.' );
	$expect( $defaults['use-classic'] && ! $defaults['live-editor-quick-link-close-after'] && siteorigin_panels_css_mode() === 'legacy', 'Keep the earlier defaults through repeated activation.' );
	$expect( $defaults['mobile-cell-margin'] === 47 && $defaults['parallax-type'] === 'legacy', 'Older mobile spacing and parallax settings follow the display option.' );
	$settings->set( 'tablet-width', 1080 );
	$expect( get_option( Settings::OPTION ) === $expected + array( 'tablet-width' => 1080 ), 'Changing one setting must carry all user and extension data forward.' );
	delete_option( Settings::OPTION );
	$_POST = array(
		'panels_setting' => array( 'mobile-width' => '909' ),
		'_wpnonce'       => wp_create_nonce( 'panels-settings' ),
	);
	$settings->save_settings();
	$_POST = $form;
	$expect( get_option( Settings::OPTION ) === $expected + array( 'mobile-width' => 909 ), 'The first dashboard save must keep old preferences, without writing theme defaults.' );
	$expect( get_option( 'siteorigin_panels_display' ) === $legacy && get_option( 'siteorigin_panels_post_types' ) === $types, 'Keep both original options for older code.' );
	update_option( Settings::OPTION, array() );
	$expect( Settings::stored() === array() && $settings->settings_defaults( array() )['use-classic'], 'An empty combined option overrides obsolete preferences and still identifies an upgrade.' );
	foreach ( $opts as $key => $value ) {
		delete_option( $key );
	}
	Plugin::activate();
	$expect( get_option( $initial ) === SITEORIGIN_PANELS_VERSION, 'Record the first activation.' );
	$expect( siteorigin_panels_css_mode() === 'modern' && get_option( CssMode::OPTION ) === false, 'New sites start on Modern without recording an explicit choice.' );
	$expect( ! siteorigin_panels_setting( 'use-classic' ), 'Default to the block editor for a new site.' );
	delete_option( $initial );
	update_option( $active, '2.39.0' );
	$existing = array(
		'post-types' => array( 'page' ),
		'extension'  => 'Unchanged',
	);
	update_option( Settings::OPTION, $existing );
	set_transient( $page, 'old', MINUTE_IN_SECONDS );
	add_action( 'siteorigin_panels_version_changed', $listener, 90, 2 );
	$plugin->version_check();
	$plugin->version_check();
	$expect( siteorigin_panels_css_mode() === 'legacy' && get_option( CssMode::OPTION ) === false, 'An upgrade retains Classic without changing settings.' );
	$expect( ! siteorigin_panels_is_css_preview() && CssPreview::url( 'modern', 'https://example.invalid/a' ) === '', 'Style previews stay on this site.' );
	CssMode::save( 'modern' );
	$plugin->version_check();
	Plugin::activate();
	foreach ( array( null, 'INVALID', array( 'legacy' ), true ) as $invalid ) {
		CssMode::save( $invalid );
	}
	$expect( get_option( CssMode::OPTION ) === 'modern' && siteorigin_panels_css_mode() === 'modern', 'Reactivation and unrelated settings leave an explicit choice intact.' );
	foreach ( array( 'siteorigin_widgets_css_mode', 'siteorigin_premium_css_mode' ) as $mode ) {
		if ( function_exists( $mode ) ) {
			$expect( $mode() === 'modern', 'Active plugins agree when an administrator chooses Modern.' );
		}
	}
	CssMode::save( 'auto' );
	$expect( siteorigin_panels_css_mode() === 'legacy' && get_option( CssMode::OPTION ) === false, 'Automatic uses the original upgrade history.' );
	delete_option( CssMode::MARKER );
	delete_option( $active );
	delete_option( $initial );
	CssMode::discover();
	$expect( siteorigin_panels_css_mode() === 'legacy', 'Detect upgrades with only old settings.' );
	update_option( $initial, '2.39.0' );
	update_option( $active, SITEORIGIN_PANELS_VERSION );
	$expect( $observed === array( array( '2.39.0', SITEORIGIN_PANELS_VERSION, '2.39.0' ) ), 'Version observers run once with the old value still available.' );
	$expect( get_option( $active ) === SITEORIGIN_PANELS_VERSION && get_option( $initial ) === '2.39.0', 'Update active release without replacing original activation history.' );
	$expect( get_option( Settings::OPTION ) === $existing && ! get_transient( $page ), 'Expire only the previous directory cache.' );
	Plugin::activate();
	$expect( siteorigin_panels_setting( 'use-classic' ) && get_option( $initial ) === '2.39.0', 'Keep the earlier editor preference after reactivation.' );
	foreach ( array( 'activated_plugin', 'deactivated_plugin', 'after_switch_theme', 'siteorigin_panels_save_settings' ) as $event ) {
		$callback = in_array( $event, array( 'activated_plugin', 'deactivated_plugin' ), true ) ? $event : 'clear_widget_cache';
		$expect( has_action( $event, array( $plugin, $callback ) ) !== false, 'Register ' . $event );
		foreach ( $keys as $key ) {
			set_transient( $key, 'stale', MINUTE_IN_SECONDS );
		}
		$plugin->$callback( 'example/example.php' );
		foreach ( $keys as $key ) {
			$expect( get_transient( $key ) === false, 'Release cache expired after ' . $event );
		}
	}
	$expect( ! get_transient( 'so_panels_welcome_' . get_current_user_id() ), 'No activation welcome for bulk or CLI operations.' );
	add_filter( 'siteorigin_premium_affiliate_id', $ref );
	parse_str( wp_parse_url( Plugin::premium_url( 'Menu layout' ), PHP_URL_QUERY ), $args );
	$expect(
		$args === array(
			'featured_plugin' => 'siteorigin-panels',
			'featured_addon'  => 'Menu layout',
			'ref'             => 'agency & team',
		),
		'Premium links retain encoded extension values.'
	);
	add_filter( 'siteorigin_premium_upgrade_teaser', '__return_false', 100 );
	$expect( ! Plugin::display_premium_teaser(), 'Respect filters hiding upgrade prompts.' );
} finally {
	$_POST = $form;
	remove_filter( 'siteorigin_premium_affiliate_id', $ref );
	remove_filter( 'siteorigin_premium_upgrade_teaser', '__return_false', 100 );
	remove_action( 'siteorigin_panels_version_changed', $listener, 90 );
	foreach ( $opts as $key => $value ) {
		if ( $value === null ) {
			delete_option( $key );
		} else {
			update_option( $key, $value );
		}
	}
	foreach ( $cache as $key => $value ) {
		if ( $value === false ) {
			delete_transient( $key );
		} else {
			set_transient( $key, $value, MINUTE_IN_SECONDS );
		}
	}
	Settings::single()->clear_cache();
}
WP_CLI::success( "$checks lifecycle checks passed." );
