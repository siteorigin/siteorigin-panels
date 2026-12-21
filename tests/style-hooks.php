<?php
/** Check the public styling API, including themes with no saved design fields. */
use SiteOrigin\Panels\Css;
use SiteOrigin\Panels\Plugin;
use SiteOrigin\Panels\Settings;
use SiteOrigin\Panels\StyleFields;
use SiteOrigin\Panels\Styles;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a disposable administrator fixture.' );
}
$checks   = 0;
$expect   = static function ( $result, $why ) use ( &$checks ) {
	if ( ! $result ) {
		throw new RuntimeException( $why );
	}
	++$checks;
};
$config   = array(
	'inline-styles' => false,
	'responsive'    => true,
	'tablet-layout' => true,
	'tablet-width'  => 991,
	'mobile-width'  => 671,
);
$settings = static function ( $values ) use ( &$config ) {
	return $config + $values;
};
$doc      = array(
	'grids'      => array( array( 'cells' => 1 ) ),
	'grid_cells' => array(
		array(
			'grid'   => 0,
			'weight' => 1,
		),
	),
	'widgets'    => array(
		array(
			'text'        => 'Empty style example',
			'panels_info' => array(
				'class' => 'WP_Widget_Text',
				'grid'  => 0,
				'cell'  => 0,
			),
		),
	),
);
$owner    = Styles::single();
$types    = array( 'row', 'cell', 'widget' );
$renderer = Plugin::renderer();
add_filter( 'siteorigin_panels_settings', $settings, 100 );
Settings::single()->clear_cache();
try {
	foreach ( $types as $type ) {
		$base = 'siteorigin_panels_' . $type . '_style_';
		$expect( has_filter( $base . 'fields', array( $owner, $type . '_style_fields' ) ) === 10, 'Field callback is removable for ' . $type );
		foreach ( array( 'attributes', 'css', 'tablet_css', 'mobile_css' ) as $stage ) {
			$expect( has_filter( $base . $stage, array( $owner, 'general_style_' . $stage ) ) === 10, "Original $type $stage callback" );
		}
		$common = SiteOrigin_Panels_Styles::get_general_style_fields( $type, 'Section' );
		$expect( $common['id']['name'] === 'Section ID' && $common['class']['name'] === 'Section Class' && $common[ $type . '_css' ]['type'] === 'code', "Theme-defined $type labels" );
		$expect( isset( $common['tablet_padding'] ) && isset( $common['mobile_margin'], $common['tablet_margin'] ) === ( $type === 'widget' ), 'Widget margins and tablet padding' );
		$expect( isset( $common['full_height'] ) === ( $type === 'row' ) && ! isset( $common['heading_color'] ), 'Only shared fields plus the row height.' );
		foreach ( array( 'css', 'tablet_css', 'mobile_css' ) as $stage ) {
			$hook      = $base . $stage;
			$property  = '--so-test-' . $type;
			$extension = static function ( $rules, $style ) use ( $property ) {
				if ( empty( $style['class'] ) ) {
					$rules[ $property ] = '3px';
				}
				return $rules;
			};
			add_filter( $hook, $extension, 12, 2 );
			try {
				$page = $renderer->render( 860, false, $doc );
				$css  = $renderer->generate_css( 860, $doc );
				$expect( substr_count( $page, 'panel-' . $type . '-style-for-860-' ) === 1, "No HTML target for $type $stage" );
				$expect( substr_count( $css, $property . ':3px' ) === 1 && strpos( $css, '.panel-' . $type . '-style' ) !== false, "One compiled rule for $type $stage" );
			} finally {
				remove_filter( $hook, $extension, 12 );
			}
		}
	}
	$generic = static function ( $css ) {
		$css['color'] = '#123987';
		return $css;
	};
	add_filter( 'siteorigin_panels_general_style_mobile_css', $generic );
	try {
		$html = $renderer->render( 861, false, $doc );
		$expect( substr_count( $html, '-style-for-861-' ) === 3, 'A general filter alone requires all three style containers.' );
	} finally {
		remove_filter( 'siteorigin_panels_general_style_mobile_css', $generic );
	}
	$callback                    = array( $owner, 'filter_css_object' );
	$styled                      = $doc;
	$styled['grids'][0]['style'] = array( 'background' => '#a49758' );
	$expect( has_filter( 'siteorigin_panels_css_object', $callback ) === 10, 'Main stylesheet callback.' );
	remove_filter( 'siteorigin_panels_css_object', $callback );
	try {
		$expect( strpos( $renderer->generate_css( 862, $styled ), '#a49758' ) === false, 'An extension can remove the default design rules.' );
	} finally {
		add_filter( 'siteorigin_panels_css_object', $callback, 10, 4 );
	}
	$expect( strpos( $renderer->generate_css( 862, $styled ), '#a49758' ) !== false, 'Default rules can be restored.' );
	$config['tablet-layout'] = false;
	$config['inline-styles'] = true;
	Settings::single()->clear_cache();
	$common = Styles::get_general_style_fields( 'widget', 'Widget' );
	$expect( ! isset( $common['tablet_margin'] ) && ! isset( $common['tablet_padding'] ) && isset( $common['mobile_margin'] ), 'Tablet controls respect the setting.' );
	$style = array(
		'border_color'     => '#112233',
		'border_thickness' => '1px 2px 0 4px',
		'margin'           => '6px',
		'padding'          => '3px',
	);
	$box   = Styles::wrapper( 'cell', $style, 'test' );
	$expect( strpos( $box, 'border-width:1px 2px 0 4px' ) !== false && strpos( $box, 'border-color:#112233' ) !== false && strpos( $box, 'border-style:solid' ) !== false, 'Use a single four-sided inline border.' );
	$expect( strpos( $box, 'margin:6px' ) !== false && strpos( $box, 'padding:3px' ) !== false, 'Inline column spacing.' );
	$expect( strpos( Styles::wrapper( 'widget', $style, 'test' ), 'margin:6px' ) === false, 'Widget margin belongs on the outer element only.' );
	$expect( ! isset( Styles::general_style_css( array(), $style )['border-color'] ), 'Avoid duplicate border output.' );
} finally {
	remove_filter( 'siteorigin_panels_settings', $settings, 100 );
	Settings::single()->clear_cache();
}
WP_CLI::success( "$checks public style API checks passed." );
