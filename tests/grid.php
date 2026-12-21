<?php
/** Test the public extension callbacks against real WordPress markup and CSS. */
use SiteOrigin\Panels\Html;
use SiteOrigin\Panels\Plugin;
use SiteOrigin\Panels\Settings;
use SiteOrigin\Panels\Styles;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a local administrator test account.' );
}
$checks   = 0;
$expect   = static function ( $ok, $note ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $note );
	}
	++$checks;
};
$config   = array(
	'legacy-layout' => 'never',
	'responsive'    => true,
	'tablet-layout' => true,
	'mobile-width'  => 740,
	'tablet-width'  => 980,
	'inline-styles' => false,
);
$options  = static function ( $current ) use ( &$config ) {
	return $config + $current;
};
$settings = Settings::single();
$modern   = static function () {
	return 'modern';
};
add_filter( 'siteorigin_css_mode', $modern );
add_filter( 'siteorigin_panels_settings', $options, 100 );
$settings->clear_cache();
$style = array(
	'background_image_alt'                 => 'Green & gold hillside',
	'background_image_attachment_fallback' => home_url( '/test.jpg' ),
	'background_display'                   => 'fixed',
	'background_image_opacity'             => 5,
);
$data  = array(
	'grids'      => array(
		array(
			'cells' => 2,
			'style' => array(
				'gutter'             => '0',
				'mobile_cell_margin' => '0',
			) + $style,
		),
	),
	'grid_cells' => array(
		array(
			'grid'   => 0,
			'weight' => 1,
			'style'  => $style,
		),
		array(
			'grid'   => 0,
			'weight' => 3,
		),
	),
	'widgets'    => array(),
);
foreach ( array( 0, 1 ) as $ci ) {
	$data['widgets'][] = array(
		'text'        => 'Trail ' . $ci,
		'panels_info' => array(
			'grid'  => 0,
			'cell'  => $ci,
			'class' => 'WP_Widget_Text',
			'style' => $ci ? array() : $style + array(
				'tablet_margin' => '0',
				'mobile_margin' => '4px',
				'margin'        => '8px',
			),
		),
	);
}
$filter    = static function ( $content, $node, $custom ) {
	echo '<i class="extra-layer"></i>';
	return $content . '<span class="after-layer"></span>';
};
$indexes   = array();
$arguments = static function ( $css, $decor, $row, $ri, $cell, $ci, $widget, $wi, $layout, $id ) use ( &$indexes ) {
	$indexes[] = array( $ri, $ci, $wi, $id, $widget['text'], count( $row['cells'] ), $cell['weight'], count( $layout['widgets'] ) );
	return $css;
};
try {
	$renderer  = Plugin::renderer();
	$positions = array();
	$classes   = static function ( $tokens, $class, $instance, $position ) use ( &$positions ) {
		if ( $class === 'WP_Widget_Text' && ( $instance['panels_info'] ?? null ) === $position ) {
			$positions[] = $position['cell'];
		}
		return $tokens;
	};
	add_filter( 'siteorigin_panels_widget_classes', $classes, 10, 4 );
	try {
		$body = $renderer->render( 'coast', false, $data );
		$expect( $positions === array( 0, 1 ), 'Widget class callbacks receive the instance with its full placement and style.' );
	} finally {
		remove_filter( 'siteorigin_panels_widget_classes', $classes );
	}
	$expect( substr_count( $body, 'Green &amp; gold hillside' ) === 3, 'Announce each background once.' );
	$expect( strpos( $body, 'panel-background-overlay' ) === false, 'The image alone needs no additional overlay element.' );
	add_filter( 'siteorigin_panels_overlay_content', $filter, 10, 3 );
	$withLayers = $renderer->render( 'coast', false, $data );
	$expect( substr_count( $withLayers, 'class="panel-background-overlay" aria-hidden="true"><i class="extra-layer"></i><span class="after-layer"></span></div>' ) === 3, 'Printed and returned overlay content stays inside the layer.' );
	remove_filter( 'siteorigin_panels_overlay_content', $filter );
	$expect( Styles::single()->maybe_add_background_alt( 'same', array( 'style' => array( 'background_image_alt' => 'No image' ) ) ) === 'same', 'Ignore descriptions for missing images.' );
	add_filter( 'siteorigin_panels_css_widget_css', $arguments, 19, 10 );
	$css = $renderer->generate_css( 'coast', $data );
	remove_filter( 'siteorigin_panels_css_widget_css', $arguments, 19 );
	$expect( $indexes === array( array( 0, -1, 0, 'coast', 'Trail 0', 2, 1.0, 2 ), array( 0, 0, 0, 'coast', 'Trail 1', 2, 3.0, 2 ) ), 'Keep historical widget callback argument order and offsets.' );
	foreach ( array( '--so-opacity:0.05', '--so-row-gap:0', '25% - 0px', 'background-attachment:fixed', 'background-attachment:scroll', '(max-width:980px) and (min-width:741px)', '#panel-coast-0-0-0{margin:0}', '#panel-coast-0-0-0{margin:4px}', '#panel-coast-0-0-0{margin:8px}' ) as $item ) {
		$expect( strpos( $css, $item ) !== false, 'Missing rule ' . $item );
	}
	// The same layout may be rendered more than once by a theme with
	// different spacing filters. Only unchanged defaults are reusable.
	$plain = $data;
	unset( $plain['grids'][0]['style'] );
	$config['margin-sides']       = 19;
	$config['mobile-cell-margin'] = '1.25rem';
	$settings->clear_cache();
	$spacings = array();
	$gap      = static function ( $value ) use ( &$spacings ) {
		$spacings[] = $value;
		return count( $spacings ) === 1 ? 0 : $value;
	};
	$mobile   = static function ( $value ) use ( &$spacings ) {
		$spacings[] = $value;
		return count( $spacings ) === 2 ? 7 : $value;
	};
	add_filter( 'siteorigin_panels_css_row_gutter', $gap, 101 );
	add_filter( 'siteorigin_panels_css_cell_mobile_margin_bottom', $mobile, 101 );
	try {
		$custom = $renderer->generate_css( 'headland', $plain );
		$normal = $renderer->generate_css( 'headland', $plain );
		$expect( array( '19px', '1.25rem', '19px', '1.25rem' ) === $spacings, 'Pass normalized defaults to both filters on each render.' );
		$expect( false !== strpos( $custom, '--so-gap:0px' ) && false !== strpos( $custom, '--so-row-gap:7px' ), 'Resolve both integer and zero overrides.' );
		$expect( false !== strpos( $normal, '--so-gap:19px' ) && false !== strpos( $normal, '--so-row-gap:1.25rem' ), 'Restore the configured defaults on the next render.' );
	} finally {
		remove_filter( 'siteorigin_panels_css_row_gutter', $gap, 101 );
		remove_filter( 'siteorigin_panels_css_cell_mobile_margin_bottom', $mobile, 101 );
	}
	$config['responsive'] = false;
	$settings->clear_cache();
	$expect( strpos( $renderer->generate_css( 'coast', $data ), '@media' ) === false, 'Responsive layout disabled.' );
	if ( defined( 'SITEORIGIN_PREMIUM_VERSION' ) ) {
		$context = array(
			'style' => array(
				'video_background_fallback'  => home_url( '/demo.mp4' ),
				'video_background_opacity'   => 76,
				'video_background_play_once' => 1,
			),
		);
		if ( apply_filters( 'siteorigin_panels_overlay', false, $context ) ) {
			$video = Html::capture(
				static function () use ( $context ) {
					echo apply_filters( 'siteorigin_panels_inside_row_before', '', $context );
				}
			);
			// Premium 2 adds accessibility attributes and a cover class to the same wrapper.
			$dom = new DOMDocument();
			$dom->loadHTML( '<body>' . $video . '</body>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
			$xpath  = new DOMXPath( $dom );
			$layers = $xpath->query( '/html/body/div[@class="panel-background-overlay"][@aria-hidden="true"]/div[contains(concat(" ",normalize-space(@class)," ")," so-premium-video-background ")]/video/source' );
			$expect( 1 === $layers->length && 1 === $dom->getElementsByTagName( 'video' )->length && home_url( '/demo.mp4' ) === $layers->item( 0 )->getAttribute( 'src' ), 'Premium must render exactly one video inside the overlay.' );
		}
	}
} finally {
	remove_filter( 'siteorigin_panels_overlay_content', $filter );
	remove_filter( 'siteorigin_panels_css_widget_css', $arguments, 19 );
	remove_filter( 'siteorigin_panels_settings', $options, 100 );
	remove_filter( 'siteorigin_css_mode', $modern );
	$settings->clear_cache();
}
WP_CLI::success( "$checks layout styling checks passed." );
