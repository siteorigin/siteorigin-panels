<?php
/** The script measures stretch and runs background motion. Static grids need neither. */
use SiteOrigin\Panels\LiveEditor;
use SiteOrigin\Panels\Plugin;
use SiteOrigin\Panels\Settings;
use SiteOrigin\Panels\Styles;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a disposable local WordPress installation.' );
}

$count  = 0;
$handle = 'siteorigin-panels-front';
$render = static function ( array $style, $needed, $label ) use ( $handle, &$count ) {
	wp_dequeue_script( $handle );
	wp_dequeue_style( $handle );
	$layout = array(
		'grids'      => array(
			array(
				'cells' => 1,
				'style' => $style,
			),
		),
		'grid_cells' => array(
			array(
				'weight' => 1,
				'grid'   => 0,
			),
		),
		'widgets'    => array(),
	);
	$html   = Plugin::renderer()->render( 'assets-' . ++$count, true, $layout );
	if ( false === strpos( $html, 'panel-layout' ) || ! wp_style_is( $handle, 'enqueued' ) || wp_script_is( $handle, 'enqueued' ) !== $needed ) {
		throw new RuntimeException( 'Unexpected assets for ' . $label );
	}
};
$mode   = 'modern';
$filter = static function ( $saved ) use ( &$mode ) {
	$saved['parallax-type'] = $mode;
	return $saved;
};
Styles::register_scripts();
add_filter( 'siteorigin_panels_settings', $filter, 100 );
$styles  = wp_styles()->queue;
$scripts = wp_scripts()->queue;
try {
	Settings::single()->clear_cache();
	$render( array(), false, 'plain layout' );
	$render( array( 'background' => '#123456' ), false, 'solid color' );
	$render( array( 'full_height' => true ), false, 'tall row' );
	$render( array( 'background_display' => 'parallax' ), false, 'parallax with no image' );
	foreach ( array( 'full', 'full-stretched', 'full-width-stretch', 'full-stretched-padded' ) as $stretch ) {
		$render( array( 'row_stretch' => $stretch ), true, $stretch );
	}
	$image = array(
		'background_display'                   => 'parallax',
		'background_image_attachment_fallback' => home_url( '/coast.jpg' ),
	);
	$render( $image, true, $mode );
	$mode = 'legacy';
	Settings::single()->clear_cache();
	$render( $image, true, $mode );
	$render( array(), false, 'ordinary layout on a site with legacy motion enabled' );
	LiveEditor::single()->frontend_scripts();
	if ( ! wp_script_is( $handle, 'enqueued' ) ) {
		throw new RuntimeException( 'Live preview needs to handle later style changes.' );
	}
	++$count;
} finally {
	remove_filter( 'siteorigin_panels_settings', $filter, 100 );
	Settings::single()->clear_cache();
	wp_styles()->queue  = $styles;
	wp_scripts()->queue = $scripts;
}
WP_CLI::success( "$count conditional front-end asset checks passed." );
