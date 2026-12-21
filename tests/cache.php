<?php
/** Preview work must not cause a page cache purge or mutate subsequent saves. */
use SiteOrigin\Panels\Backgrounds;
use SiteOrigin\Panels\Compatibility;
use SiteOrigin\Panels\Routes;
use SiteOrigin\Panels\Styles;
use SiteOrigin\Panels\Widgets;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Requires an administrator on a disposable local site.' );
}

$checks = 0;
$expect = static function ( $condition, $failure ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( $failure );
	}
	++$checks;
};
if ( function_exists( 'rocket_widget_update_callback' ) ) {
	throw new RuntimeException( 'Use a local test callback with WP Rocket caching disabled.' );
} else {
	function rocket_widget_update_callback( $instance ) {
		++$GLOBALS['so_test_purges'];
		return $instance;
	}
}
$GLOBALS['so_test_purges'] = 0;
$calls                     = 0;
$listen                    = static function ( $value ) use ( &$calls ) {
	++$calls;
	return $value;
};
add_filter( 'widget_update_callback', 'rocket_widget_update_callback', 12, 1 );
add_filter( 'widget_update_callback', $listen, 12 );
try {
	$callbacks              = $GLOBALS['wp_filter']['widget_update_callback']->callbacks;
	$request                = new WP_REST_Request( 'POST', '/' . Routes::API . '/widget' );
	$request['widgetClass'] = 'WP_Widget_Text';
	$request['instance']    = array(
		'title' => 'A local preview',
		'text'  => 'Trail guide',
	);
	$response               = rest_do_request( $request );
	$expect( $response->get_status() === 200 && $response->get_data()['instance']['text'] === 'Trail guide', 'Widget validation lost its result.' );
	$expect( ! $GLOBALS['so_test_purges'] && $calls === 1, 'Unexpected preview purge or another callback was disabled.' );
	$expect( $callbacks === $GLOBALS['wp_filter']['widget_update_callback']->callbacks, 'Validation changed callback order.' );
	try {
		Compatibility::validation(
			static function () {
				throw new RuntimeException( 'Stop validation' );
			}
		);
	} catch ( RuntimeException $exception ) {
		$expect( $exception->getMessage() === 'Stop validation' && $callbacks === $GLOBALS['wp_filter']['widget_update_callback']->callbacks, 'Error during validation leaked into a later save.' );
	}
	Widgets::update( 'WP_Widget_Text', $request['instance'], array(), true );
	$expect( $GLOBALS['so_test_purges'] === 1 && $calls === 2, 'Ordinary updates must still run both callbacks.' );
} finally {
	remove_filter( 'widget_update_callback', 'rocket_widget_update_callback', 12 );
	remove_filter( 'widget_update_callback', $listen, 12 );
	unset( $GLOBALS['so_test_purges'] );
}

$rocket = class_exists( 'RocketLazyLoadPlugin\Plugin' ) || defined( 'ROCKET_LL_VERSION' );
if ( ! $rocket ) {
	add_filter( 'siteorigin_lazyload_compat', '__return_true' );
	Backgrounds::register();
}
$mock = static function ( $value, $id, $size ) {
	return $id === 880011 ? array( home_url( '/test-' . $size . '.jpg' ), 120, 120, true ) : $value;
};
add_filter( 'image_downsize', $mock, 10, 3 );
try {
	$style = array(
		'background_display'          => 'cover',
		'background_image_attachment' => 880011,
		'background_image_size'       => 'small',
	);
	foreach ( array( 'cell', 'row', 'widget' ) as $scope ) {
		$styleHook  = "siteorigin_panels_{$scope}_style_css";
		$properties = Styles::general_style_css( array(), $style );
		$css        = apply_filters( $styleHook, $properties, $style );
		$markup     = Styles::wrapper( $scope, $style, 'case' );
		$expect( strpos( $markup, 'test-small.jpg' ) !== false && strpos( $markup, 'data-bg=' ) !== false, "$scope image and lazy attribute did not agree." );
		$expect( ! isset( $css['background-image'] ) && $css['--so-lazy-image'] === $properties['background-image'], "$scope image was lost for print." );
		if ( $rocket ) {
			$expect( strpos( $markup, 'rocket-lazyload' ) !== false, 'Active Rocket selector was missing.' );
		}
		foreach ( array( 'parallax-original', 'parallax' ) as $mode ) {
			$item = array( 'background_display' => $mode ) + $style;
			$expect( strpos( Styles::wrapper( $scope, $item, 'case' ), 'data-bg' ) === false && apply_filters( $styleHook, $properties, $item ) === $properties, "$mode is managed by Page Builder." );
		}
		$item    = array( 'background_image_opacity' => 45 ) + $style;
		$overlay = apply_filters( $styleHook, Styles::general_style_css( array(), $item ), $item );
		$expect( isset( $overlay['--so-image'] ) && ! isset( $overlay['--so-lazy-image'] ) && strpos( Styles::wrapper( $scope, $item, 'case' ), 'data-bg' ) === false, "$scope overlay applied twice." );
	}
	add_filter( 'do_rocket_lazyload', '__return_false' );
	$expect( strpos( Styles::wrapper( 'row', $style, 'case' ), 'data-bg' ) === false && apply_filters( 'siteorigin_panels_row_style_css', $properties, $style ) === $properties, 'An excluded page lost its image.' );
	remove_filter( 'do_rocket_lazyload', '__return_false' );
	add_filter( 'siteorigin_lazy_load_inline_background', '__return_true' );
	$attrs = Backgrounds::attributes( array( 'style' => 'color:red' ), $style );
	$expect( strpos( $attrs['style'], 'color:red;background-image:' ) === 0, 'Opt-in inline mode overwrote an existing style.' );
	$missing = array( 'background_image_attachment' => 880012 ) + $style;
	$expect( Backgrounds::defer( $properties, $missing ) === $properties, 'Unavailable attachment caused the fallback URL to be dropped.' );
	WP_CLI::success( "$checks cache and background checks passed " . ( $rocket ? 'with Rocket Lazy Load.' : 'with a filtered loader.' ) );
} finally {
	remove_filter( 'image_downsize', $mock, 10 );
	remove_filter( 'do_rocket_lazyload', '__return_false' );
	remove_filter( 'siteorigin_lazyload_compat', '__return_true' );
	remove_filter( 'siteorigin_lazy_load_inline_background', '__return_true' );
}
