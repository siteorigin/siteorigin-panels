<?php
/** Render a complete document in memory using only the installed plugin's front CSS. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || wp_get_environment_type() !== 'local' || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use an isolated local WordPress site.' );
}

$mode    = $args[0] ?? 'standard';
$inStyle = strpos( $mode, 'inline' ) !== false;
$oldGrid = strpos( $mode, 'legacy' ) !== false;
$rtl     = strpos( $mode, 'rtl' ) !== false;
add_filter(
	'siteorigin_css_mode',
	static function () use ( $mode ) {
		return strpos( $mode, 'classic' ) !== false ? 'legacy' : 'modern';
	}
);
$GLOBALS['wp_locale']->text_direction = $rtl ? 'rtl' : 'ltr';
$overrides                            = array(
	'tablet-layout'      => true,
	'mobile-width'       => 600,
	'tablet-width'       => 960,
	'responsive'         => strpos( $mode, 'static' ) === false,
	'margin-bottom'      => 29,
	'margin-sides'       => 24,
	'inline-styles'      => $inStyle,
	'legacy-layout'      => $oldGrid ? 'always' : 'never',
	'mobile-cell-margin' => 17,
);
add_filter(
	'siteorigin_panels_settings',
	static function ( $settings ) use ( $overrides ) {
		return $overrides + $settings;
	},
	100
);
SiteOrigin_Panels_Settings::single()->clear_cache();

$data  = array(
	'grids' => array(
		array(
			'cells' => 3,
			'style' => array(
				'gutter'               => strpos( $mode, 'zero' ) !== false ? '0' : '18px',
				'padding'              => '20px',
				'tablet_padding'       => '12px',
				'mobile_padding'       => '4px',
				'bottom_margin'        => '47px',
				'tablet_bottom_margin' => '36px',
				'mobile_bottom_margin' => '21px',
				'mobile_cell_margin'   => '23px',
				'collapse_order'       => $rtl ? '' : 'right-top',
			),
		),
		array(
			'cells' => 2,
			'style' => array( 'collapse_behaviour' => 'no_collapse' ),
		),
		array(
			'cells' => 1,
			'style' => array( 'full_height' => true ),
		),
	),
);
$decor = array(
	'padding'        => '18px',
	'tablet_padding' => '9px',
	'mobile_padding' => '2px',
	'margin'         => '6px 3px 13px',
	'tablet_margin'  => '8px 5px 11px',
	'mobile_margin'  => strpos( $mode, 'zero' ) !== false ? '0' : '9px 1px 7px',
	'background'     => '#edf3ff',
	'heading_color'  => '#254570',
);
foreach ( array( array( 0.25, 0.25, 0.5 ), array( 0.4, 0.6 ), array( 1 ) ) as $ri => $weights ) {
	foreach ( $weights as $ci => $weight ) {
		$data['grid_cells'][] = array(
			'grid'   => $ri,
			'weight' => $weight,
		);
		$lead                 = ! $ri && ! $ci;
		foreach ( $lead ? array( $decor, array() ) : array( array() ) as $wi => $style ) {
			$data['widgets'][] = array(
				'panels_info' => array(
					'grid'  => $ri,
					'cell'  => $ci,
					'class' => 'WP_Widget_Text',
					'style' => $style,
				),
				'title'       => "Shore $ri $ci $wi",
				'text'        => 'Morning trail',
			);
		}
	}
}
if ( strpos( $mode, 'selectors' ) !== false ) {
	$defaults                   = array(
		'background_image_size' => 'full',
		'background_display'    => 'tile',
		'border_thickness'      => '3px',
		'box_shadow'            => false,
		'box_shadow_color'      => '#124466',
		'third_party'           => array( 'inactive' => true ),
	);
	$data['grids'][1]['style'] += $defaults;
	foreach ( array( 0, 1 ) as $column ) {
		$data['grid_cells'][ 3 + $column ]['style'] = $defaults + array(
			'link_color'       => '#116648',
			'link_color_hover' => '#414262',
		);
		$data['widgets'][ 4 + $column ]             = array(
			'panels_info' => array(
				'grid'  => 1,
				'cell'  => $column,
				'class' => 'WP_Widget_Custom_HTML',
				'style' => $defaults,
			),
			'content'     => '<a href="#bay">View the bay</a>',
		);
	}
	$data['widgets'][5]['panels_info']['style'] += array(
		'link_color'       => '#742055',
		'link_color_hover' => '#883C18',
	);
}
if ( strpos( $mode, 'no-gap' ) !== false ) {
	add_filter( 'siteorigin_panels_css_cell_margin_bottom', '__return_false' );
	$data['widgets'][0]['panels_info']['style'] = array();
}
if ( strpos( $mode, 'boxes' ) !== false ) {
	$data['grid_cells'][0]['style']             = array(
		'padding'          => '5px',
		'border_color'     => '#000',
		'border_thickness' => '2px',
	);
	$data['widgets'][0]['panels_info']['style'] = array( 'margin' => '0' );
	$data['widgets'][1]['panels_info']['style'] = array( 'margin' => '0px' );
}
if ( strpos( $mode, 'addons' ) !== false ) {
	add_filter(
		'siteorigin_panels_css_widget_css',
		static function ( $css, $style ) {
			if ( isset( $style['heading_color'] ) ) {
				$css['border-left'] = '3px solid #000';
			}
			return $css;
		},
		20,
		2
	);
	add_filter(
		'siteorigin_panels_css_cell_mobile_margin_bottom',
		static function ( $space, $cell, $index ) {
			return $index === 2 ? '31px' : $space;
		},
		20,
		3
	);
	add_filter(
		'siteorigin_panels_css_tablet_mobile_margin',
		static function ( $margin ) {
			return $margin ? '7px' : $margin;
		},
		20
	);
	add_filter(
		'siteorigin_panels_css_widget_mobile_margin',
		static function ( $margin ) {
			return $margin ? '4px' : $margin;
		},
		20
	);
	add_filter(
		'siteorigin_panels_css_cell_last_margin_bottom',
		static function () {
			return '2px';
		}
	);
	add_filter(
		'siteorigin_panels_row_style_full_height',
		static function () {
			return '75vh';
		}
	);
	$data['grids'][2]['style']['demo_overlay'] = true;
	add_filter(
		'siteorigin_panels_overlay',
		static function ( $enabled, $context ) {
			return $enabled || ! empty( $context['style']['demo_overlay'] );
		},
		20,
		2
	);
	add_filter(
		'siteorigin_panels_overlay_content',
		static function ( $content, $context, $enabled ) {
			return $enabled ? $content . '<span class="shore-backdrop">Fog</span>' : $content;
		},
		20,
		3
	);
}
$html = SiteOrigin_Panels::renderer()->render( 317, false, $data );
$css  = SiteOrigin_Panels::renderer()->generate_css( 317, $data );
echo '<!doctype html><html data-php-major="', (int) PHP_MAJOR_VERSION, '" dir="', $rtl ? 'rtl' : 'ltr', '"><head><meta charset="utf-8"><title>Coast</title>',
	'<link rel="stylesheet" href="', esc_url( SiteOrigin_Panels::front_css_url() ), '">',
	'<style>html,body,h3,p{margin:0}body{font:16px/20px sans-serif;box-sizing:border-box;padding:30px}',
	$css, '</style></head><body>', $html, '</body></html>';
