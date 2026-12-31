<?php
namespace SiteOrigin\Panels;

use SiteOrigin\Shared\SidebarRecovery;

defined( 'ABSPATH' ) || exit;

/** The original widget family can be turned off independently of Page Builder. */
final class SidebarProviders {
	const BUILTINS = array( 'siteorigin-panels-builder', 'siteorigin-panels-post-content', 'siteorigin-panels-postloop' );
	const CLASSIC  = array(
		'origin_animated-image',
		'origin_button',
		'origin_call-to-action',
		'origin_list',
		'origin_price-box',
		'origin_testimonial',
		'siteorigin-panels-gallery',
		'siteorigin-panels-image',
		'siteorigin-panels-embedded-video',
		'siteorigin-panels-video',
	);

	public static function register() {
		SidebarRecovery::register( SITEORIGIN_PANELS_BASE_FILE, array( self::class, 'bases' ) );
		add_action( 'update_option_siteorigin_panels_settings', array( self::class, 'settings' ), 15, 2 );
		add_action( 'add_option_siteorigin_panels_settings', array( self::class, 'settings' ), 15, 2 );
	}

	public static function bases( $returning ) {
		return $returning && ! siteorigin_panels_setting( 'bundled-widgets' ) ? self::BUILTINS : array_merge( self::BUILTINS, self::CLASSIC );
	}

	public static function settings( $old, $new ) {
		if ( ! did_action( 'widgets_init' ) || ! is_array( $new ) ) {
			return;
		}
		$prior = is_array( $old ) ? ( $old['bundled-widgets'] ?? null ) : null;
		$value = $new['bundled-widgets'] ?? null;
		if ( $prior === $value ) {
			return;
		}
		$default = (bool) get_option( Settings::BUNDLED, false );
		if ( (bool) ( $prior ?? $default ) === (bool) ( $value ?? $default ) ) {
			return;
		}
		$enabled = (bool) siteorigin_panels_setting( 'bundled-widgets' );
		SidebarRecovery::change( $enabled ? array() : self::CLASSIC, $enabled ? self::CLASSIC : array() );
	}
}
