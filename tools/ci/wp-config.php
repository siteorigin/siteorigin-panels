<?php
/** Temporary local fixture only. Every subprocess uses the same per-install salts. */
if ( ! defined( 'ABSPATH' ) || ! getenv( 'SITEORIGIN_CI_AUTH_KEY' ) ) {
	exit( 1 );
}
define( 'DB_NAME', 'local' );
define( 'DB_USER', 'local' );
define( 'DB_PASSWORD', '' );
define( 'DB_HOST', 'localhost' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_DISPLAY', false );
define( 'WP_DEBUG_LOG', dirname( ABSPATH ) . '/debug.log' );
define( 'WP_DEVELOPMENT_MODE', 'plugin' );
define( 'WP_MEMORY_LIMIT', '320M' );
define( 'DISABLE_WP_CRON', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
define( 'WP_AUTO_UPDATE_CORE', false );
define( 'DISALLOW_FILE_MODS', '1' === getenv( 'SITEORIGIN_CI_MANAGED' ) );
define( 'AUTOMATIC_UPDATER_DISABLED', true );
foreach ( array( 'AUTH', 'SECURE_AUTH', 'LOGGED_IN', 'NONCE' ) as $type ) {
	foreach ( array( 'KEY', 'SALT' ) as $part ) {
		$name = $type . '_' . $part;
		define( $name, getenv( 'SITEORIGIN_CI_' . $name ) );
	}
}
$table_prefix = 'wp_';
require_once ABSPATH . 'wp-settings.php';
