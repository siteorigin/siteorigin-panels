<?php
/** Ask WordPress to enable its native media processing policy on a temporary local site. */
if ( defined( 'ABSPATH' ) && 'local' === wp_get_environment_type() && ! is_multisite() ) {
	add_filter( 'wp_client_side_media_processing_enabled', '__return_true' );
}
