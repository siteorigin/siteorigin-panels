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

spl_autoload_register(
	static function ( $symbol ) {
		$prefix = 'SiteOrigin\\Panels\\';
		if ( strpos( $symbol, $prefix ) !== 0 ) {
			return;
		}
		$name = substr( $symbol, strlen( $prefix ) );
		if ( preg_match( '/^[a-zA-Z][a-zA-Z0-9]*\z/', $name ) ) {
			$file = __DIR__ . '/src/' . $name . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);
require_once __DIR__ . '/src/api.php';
// Themes can extend the historical widget base before widgets_init.
require_once __DIR__ . '/src/legacy-widgets.php';
SiteOrigin_Panels::single();
register_activation_hook( __FILE__, array( 'SiteOrigin_Panels', 'activate' ) );
