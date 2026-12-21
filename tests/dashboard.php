<?php
/** Integration checks for the dashboard, public plugin helper and extension catalog. */
use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\Dashboard;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Html;
use SiteOrigin\Panels\WidgetDialog;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a local administrator test account.' );
}
$checks = 0;
$expect = static function ( $ok, $note ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $note );
	}
	++$checks;
};
require_once ABSPATH . 'wp-admin/includes/dashboard.php';
$owner     = get_current_user_id();
$prior     = get_user_option( Dashboard::NEWS, $owner );
$oldScreen = $GLOBALS['current_screen'] ?? null;
$news      = 0;
$transport = static function ( $response, $args, $url ) use ( &$news ) {
	if ( $url !== 'https://siteorigin.com/feed/' ) {
		return new WP_Error( 'test_network', 'External access disabled.' );
	}
	++$news;
	return array(
		'headers'  => array( 'content-type' => 'application/rss+xml' ),
		'body'     => '<?xml version="1.0"?><rss version="2.0"><channel><title>Announcements</title><link>https://siteorigin.com/</link><description>Test feed</description><item><title>New shoreline layouts</title><link>https://siteorigin.com/blog/</link><description>Example</description></item></channel></rss>',
		'response' => array(
			'code'    => 200,
			'message' => 'OK',
		),
		'cookies'  => array(),
	);
};
$noCache   = static function ( $feed ) {
	$feed->enable_cache( false );
};
$box       = static function () {
	return Html::capture( array( Dashboard::single(), 'dashboard_overview_widget' ) );
};
try {
	set_current_screen( 'dashboard' );
	add_filter( 'pre_http_request', $transport, 99, 3 );
	add_action( 'wp_feed_options', $noCache );
	$expect( class_exists( 'SiteOrigin_Panels_Admin_Dashboard' ) && class_exists( 'SiteOrigin_Panels_Admin_Widget_Dialog' ) && class_exists( 'SiteOrigin_Panels_Admin_Widgets_Bundle' ), 'Public dashboard APIs.' );
	update_user_option( $owner, Dashboard::NEWS, 0 );
	$closed = $box();
	$expect( ! $news && strpos( $closed, 'so_panels_news' ) !== false && strpos( $closed, 'siteorigin-panels-convert' ) !== false, 'Useful local links before opting in.' );
	$expect( ( strpos( $closed, 'mailto:support@siteorigin.com' ) !== false ) === defined( 'SITEORIGIN_PREMIUM_VERSION' ), 'Premium support link.' );
	if ( class_exists( 'SiteOrigin_Widgets_Bundle' ) ) {
		$cap = static function () {
			return 'do_not_allow';
		};
		add_filter( 'siteorigin_widgets_admin_menu_capability', $cap );
		$expect( strpos( $box(), 'page=so-widgets-plugins' ) === false, 'Custom Bundle menu permissions.' );
		remove_filter( 'siteorigin_widgets_admin_menu_capability', $cap );
	}
	update_user_option( $owner, Dashboard::NEWS, 1 );
	$open = $box();
	$expect( $news === 1 && strpos( $open, 'New shoreline layouts' ) !== false, 'Render the local feed through WordPress after opt-in.' );
	$expect( siteorigin_panels_plugin_activation_install_url( 'siteorigin-panels', 'Page Builder' ) === '#', 'Find the active plugin from its slug.' );
	$expect( siteorigin_panels_plugin_activation_install_url( 'siteorigin-panels/siteorigin-panels.php', 'Page Builder' ) === '#', 'Find the active plugin from its entry point.' );
	if ( current_user_can( 'install_plugins' ) ) {
		$target = siteorigin_panels_plugin_activation_install_url( 'sample-list', 'Sample' );
		$expect( strpos( $target, 'plugin-install.php?' ) !== false && strpos( $target, 'plugin=sample-list' ) !== false, 'WordPress installation workflow retains a bare slug.' );
	}
	$columns = Admin::single()->add_custom_column(
		array(
			'title'    => 'Title',
			'comments' => 'Comments',
			'extra'    => 'Extra',
		)
	);
	$expect( array_keys( $columns ) === array( 'title', 'panels', 'comments', 'extra' ), 'Retain trailing extension columns.' );
	$expect( Admin::single()->add_custom_column( $columns ) === $columns, 'Column registration is idempotent.' );
	$links = Admin::single()->plugin_action_links(
		array(
			'edit'  => 'edit',
			'extra' => 'keep',
		)
	);
	$expect( ! isset( $links['edit'] ) && $links['extra'] === 'keep' && strpos( implode( '', $links ), 'options-general.php?page=siteorigin_panels' ) !== false, 'Settings links preserve unrelated links.' );
	$groups = WidgetDialog::single()->add_recommended_widgets(
		array(
			'WC_Trail'    => array( 'groups' => 'existing' ),
			'BBP_Feature' => array(),
			'Vendor'      => array( 'title' => 'Jetpack Gallery' ),
		)
	);
	$expect( $groups['WC_Trail']['groups'] === array( 'existing', 'woocommerce' ) && in_array( 'bbpress', $groups['BBP_Feature']['groups'], true ) && in_array( 'jetpack', $groups['Vendor']['groups'], true ), 'Group providers without erasing their own categories.' );
	$widgets = Editor::widgets();
	$expect( in_array( 'panels', $widgets['SiteOrigin_Panels_Widgets_Layout']['groups'], true ), 'Identify installed builder widgets.' );
	$tabs = apply_filters( 'siteorigin_panels_widget_dialog_tabs', array() );
	$expect( count( $tabs ) >= 4 && $tabs[0]['filter']['installed'] && $tabs[0]['filter']['groups'] === '', 'All widgets is the initial view.' );
	wp_set_current_user( 0 );
	$expect( $box() === '' && ! siteorigin_panels_plugin_activation_install_url( 'sample-list', 'Sample' ), 'Only an authorized user receives administrative actions.' );
} finally {
	wp_set_current_user( $owner );
	remove_filter( 'pre_http_request', $transport, 99 );
	remove_action( 'wp_feed_options', $noCache );
	$GLOBALS['current_screen'] = $oldScreen;
	if ( $prior === false ) {
		delete_user_option( $owner, Dashboard::NEWS );
	} else {
		update_user_option( $owner, Dashboard::NEWS, $prior );
	}
}
WP_CLI::success( "$checks dashboard and catalog checks passed." );
