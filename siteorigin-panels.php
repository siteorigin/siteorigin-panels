<?php
/**
 * Plugin Name: Page Builder by SiteOrigin
 * Plugin URI: https://siteorigin.com/page-builder/
 * Description: Build responsive pages with widgets in WordPress and keep a portable copy of the content.
 * Version: 3.0.0
 * Requires at least: 5.9
 * Requires PHP: 7.0
 * Author: SiteOrigin
 * Author URI: https://siteorigin.com/
 * License: GPL-3.0-or-later
 * Text Domain: siteorigin-panels
 * Domain Path: /lang
 */

defined( 'ABSPATH' ) || exit;

define( 'SITEORIGIN_PANELS_VERSION', '3.0.0' );
define( 'SITEORIGIN_PANELS_BASE_FILE', __FILE__ );
define( 'SITEORIGIN_PANELS_LAYOUT_UPDATE_PRE_WRITE', 1 );
foreach ( array( 'SITEORIGIN_PANELS_JS_SUFFIX', 'SITEORIGIN_PANELS_CSS_SUFFIX' ) as $suffix ) {
	if ( ! defined( $suffix ) ) {
		define( $suffix, '' );
	}
}

if ( is_multisite() && ! class_exists( SiteOrigin\Shared\NetworkSites::class, false ) ) {
	require_once __DIR__ . '/src/NetworkSites.php';
	SiteOrigin\Shared\NetworkSites::listen();
}

require_once __DIR__ . '/src/Lifecycle.php';
require_once __DIR__ . '/src/Plugin.php';
spl_autoload_register( array( SiteOrigin\Panels\Plugin::class, 'autoloader' ) );
require_once __DIR__ . '/src/api.php';
// Themes can extend the historical widget base before widgets_init.
require_once __DIR__ . '/src/legacy-widgets.php';
SiteOrigin_Panels::single();
register_activation_hook( __FILE__, array( 'SiteOrigin_Panels', 'activate' ) );

if ( ! class_exists( SiteOrigin\Shared\SidebarRecovery::class, false ) ) {
	require_once __DIR__ . '/src/SidebarRecovery.php';
}
require_once __DIR__ . '/src/SidebarProviders.php';
SiteOrigin\Panels\SidebarProviders::register();

if ( is_admin() && ! class_exists( 'SiteOrigin_Installer' ) ) {
	require_once __DIR__ . '/src/Installer/Loader.php';
}
