<?php
/** Run with wp eval-file tests/preferences.php --user=<administrator> on a disposable test site. */
use SiteOrigin\Panels\Settings;
use SiteOrigin\Panels\Preferences;
use SiteOrigin\Panels\Editor;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Run on a disposable site as an administrator.' );
}

$checks   = 0;
$expect   = static function ( $ok, $name ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $name );
	}
	++$checks;
};
$settings = Settings::single();
$save     = get_option( Settings::OPTION, null );
$first    = get_option( 'siteorigin_panels_initial_version', null );
$legacy   = 'siteorigin_panels_is_using_bundled';
$bundled  = get_option( $legacy, null );
$theme    = get_theme_support( 'siteorigin-panels' );
$owner    = get_current_user_id();
$globals  = array( $_POST, $_GET, $GLOBALS['pagenow'] );
try {
	delete_option( Settings::OPTION );
	add_theme_support( 'siteorigin-panels' );
	delete_option( $legacy );
	$settings->clear_cache();
	$expect( is_array( $settings->get() ), 'Boolean theme support' );
	$expect( $settings->get( 'bundled-widgets' ) === false, 'Do not enable old widgets on a fresh site.' );
	add_option( $legacy, '1', '', false );
	$expect( $settings->get( 'bundled-widgets' ) === true, 'Newly recorded legacy widget use must invalidate cached defaults.' );
	if ( function_exists( 'wp_prime_option_caches' ) && ! wp_installing() && ! wp_suspend_cache_addition() ) {
		wp_cache_delete( $legacy, 'options' );
		Settings::prime();
		$queries = $GLOBALS['wpdb']->num_queries;
		$expect( get_option( $legacy ) === '1' && $GLOBALS['wpdb']->num_queries === $queries, 'Read the legacy widget preference with the other settings.' );
	}
	update_option( $legacy, '0' );
	$expect( $settings->get( 'bundled-widgets' ) === false, 'A changed legacy widget preference took effect too late.' );
	update_option( $legacy, '1' );
	$expect( $settings->get( 'bundled-widgets' ) === true, 'The enabled legacy preference did not apply.' );
	delete_option( $legacy );
	$expect( $settings->get( 'bundled-widgets' ) === false, 'Deleted legacy preferences must stop affecting the same request.' );
	add_theme_support( 'siteorigin-panels', null );
	$settings->clear_cache();
	$expect( $settings->get( 'margin-bottom' ) === 30, 'Theme support with a null argument' );
	$expect(
		has_filter( 'siteorigin_panels_settings_defaults', array( $settings, 'settings_defaults' ) ) === 10 &&
		has_filter( 'siteorigin_panels_settings_fields', array( $settings, 'settings_fields' ) ) === 10,
		'Extensions can remove both settings callbacks at their original priorities.'
	);
	add_theme_support( 'siteorigin-panels', 'margin-bottom=18&theme-name=Evening+walk' );
	$settings->clear_cache();
	$expect( $settings->get( 'margin-bottom' ) === '18' && $settings->get( 'theme-name' ) === 'Evening walk', 'WordPress query-string theme settings' );
	add_theme_support( 'siteorigin-panels', (object) array( 'margin-bottom' => 15 ) );
	$settings->clear_cache();
	$expect( $settings->get( 'margin-bottom' ) === 15, 'WordPress object theme settings' );
	$nested = static function ( $values ) {
		$values['extension-default'] = siteorigin_panels_setting( 'margin-bottom' );
		return $values;
	};
	$select = static function ( $values ) {
		unset( $values['display-teaser'] );
		return $values;
	};
	add_filter( 'siteorigin_panels_settings_defaults', $nested, 90 );
	add_filter( 'siteorigin_panels_settings', $select, 100 );
	try {
		$settings->clear_cache();
		$expect( $settings->get( 'extension-default' ) === 30 && $settings->get( 'margin-bottom' ) === 15, 'Recursive access to defaults changed precedence.' );
		$expect( ! array_key_exists( 'display-teaser', $settings->get() ), 'A setting removed by the final filter was reintroduced.' );
	} finally {
		remove_filter( 'siteorigin_panels_settings_defaults', $nested, 90 );
		remove_filter( 'siteorigin_panels_settings', $select, 100 );
	}
	add_theme_support( 'siteorigin-panels', array( 'margin-bottom' => 42 ) );
	$settings->clear_cache();
	$expect( $settings->get( 'margin-bottom' ) === 42, 'Theme defaults' );
	$settings->set( 'margin-bottom', 24 );
	$expect( $settings->get( 'margin-bottom' ) === 24 && get_option( Settings::OPTION )['margin-bottom'] === 24, 'Saved user preference' );
	$expect( $settings->get( 'mobile-cell-margin' ) === 24, 'Existing mobile gap' );
	update_option( 'siteorigin_panels_initial_version', '2.39.0' );
	update_option(
		Settings::OPTION,
		array(
			'parallax-delay' => 0.5,
			'extension-data' => array( 42 ),
		)
	);
	$expect( $settings->get( 'parallax-type' ) === 'legacy', 'Previous parallax mode' );
	$expect( $settings->get( 'use-classic' ) === true, 'Classic upgrade preference' );
	// Reading related options together must still honor per-site option filters.
	$fresh  = static function () {
		return '3.0.0';
	};
	$choice = 'legacy';
	$pick   = static function () use ( &$choice ) {
		return $choice;
	};
	add_filter( 'pre_option_siteorigin_panels_initial_version', $fresh, 200 );
	add_filter( 'pre_option_siteorigin_css_mode', $pick, 200 );
	try {
		$settings->clear_cache();
		$expect( $settings->get( 'use-classic' ) === false && siteorigin_panels_css_mode() === 'legacy', 'A site can override its initial version and stylesheet separately.' );
		$choice = 'modern';
		$expect( siteorigin_panels_css_mode() === 'modern', 'A different preview choice should take effect without clearing the settings.' );
	} finally {
		remove_filter( 'pre_option_siteorigin_panels_initial_version', $fresh, 200 );
		remove_filter( 'pre_option_siteorigin_css_mode', $pick, 200 );
		$settings->clear_cache();
	}
	$expect( $settings->get( 'use-classic' ) === true, 'Removing an option filter must restore the saved preference.' );
	$groups = apply_filters( 'siteorigin_panels_settings_fields', array() );
	$clean  = Preferences::clean(
		array(
			'post-types'                => array(
				'page'    => '1',
				'post'    => '0',
				'unknown' => '1',
			),
			'layout-block-default-mode' => 'anything',
			'copy-content'              => '0',
			'mobile-width'              => '180',
			'parallax-delay'            => '0.25',
			'unregistered'              => 'ignore',
		),
		$groups,
		array(
			'layout-block-default-mode' => 'edit',
			'extension-data'            => array( 42 ),
		)
	);
	$expect( $clean['post-types'] === array( 'page' ), 'Registered post types only' );
	$expect( $clean['layout-block-default-mode'] === 'edit' && ! isset( $clean['unregistered'] ), 'Only recognized choices' );
	$expect( $clean['copy-content'] === false && $clean['parallax-delay'] === 0.25 && $clean['mobile-width'] === 320, 'Typed settings' );
	$expect( $clean['extension-data'] === array( 42 ), 'Stored extension settings survive' );
	$_POST = array( 'panels_setting' => array( 'mobile-width' => '905' ) );
	$settings->save_settings();
	$expect( $settings->get( 'mobile-width' ) !== 905, 'Nonce required' );
	$_POST['_wpnonce'] = wp_create_nonce( 'panels-settings' );
	$settings->save_settings();
	$expect( $settings->get( 'mobile-width' ) === 905, 'Administrator update' );
	wp_set_current_user( 0 );
	$_POST = array(
		'_wpnonce'       => wp_create_nonce( 'panels-settings' ),
		'panels_setting' => array( 'mobile-width' => '810' ),
	);
	$settings->save_settings();
	$expect( $settings->get( 'mobile-width' ) === 905, 'Anonymous change declined' );
	wp_set_current_user( $owner );
	$settings->set( 'use-classic', false );
	$post               = new WP_Post(
		(object) array(
			'ID'           => 0,
			'post_type'    => 'page',
			'post_content' => '',
		)
	);
	$GLOBALS['pagenow'] = 'post-new.php';
	$_GET               = array();
	$expect( Editor::choose( true, $post ), 'Gutenberg for new posts' );
	$settings->set( 'use-classic', true );
	$expect( ! Editor::choose( true, $post ), 'Honor the stored classic preference' );
	$_GET['block-editor'] = '1';
	$expect( Editor::choose( true, $post ), 'Explicit choice of editor' );
} finally {
	wp_set_current_user( $owner );
	list($_POST, $_GET, $GLOBALS['pagenow']) = $globals;
	foreach ( array(
		Settings::OPTION                    => $save,
		'siteorigin_panels_initial_version' => $first,
		$legacy                             => $bundled,
	) as $name => $value ) {
		$value === null ? delete_option( $name ) : update_option( $name, $value );
	}
	remove_theme_support( 'siteorigin-panels' );
	if ( $theme ) {
		add_theme_support( 'siteorigin-panels', $theme === true ? array() : $theme[0] );
	}
	$settings->clear_cache();
}
WP_CLI::success( "$checks preference checks passed." );
