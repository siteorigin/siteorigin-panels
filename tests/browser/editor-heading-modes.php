<?php
/** Select a renderer on a temporary local request without writing site options. */
namespace SiteOrigin\Panels\Tests\HeadingModes;

if ( ! defined( 'ABSPATH' ) || 'local' !== wp_get_environment_type() || is_multisite() ) {
	return;
}

$so_panels_heading_mode = isset( $_SERVER['HTTP_X_SO_HEADING_TEST'] ) ? sanitize_key( wp_unslash( $_SERVER['HTTP_X_SO_HEADING_TEST'] ) ) : '';
if ( ! in_array( $so_panels_heading_mode, array( 'legacy', 'legacy-float', 'modern', 'modern-float' ), true ) ) {
	return;
}

add_filter(
	'siteorigin_css_mode',
	static function () use ( $so_panels_heading_mode ) {
		return explode( '-', $so_panels_heading_mode )[0];
	}
);
add_filter(
	'siteorigin_panels_settings',
	static function ( $settings ) use ( $so_panels_heading_mode ) {
		$settings['legacy-layout'] = substr( $so_panels_heading_mode, -6 ) === '-float' ? 'always' : 'never';
		return $settings;
	}
);
unset( $so_panels_heading_mode );
