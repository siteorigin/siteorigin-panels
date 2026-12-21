<?php
/** Run through WP-CLI with --context=admin. Works with any single host or any combination. */
use SiteOrigin\Installer\Products;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! is_admin() || ! current_user_can( 'manage_options' ) ||
	! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) {
	throw new RuntimeException( 'Use a local administrator and --context=admin.' );
}

$checks = 0;
$expect = static function ( $good, $why ) use ( &$checks ) {
	if ( ! $good ) {
		throw new RuntimeException( $why );
	}
	++$checks;
};
$root   = SiteOrigin_Installer::single();
$expect( $root === SiteOrigin_Installer::single(), 'Installer has more than one owner.' );
$expect( 10 === has_action( 'wp_ajax_so_installer_status', array( $root, 'installer_status_ajax' ) ), 'Missing visibility control.' );
$expect( ! has_action( 'wp_ajax_nopriv_so_installer_status' ) && ! has_action( 'wp_ajax_nopriv_siteorigin_installer_manage' ), 'Installer is for the dashboard only.' );
$expect( ! $root->load_status( false ), 'An earlier product disabled the Installer.' );
$owner = get_current_user_id();
$ref   = static function () {
	return 'partner-37';
};
add_filter( 'pre_option_siteorigin_premium_affiliate_id', $ref );
try {
	$expect( apply_filters( 'siteorigin_premium_affiliate_id', '' ) === 'partner-37', 'Original referral option unavailable.' );
	wp_set_current_user( 0 );
	$expect( ! SiteOrigin_Installer::user_has_permission(), 'Installer available outside an administrator session.' );
} finally {
	wp_set_current_user( $owner );
	remove_filter( 'pre_option_siteorigin_premium_affiliate_id', $ref );
}
if ( ! SiteOrigin_Installer::user_has_permission() || ! apply_filters( 'siteorigin_add_installer', true ) ) {
	$expect( ! has_action( 'wp_ajax_siteorigin_installer_manage' ), 'Product manager active on a restricted installation.' );
	WP_CLI::success( "$checks checks passed with the installer disabled." );
	return;
}
$screen = SiteOrigin_Installer_Admin::single();
$root->setup();
$expect( $screen === SiteOrigin_Installer_Admin::single(), 'Duplicate dashboard owner.' );
$expect( 11 === has_action( 'admin_menu', array( $screen, 'admin_menu' ) ), 'Unexpected Installer menu priority.' );
$expect( 10 === has_action( 'wp_ajax_siteorigin_installer_manage', array( $screen, 'manage_product' ) ), 'Legacy dashboard action missing.' );
$addons = static function ( $items ) {
	$items['so-local-product'] = array(
		'type'   => 'plugins',
		'name'   => 'Local plugin',
		'weight' => 3,
	);
	return $items;
};
$labels = static function ( $items ) {
	$items['so-local-product']['name'] = 'Local product & documentation';
	return $items;
};
$saved  = $_GET;
add_filter( 'siteorigin_installer_products', $addons );
add_filter( 'siteorigin_installer_products_transient', $labels );
try {
	$items = Products::all();
	$expect( $items['so-local-product']['status'] === 'install', 'Missing filtered product.' );
	$expect( ! defined( 'SITEORIGIN_PREMIUM_VERSION' ) || ! isset( $items['siteorigin-premium'] ), 'Upgrade teaser visible with Premium active.' );
	foreach ( array(
		'siteorigin-panels' => 'SITEORIGIN_PANELS_VERSION',
		'so-widgets-bundle' => 'SOW_BUNDLE_VERSION',
	) as $slug => $constant ) {
		if ( defined( $constant ) ) {
			$expect( $items[ $slug ]['status'] === false && $items[ $slug ]['installed'] === constant( $constant ), 'Active product did not match its header.' );
		}
	}
	$_GET['highlight'] = 'so-local-product';
	ob_start();
	try {
		$screen->display_admin_page();
		$html = ob_get_contents();
	} finally {
		ob_end_clean();
	}
	$expect( strpos( $html, 'Local product &amp; documentation' ) !== false, 'Filtered product label missing.' );
	$expect( substr_count( $html, 'data-slug="so-local-product" class="so-highlight"' ) === 1, 'Highlighted product missing or repeated.' );
	$expect( strpos( $html, 'name="action" value="siteorigin_installer_manage"' ) !== false, 'Missing install form.' );
	$expect(
		! in_array(
			'install',
			Products::tasks(
				'siteorigin-premium',
				array(
					'type'   => 'plugins',
					'status' => 'install',
					'update' => false,
				)
			),
			true
		),
		'Premium is not a directory download.'
	);
	$expect( $screen->sort_compare( array( 'weight' => 20 ), array( 'weight' => 20 ) ) === 0, 'Equal weights must compare as equal.' );
} finally {
	$_GET = $saved;
	remove_filter( 'siteorigin_installer_products', $addons );
	remove_filter( 'siteorigin_installer_products_transient', $labels );
}
WP_CLI::success( "$checks shared Installer checks passed." );
