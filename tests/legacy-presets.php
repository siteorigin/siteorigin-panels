<?php
/** Optional pre-Bundle widget styles, including a theme-defined button. */

use SiteOrigin\Panels\Html;
use SiteOrigin\Panels\LegacyPresets;
use SiteOrigin\Panels\Widgets;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a disposable local installation.' );
}

$checks = 0;
$test   = static function ( $valid, $why ) use ( &$checks ) {
	if ( ! $valid ) {
		throw new RuntimeException( $why );
	}
	++$checks;
};
$types  = array(
	'Button'         => 'white charcoal pink orange green blue purple turquoise slate black',
	'List'           => 'charcoal pink orange green blue purple turquoise slate black',
	'Testimonial'    => 'clean',
	'Price_Box'      => 'clean',
	'Call_To_Action' => 'light_dashed dark_dashed clean',
);
foreach ( $types as $type => $keys ) {
	$name   = 'SiteOrigin_Panels_Widget_' . $type;
	$widget = Widgets::registered( $name );
	$test( $widget instanceof SiteOrigin_Panels_Widget, $type . ' is available on a stored page.' );
	$style = $widget->get_styles()['simple'] ?? null;
	$test( ( $style['Name'] ?? '' ) === 'Simple' && $style['Template'] === 'simple' && $widget->get_style_data( 'simple' ) === $style, $type . ' style metadata' );
	$test( $widget->get_style_data( 'retired' ) === false, $type . ' missing style' );
	$presets = $widget->get_style_presets( 'simple' );
	$test( array_keys( $presets ) === explode( ' ', $keys ), $type . ' preset names and default order' );
	foreach ( array_keys( $presets ) as $key ) {
		$input  = array( 'origin_style' => 'simple:' . $key );
		$stored = $widget->update( $input, array( 'other' => 'kept' ) );
		$test( $stored === $input + array( 'other' => 'kept' ), $type . ' saves style ' . $key );
		$form = Widgets::form( $name, $stored )['html'];
		$test( strpos( $form, 'value="simple:' . $key . '" selected' ) !== false, $type . ' reopens style ' . $key );
	}
}
$price    = Widgets::registered( 'SiteOrigin_Panels_Widget_Price_Box' );
$values   = array(
	'title'               => 'Cabin',
	'price'               => 'R500',
	'per'                 => 'night',
	'features'            => "Kitchen\nFireplace",
	'button_text'         => 'Book the cabin',
	'button_url'          => '/reserve/',
	'button_new_window'   => true,
	'origin_style'        => 'simple:clean',
	'origin_style_list'   => 'simple:green',
	'origin_style_button' => 'simple:blue',
);
$render   = static function ( $widget, $options ) {
	return Html::capture(
		static function () use ( $widget, $options ) {
			$widget->widget( array(), $options );
		}
	);
};
$baseline = apply_filters( 'safe_style_css', array() );
$output   = $render( $price, $values );
$test( apply_filters( 'safe_style_css', array() ) === $baseline, 'The list of safe styles is only extended for the widget wrapper.' );
foreach ( array( 'origin-widget-price-box-simple-clean', 'background-color:#FCFCFC', '/night', 'origin-widget-list-simple-green', '--so-historic-color:#297944', '<li>Fireplace</li>', 'origin-widget-button-simple-blue', '--so-historic-color:#91dbf6', 'align-center', 'href="/reserve/"', 'target="_blank"', 'rel="noopener noreferrer"' ) as $part ) {
	$test( strpos( $output, $part ) !== false, 'Price box output ' . $part );
}
$hooks    = array();
$note     = static function ( $owner, $input ) use ( $price, $values, &$hooks ) {
	if ( $owner === $price && $input['origin_style_list'] === $values['origin_style_list'] ) {
		$hooks[] = current_filter();
	}
};
$expected = array( 'siteorigin_panels_widget_before_styles', 'siteorigin_panels_widget_before_substyles', 'siteorigin_panels_widget_after_styles' );
foreach ( $expected as $hook ) {
	add_action( $hook, $note, 10, 2 );
}
try {
	$html = Widgets::form( get_class( $price ), $values )['html'];
	$test( $hooks === $expected, 'Style actions fire in order and receive the correct widget.' );
	foreach ( array( 'simple:clean', 'simple:blue', 'simple:green' ) as $item ) {
		$test( strpos( $html, 'value="' . $item . '" selected' ) !== false, 'Form selection ' . $item );
	}
} finally {
	foreach ( $expected as $hook ) {
		remove_action( $hook, $note );
	}
}
$button = Widgets::registered( 'SiteOrigin_Panels_Widget_Button' );
$test( strpos( origin_widgets_generate_css( get_class( $button ), 'simple', 'black' ), '.origin-widget-button-simple-black{' ) === 0, 'CSS class for the public stylesheet generator.' );
$test( $button->create_css( 'retired', 'red' ) === '', 'No CSS for an unavailable preset.' );
$test( LegacyPresets::split( 'invalid' ) === array( 'default', 'default' ), 'Incomplete old selections use the fallback.' );
$unknown = array( 'origin_style' => 'retired:sand' );
$test( strpos( Widgets::form( get_class( $button ), $unknown )['html'], 'value="retired:sand" selected' ) !== false, 'A saved third-party option survives theme changes.' );
$folder = static function ( $paths ) {
	$fixtures = getenv( 'SITEORIGIN_TEST_FIXTURES' ) ?: dirname( SITEORIGIN_PANELS_BASE_FILE ) . '/tests/fixtures';
	$sample   = $fixtures . '/widgets';
	return array( $sample => siteorigin_panels_url( '/tests/fixtures/widgets' ) ) + $paths;
};
$extra  = static function ( $options ) {
	$options['sunrise'] = array( 'background_color' => '#bb5500' );
	return $options;
};
add_filter( 'siteorigin_widget_folders', $folder );
add_filter( 'origin_widget_presets_button_simple', $extra );
try {
	$test( $button->get_style_data( 'alpine' )['Name'] === 'Mountain passes', 'An installed extension can supply a style definition.' );
	$test( $button->get_style_presets( 'alpine' )['winter']['background_color'] === '#112233', 'An installed extension can supply presets.' );
	$test( strpos( $button->create_css( 'simple', 'sunrise' ), '#bb5500' ) !== false, 'Public preset filter is respected.' );
	$values['origin_style_button'] = 'alpine:winter';
	$sample                        = $render( $price, $values );
	$test( strpos( $sample, '<a class="pass-winter" href="/reserve/">Book the cabin</a>' ) !== false, 'A theme template can render a child within a price box.' );
	$test( wp_style_is( 'origin-button-alpine', 'enqueued' ), 'Enqueue the corresponding extension stylesheet.' );
	$test( strpos( Widgets::form( get_class( $price ), $values )['html'], 'value="alpine:winter" selected' ) !== false, 'Custom style in nested form' );
} finally {
	wp_dequeue_style( 'origin-button-alpine' );
	wp_deregister_style( 'origin-button-alpine' );
	remove_filter( 'siteorigin_widget_folders', $folder );
	remove_filter( 'origin_widget_presets_button_simple', $extra );
}
WP_CLI::success( "$checks pre-Bundle style checks passed." );
