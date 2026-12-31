<?php
/** Settings and markup contracts for themes that call the style bridge directly. */
use SiteOrigin\Panels\Parallax;
use SiteOrigin\Panels\Settings;
use SiteOrigin\Panels\Styles;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a disposable WordPress installation.' );
}
$checks     = 0;
$expect     = static function ( $result, $note ) use ( &$checks ) {
	if ( ! $result ) {
		throw new RuntimeException( $note );
	}
	++$checks;
};
$settings   = array(
	'parallax-mobile' => true,
	'parallax-type'   => 'modern',
	'parallax-scale'  => 0.8,
	'parallax-delay'  => 0,
	'mobile-width'    => 699,
);
$filter     = static function ( $saved ) use ( &$settings ) {
	return $settings + $saved;
};
$mode       = 'modern';
$appearance = static function () use ( &$mode ) {
	return $mode;
};
$source     = home_url( '/sea-cliff.jpg' );
$theme      = array(
	'background_image_attachment'          => 985555600,
	'background_image_attachment_fallback' => $source,
	'background_image_alt'                 => 'Sea cliffs',
	'background_image_opacity'             => 5,
	'background_display'                   => 'parallax-original',
	'background'                           => '#123456',
);
add_filter( 'siteorigin_panels_settings', $filter, 100 );
add_filter( 'siteorigin_css_mode', $appearance, 100 );
Settings::single()->clear_cache();
try {
	Styles::register_scripts();
	Styles::register_scripts();
	foreach ( array( 'siteorigin-panels-front-styles', 'siteorigin-parallax', 'simpleParallax' ) as $dependency ) {
		$expect( wp_script_is( $dependency, 'registered' ), 'Original dependency ' . $dependency );
	}
	$original        = wp_styles()->queue;
	$originalScripts = wp_scripts()->queue;
	try {
		wp_dequeue_style( 'siteorigin-panels-front' );
		wp_enqueue_script( 'simpleParallax' );
		Parallax::standaloneStyles();
		$expect( wp_style_is( 'siteorigin-panels-front', 'enqueued' ), 'Standalone slider block receives its stylesheet.' );
	} finally {
		wp_styles()->queue  = $original;
		wp_scripts()->queue = $originalScripts;
	}
	$options = Parallax::options();
	$expect( $options['mobile-breakpoint'] === '699px' && $options['disable-parallax-mobile'] && $options['parallax-mobile'], 'Mobile exclusion uses the actual breakpoint in both engines.' );
	$expect( $options['scale'] === 1.1 && (float) $options['delay'] === 0.0, 'Minimum scale and no transition.' );
	$before = has_filter( 'photon_validate_image_url', 'siteorigin_panels_photon_exclude_parallax_srcset' );
	$skip   = has_filter( 'jetpack_photon_skip_image', 'siteorigin_panels_photon_exclude_parallax' );
	foreach ( array( 'row', 'cell', 'widget' ) as $scope ) {
		$output = apply_filters( 'siteorigin_panels_inside_' . $scope . '_before', 'Start', array( 'style' => $theme ) );
		$expect( strpos( $output, 'Start' ) === 0 && substr_count( $output, 'data-siteorigin-parallax="true"' ) === 1, 'One native image for ' . $scope );
		$expect( strpos( $output, $source ) !== false && strpos( $output, 'opacity:0.05' ) !== false && substr_count( $output, 'Sea cliffs' ) === 1, 'Fallback, opacity and description for ' . $scope );
		$markup = Styles::wrapper( $scope, $theme, 'walk' );
		$expect( strpos( $markup, 'data-so-static-at="699"' ) !== false && strpos( $markup, 'data-so-scale="1.1"' ) !== false, 'Settings applied to ' . $scope );
	}
	$expect( $before === has_filter( 'photon_validate_image_url', 'siteorigin_panels_photon_exclude_parallax_srcset' ) && $skip === has_filter( 'jetpack_photon_skip_image', 'siteorigin_panels_photon_exclude_parallax' ), 'Temporary image filters are removed.' );
	$css = Styles::general_style_css( array(), $theme );
	$expect( ! isset( $css['background-image'] ) && ! isset( $css['--so-image'] ) && $css['background-color'] === '#123456', 'The image is requested once while the fallback color remains.' );
	$empty = array( 'style' => array( 'background_display' => 'parallax' ) );
	$expect( Styles::single()->add_parallax( 'previous', $empty ) === 'previous', 'No media, no layer.' );
	$external = array(
		'background_image_attachment' => '/shore.jpg#600x400',
		'background_display'          => 'parallax',
	);
	$layer    = static function ( $values ) {
		return Styles::single()->add_parallax( '', array( 'style' => $values ) );
	};
	$expect( strpos( $layer( $external ), '/shore.jpg#600x400' ) !== false, 'Modern layouts can display a marked URL with no attachment ID.' );
	$expect( strpos( $layer( $external + $theme ), $source ) !== false, 'Keep the existing explicit fallback on the modern parallax layer.' );
	$mode = 'legacy';
	$expect( $layer( $external ) === '', 'Classic appearance keeps the historical behavior of the separate image layer.' );
	$mode                        = 'modern';
	$settings['parallax-type']   = 'legacy';
	$settings['parallax-mobile'] = false;
	$settings['parallax-motion'] = 0.32;
	Settings::single()->clear_cache();
	$attrs = Styles::general_style_attributes( array(), $theme );
	$old   = json_decode( $attrs['data-siteorigin-parallax'], true );
	$extra = Styles::general_style_attributes( array(), $external + $theme );
	$file  = json_decode( $extra['data-siteorigin-parallax'], true );
	$expect( $file['backgroundUrl'] === '/shore.jpg#600x400' && $file['backgroundSize'] === array( 600, 400 ), 'Legacy motion reads both dimensions from the URL without fetching the image.' );
	$expect( $old['limitMotion'] === 0.32 && $old['backgroundUrl'] === $source && $attrs['data-so-static-at'] === 0, 'Legacy script reads the original options.' );
	$expect( Styles::single()->add_parallax( 'original', array( 'style' => $theme ) ) === 'original', 'Legacy CSS uses no extra image.' );
	$css = Styles::general_style_css( array(), $theme );
	$expect( strpos( $css['--so-image'], $source ) !== false && $css['--so-opacity'] === 0.05 && strpos( $css['background-size'], 'cover' ) !== false, 'The CSS fallback works without JavaScript.' );
	foreach ( array( 'legacy', 'modern' ) as $choice ) {
		$mode    = $choice;
		$classic = $mode === 'legacy';
		foreach ( array( 0, '0', 1, 5, 9, 10, 11, 24, 75, 100 ) as $value ) {
			$percent = $classic && $value < 10 ? $value / 10 : $value / 100;
			$expect( Styles::imageOpacity( $value, true ) === (float) $percent, 'Unexpected parallax opacity.' );
			$expect( Styles::imageOpacity( $value ) === ( $classic && ! $value ? 1.0 : (float) $percent ), 'Unexpected CSS image opacity.' );
		}
		$photo = array( 'background_display' => 'contain' ) + $theme;
		$css   = Styles::general_style_css( array(), $photo );
		$expect( $css['background-size'] === 'contain' && $css['background-repeat'] === ( $classic ? 'repeat' : 'no-repeat' ), 'Wrong contain overlay repeat mode.' );
		unset( $photo['background_image_opacity'] );
		$css = Styles::general_style_css( array(), $photo );
		$expect( isset( $css['background-position'] ) === ! $classic && isset( $css['background-repeat'] ) === ! $classic, 'Allow classic themes to position contained backgrounds.' );
		$photo['background_display'] = 'tile';
		$css                         = Styles::general_style_css( array(), $photo );
		$expect( $css['background-repeat'] === 'repeat', 'The tile setting overrides a theme’s no-repeat default.' );
	}
} finally {
	remove_filter( 'siteorigin_css_mode', $appearance, 100 );
	remove_filter( 'siteorigin_panels_settings', $filter, 100 );
	Settings::single()->clear_cache();
}
WP_CLI::success( "$checks motion compatibility checks passed." );
