<?php
namespace SiteOrigin\Panels;

/** Hand ordinary image backgrounds to a lazy loader that is running on this request. */
final class Backgrounds {
	public static function register() {
		$load = false;
		if ( defined( 'ROCKET_LL_VERSION' ) || class_exists( 'RocketLazyLoadPlugin\Plugin' ) ) {
			$options = get_option( 'rocket_lazyload_options' );
			$load    = ! empty( $options['images'] );
		} elseif ( function_exists( 'get_rocket_option' ) && ! defined( 'DONOTROCKETOPTIMIZE' ) ) {
			$load = (bool) get_rocket_option( 'lazyload' );
		}
		if ( ! apply_filters( 'siteorigin_lazyload_compat', $load ) ) {
			return;
		}
		require_once __DIR__ . '/background-compat.php';
		foreach ( array( 'widget', 'cell', 'row' ) as $scope ) {
			add_filter( "siteorigin_panels_{$scope}_style_attributes", 'siteorigin_apply_lazy_load_attributes', 10, 2 );
			add_filter( "siteorigin_panels_{$scope}_style_css", 'siteorigin_prevent_background_css', 10, 2 );
		}
	}

	private static function url( $style ): string {
		$mode = $style['background_display'] ?? '';
		if ( ! $mode || empty( $style['background_image_attachment'] ) || Styles::is_background_parallax( $mode ) ||
			Styles::has_overlay( array( 'style' => $style ) ) || is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ||
			! empty( $GLOBALS['SITEORIGIN_PANELS_PREVIEW_RENDER'] ) || ( defined( 'DONOTLAZYLOAD' ) && DONOTLAZYLOAD ) ||
			( did_action( 'wp' ) && ( is_feed() || is_preview() ) ) || ! apply_filters( 'do_rocket_lazyload', true ) ) {
			return '';
		}
		foreach ( array( 'fl_builder', 'et_fb', 'ct_builder', 'siteorigin_panels_live_editor' ) as $flag ) {
			if ( isset( $_GET[ $flag ] ) ) {
				return '';
			}
		}
		$image = Styles::get_attachment_image_src( $style['background_image_attachment'], $style['background_image_size'] ?? 'full' );
		return Styles::backgroundUrl( $image[0] ?? '' );
	}

	public static function attributes( $attributes, $style ) {
		$url = self::url( $style );
		if ( $url === '' ) {
			return $attributes;
		}
		$classes   = (array) ( $attributes['class'] ?? array() );
		$classes[] = 'lazy';
		if ( defined( 'ROCKET_LL_VERSION' ) || class_exists( 'RocketLazyLoadPlugin\Plugin' ) || function_exists( 'get_rocket_option' ) ) {
			$classes[] = 'rocket-lazyload';
		}
		$attributes['class']   = $classes;
		$attributes['data-bg'] = $url;
		if ( apply_filters( 'siteorigin_lazy_load_inline_background', false ) ) {
			$previous            = is_string( $attributes['style'] ?? null ) ? rtrim( $attributes['style'], '; ' ) . ';' : '';
			$attributes['style'] = $previous . 'background-image:url("' . $url . '")';
		}
		return $attributes;
	}

	public static function defer( $css, $style ) {
		if ( ! empty( $css['background-image'] ) && self::url( $style ) !== '' ) {
			// A variable does not request the image until used. Keep it for print
			// and visitors with scripting disabled.
			$css['--so-lazy-image'] = $css['background-image'];
			unset( $css['background-image'] );
		}
		return $css;
	}
}
