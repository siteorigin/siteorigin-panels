<?php
/** Local package tests only. Collect hook names and argument counts without payloads. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! getenv( 'SITEORIGIN_CI_AUTH_KEY' ) || wp_get_environment_type() !== 'local' ) {
	return;
}

( static function () {
	$plugin = realpath( WP_PLUGIN_DIR . '/siteorigin-panels' );
	if ( ! $plugin ) {
		return;
	}
	$root = $plugin . DIRECTORY_SEPARATOR;
	$seen = array();
	add_action(
		'all',
		static function ( $hook ) use ( &$seen, $root ) {
			if ( ! is_string( $hook ) || ! preg_match( '/^(?:siteorigin_|so_panels_|origin_widget_)/', $hook ) ) {
				return;
			}
			// WordPress and the test scripts also dispatch some of these names.
			// Only count a dispatch made inside the installed Page Builder ZIP.
			foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 4 ) as $call ) {
				$event = $call['function'] ?? '';
				if ( ! in_array( $event, array( 'apply_filters', 'do_action' ), true ) || 0 !== strpos( $call['file'] ?? '', $root ) ) {
					continue;
				}
				$kind                   = 'do_action' === $event ? 'action' : 'filter';
				$seen[ $kind ][ $hook ] = min( $seen[ $kind ][ $hook ] ?? PHP_INT_MAX, func_num_args() - 1 );
				break;
			}
		}
	);
	register_shutdown_function(
		static function () use ( &$seen ) {
			file_put_contents( dirname( ABSPATH ) . '/hooks.jsonl', wp_json_encode( $seen ) . "\n", FILE_APPEND | LOCK_EX );
		}
	);
} )();
