<?php
/** Select a renderer on a temporary local request without writing site options. */
namespace SiteOrigin\Panels\Tests\RenderModes;

if ( ! defined( 'ABSPATH' ) || 'local' !== wp_get_environment_type() || is_multisite() ) {
	return;
}

$so_panels_render_mode = isset( $_SERVER['HTTP_X_SO_RENDER_TEST'] ) ? sanitize_key( wp_unslash( $_SERVER['HTTP_X_SO_RENDER_TEST'] ) ) : '';
if ( ! in_array( $so_panels_render_mode, array( 'legacy', 'legacy-float', 'modern', 'modern-float' ), true ) ) {
	return;
}

add_filter(
	'siteorigin_css_mode',
	static function () use ( $so_panels_render_mode ) {
		return explode( '-', $so_panels_render_mode )[0];
	}
);
add_filter(
	'siteorigin_panels_settings',
	static function ( $settings ) use ( $so_panels_render_mode ) {
		$settings['legacy-layout'] = substr( $so_panels_render_mode, -6 ) === '-float' ? 'always' : 'never';
		return $settings;
	}
);
unset( $so_panels_render_mode );

if ( isset( $_SERVER['HTTP_X_SO_STRETCH_TEST'] ) ) {
	add_action(
		'after_setup_theme',
		static function () {
			$rtl                                  = 'rtl' === sanitize_key( wp_unslash( $_SERVER['HTTP_X_SO_STRETCH_TEST'] ) );
			$GLOBALS['wp_locale']->text_direction = $rtl ? 'rtl' : 'ltr';
		},
		0
	);
	// Exercise the measurement script even in themes with their own width rules.
	add_filter( 'siteorigin_panels_container_settings', '__return_empty_array', PHP_INT_MAX );
	add_filter(
		'siteorigin_panels_full_width_container',
		static function () {
			return 'body';
		},
		PHP_INT_MAX
	);
}
