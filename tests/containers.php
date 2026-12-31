<?php
/** A theme's content width can differ from the width of an archive result. */
use SiteOrigin\Panels\Renderer;
use SiteOrigin\Panels\Shop;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'This test requires a local site and an administrator.' );
}
$checks = 0;
$expect = static function ( $condition, $details ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( $details );
	}
	++$checks;
};
$doc    = array(
	'grids'      => array(
		array(
			'cells' => 2,
			'style' => array( 'row_stretch' => 'full' ),
		),
		array(
			'cells' => 1,
			'style' => array( 'row_stretch' => 'full-width-stretch' ),
		),
		array( 'cells' => 1 ),
		array(
			'cells' => 1,
			'style' => array( 'padding' => '12px' ),
		),
	),
	'grid_cells' => array(),
	'widgets'    => array(),
);
foreach ( $doc['grids'] as $row => $grid ) {
	for ( $col = 0; $col < $grid['cells']; $col++ ) {
		$doc['grid_cells'][] = array(
			'grid'   => $row,
			'weight' => 1 / $grid['cells'],
		);
		$doc['widgets'][]    = array(
			'panels_info' => array(
				'class' => 'WP_Widget_Text',
				'grid'  => $row,
				'cell'  => $col,
			),
			'text'        => "Sample $row $col",
		);
	}
}
$plain = $doc;
unset( $plain['grids'][0]['style'], $plain['grids'][1]['style'] );
$selector            = static function () {
	return '.site > .container';
};
$width               = static function () {
	return '960px';
};
$original            = $GLOBALS['wp_query'];
$GLOBALS['wp_query'] = new WP_Query();
add_filter( 'siteorigin_panels_theme_container_selector', $selector );
add_filter( 'siteorigin_panels_theme_container_width', $width );
$render = new Renderer();
try {
	$query             = $GLOBALS['wp_query'];
	$query->is_archive = true;
	$rule              = '.site > .container{width:auto;max-width:none';
	$has               = static function ( $css ) use ( $rule ) {
		return strpos( $css, $rule ) !== false;
	};
	if ( getenv( 'SO_TEST_WIDTH' ) === 'theme-owns' ) {
		define( 'siteorigin_css_override', true ); // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ConstantNotUpperCase -- Public theme contract dating to Page Builder 2.
		$query->is_singular = true;
		$expect( strpos( $render->generate_css( 21, $doc ), '--so-theme-width' ) === false, 'A theme claimed responsibility for the override.' );
		$expect( strpos( $render->render( 21, false, $doc ), 'so-panels-full-wrapper' ) === false, 'The wrapper must follow the theme opt-out.' );
		WP_CLI::success( "$checks theme opt-out checks passed." );
		return;
	}
	$archive = $render->generate_css( 21, $doc );
	$expect( ! $has( $archive ) && strpos( $archive, '--so-theme-width:960px' ) !== false, 'An archive result changed the page container.' );
	$expect( ! defined( 'siteorigin_css_override' ), 'An archive result set the legacy constant.' );
	$render->enter_widget_area();
	$render->enter_widget_area();
	$render->leave_widget_area();
	$sidebar = $render->generate_css( 21, $doc );
	$expect( strpos( $render->render( 21, false, $doc ), 'data-so-widget-area="1"' ) !== false, 'The remaining widget area was lost.' );
	$expect( $has( $sidebar ) && defined( 'siteorigin_css_override' ), 'Widget area did not own its container.' );
	$expect( strpos( $sidebar, '&gt;' ) === false && strpos( $sidebar, 'padding-inline:0' ) !== false, 'Theme child selector or logical spacing was lost.' );
	$expect( ! $has( $render->generate_css( 22, $plain ) ), 'Stretch state leaked to a subsequent layout.' );
	$render->leave_widget_area();
	$render->leave_widget_area();
	$expect( strpos( $render->render( 21, false, $doc ), 'data-so-widget-area=' ) === false, 'Widget area status leaked to ordinary pages.' );
	$expect( $archive === $render->generate_css( 21, $doc ), 'Widget area depth was not reset.' );
	$expect( $has( $render->generate_css( 'home', $doc ) ), 'The historic home layout lost its width on the posts page.' );
	$query->is_archive  = false;
	$query->is_singular = true;
	$expect( $has( $render->generate_css( 22, $doc ) ) && $has( $render->generate_css( 23, $doc ) ), 'Discarding generated CSS affected a later page.' );
	$frame = $render->render( 24, false, $doc );
	$expect( substr_count( $frame, 'so-panels-full-wrapper' ) === 1 && strpos( $frame, 'so-panels-css-width' ) !== false, 'Only the constrained full row should gain a width wrapper.' );
	foreach ( array( 'full-stretched', 'full-stretched-padded', 'full', 'full-width-stretch' ) as $stretch ) {
		$empty                      = $plain;
		$empty['grids'][0]['style'] = array( 'row_stretch' => $stretch );
		$expect(
			$has(
				$render->generate_css(
					26,
					$empty,
					array(
						array(
							'style' => $empty['grids'][0]['style'],
							'cells' => array(),
						),
					)
				)
			),
			'Empty stretch lost its width.'
		);
	}
	$theme = $render->generate_css( 24, $doc );
	remove_filter( 'siteorigin_panels_theme_container_selector', $selector );
	remove_filter( 'siteorigin_panels_theme_container_width', $width );
	$expect( strpos( $render->generate_css( 21, $doc ), '--so-theme-width' ) === false, 'Inactive theme kept its CSS.' );
	$expect( ! Shop::is_shop_description_context() && Shop::single()->generate_shop_content( 'Terms' ) === 'Terms', 'Ordinary formatted content was replaced.' );
	if ( getenv( 'SO_TEST_WIDTH' ) === 'browser' ) {
		$paint                       = $doc;
		$paint['grids'][0]['style'] += array(
			'background' => '#dff8fa',
			'padding'    => '8px 16px',
		);
		$paint['grids'][1]['style'] += array(
			'background' => 'rgba(210,42,0,0.6)',
			'padding'    => '6px 9px',
		);
		$paint['grids'][2]['style']  = array(
			'row_stretch'                          => 'full-width-stretch',
			'background_image_attachment_fallback' => home_url( '/testing/coast.png' ),
			'background_display'                   => 'tile',
			'padding'                              => '12px 15px',
		);
		$paint['grids'][3]['style'] += array(
			'row_stretch'  => 'full',
			'border_color' => '#144543',
			'background'   => '#b5d4c2',
		);
		$classic                     = static function () {
			return 'legacy';
		};
		add_filter( 'siteorigin_css_mode', $classic );
		try {
			$coast                      = $doc;
			$coast['grids'][1]['style'] = array(
				'row_stretch' => 'full-stretched',
				'padding'     => '18px',
			);
			$coast['grids'][2]['style'] = array(
				'row_stretch'    => 'full',
				'padding'        => '9px 13px 15px 23px',
				'mobile_padding' => '3px 7px 5px',
			);
			$spacing                    = $render->render( 29, false, $coast );
			$rules                      = $render->generate_css( 29, $coast );
			$painted                    = $render->render( 27, false, $paint );
			$fills                      = $render->generate_css( 27, $paint );
			$render->enter_widget_area();
			try {
				$widget = $render->render( 28, false, $paint );
				$fills .= $render->generate_css( 28, $paint );
			} finally {
				$render->leave_widget_area();
			}
		} finally {
			remove_filter( 'siteorigin_css_mode', $classic );
		}
		echo wp_json_encode(
			array(
				'theme'    => $frame,
				'css'      => $theme,
				'standard' => $render->render( 25, false, $doc ),
				'sheet'    => $render->generate_css( 25, $doc ),
				'painted'  => $painted,
				'widget'   => $widget,
				'fills'    => $fills,
				'spacing'  => $spacing,
				'rules'    => $rules,
			)
		);
	} else {
		WP_CLI::success( "$checks theme container checks passed." );
	}
} finally {
	$GLOBALS['wp_query'] = $original;
	remove_filter( 'siteorigin_panels_theme_container_selector', $selector );
	remove_filter( 'siteorigin_panels_theme_container_width', $width );
}
