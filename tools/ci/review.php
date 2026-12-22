<?php
/** Must-use fixture on the isolated CI installation only. */
if ( ! defined( 'ABSPATH' ) || ! getenv( 'SITEORIGIN_CI_AUTH_KEY' ) || wp_get_environment_type() !== 'local' ) {
	return;
}

add_filter(
	'siteorigin_panels_layout_update_pre_write',
	static function ( $decision, $data, $id, $storage, $index ) {
		$root  = dirname( ABSPATH );
		$entry = compact( 'id', 'data', 'storage', 'index' );
		file_put_contents( $root . '/reviews.ndjson', wp_json_encode( $entry ) . "\n", FILE_APPEND | LOCK_EX );
		if ( is_file( $root . '/pending' ) ) {
			return new WP_Error( 'tide_pending', 'Tide plan awaiting review.' );
		}
		return $decision;
	},
	10,
	5
);

add_filter(
	'siteorigin_panels_widget_instance',
	static function ( $instance, $widget ) {
		if ( ( $widget->id_base ?? '' ) === 'text' && ( $instance['text'] ?? '' ) === 'Pending tide report' ) {
			file_put_contents( dirname( ABSPATH ) . '/preview', 'rendered' );
		}
		return $instance;
	},
	10,
	2
);
