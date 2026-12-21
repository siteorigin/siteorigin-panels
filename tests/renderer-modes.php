<?php
/** Exercise the public renderer API and the historic browser thresholds, independently of the theme. */
use SiteOrigin\Panels\LegacyRenderer;
use SiteOrigin\Panels\Plugin;
use SiteOrigin\Panels\Renderer;
use SiteOrigin\Panels\Settings;
use SiteOrigin\Panels\StyleFields;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a local administrator test account.' );
}
$checks = 0;
$expect = static function ( $ok, $note ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $note );
	}
	++$checks;
};
$before = $_SERVER['HTTP_USER_AGENT'] ?? null;
$mode   = 'auto';
$config = static function ( $settings ) use ( &$mode ) {
	$settings['legacy-layout'] = $mode;
	return $settings;
};
add_filter( 'siteorigin_panels_settings', $config, 100 );
Settings::single()->clear_cache();
$render             = Renderer::single();
$css                = $render->inline_css;
$render->inline_css = array();
$appearance         = 'modern';
$pick               = static function () use ( &$appearance ) {
	return $appearance;
};
add_filter( 'siteorigin_css_mode', $pick );
try {
	$automatic = array(
		'Mozilla/5.0 Trident/7.0 rv:11.0'      => true,
		'Mozilla/5.0 Trident/8.0'              => false,
		'chrome/25.1 Safari/537.1'             => true,
		'Chrome/26 Safari/537'                 => false,
		'Firefox/21.0'                         => true,
		'Firefox/22.1'                         => false,
		'Version/6.2 (Macintosh) Safari/999.2' => true,
		'Version/7.0 Safari/535'               => false,
		'Version/5.1'                          => false,
		'Chrome/121.0.0.0 Safari/537.36'       => false,
		''                                     => false,
	);
	foreach ( $automatic as $ua => $legacy ) {
		$_SERVER['HTTP_USER_AGENT'] = $ua;
		$expect( SiteOrigin_Panels::is_legacy_browser() === $legacy, 'Engine threshold ' . $ua );
		$expect( ( SiteOrigin_Panels::renderer() instanceof SiteOrigin_Panels_Renderer_Legacy ) === $legacy, 'Automatic choice ' . $ua );
	}
	$_SERVER['HTTP_USER_AGENT'] = 'Firefox/3.0';
	$mode                       = 'never';
	Settings::single()->clear_cache();
	$expect( Plugin::renderer() === $render, 'Explicit grid mode.' );
	$expect( isset( StyleFields::definitions( 'row' )['cell_alignment'] ), 'Expose alignment in grid mode.' );
	$render->add_inline_css( 'north', '.north{color:green}' );
	$mode                       = 'always';
	$_SERVER['HTTP_USER_AGENT'] = 'Firefox/210.1';
	Settings::single()->clear_cache();
	$floats = Plugin::renderer();
	$expect( $floats instanceof LegacyRenderer && $floats === SiteOrigin_Panels_Renderer_Legacy::single(), 'Explicit float mode.' );
	$expect( ! isset( StyleFields::definitions( 'row' )['cell_alignment'] ) && ! isset( StyleFields::definitions( 'cell' )['vertical_alignment'] ), 'Do not offer unsupported alignments.' );
	$floats->add_inline_css( 'south', '.south{color:blue}' );
	$expect( $floats->pending_css() === $render->pending_css(), 'One stylesheet per request.' );
	$delivery = $render->print_inline_css( true );
	$expect( substr_count( $delivery, '.north{' ) === 1 && substr_count( $delivery, '.south{' ) === 1 && $floats->pending_css() === '', 'Each layout reaches the page once.' );
	$doc  = array(
		'grids'      => array(
			array(
				'cells' => 2,
				'style' => array(
					'gutter'         => '1.5em',
					'collapse_order' => 'right-top',
				),
			),
		),
		'grid_cells' => array(
			array(
				'grid'   => 0,
				'weight' => .4,
			),
			array(
				'grid'   => 0,
				'weight' => .6,
			),
		),
		'widgets'    => array(),
	);
	$html = $floats->render( 'historic', false, $doc );
	$expect( strpos( $html, 'pgc-historic-0-1' ) < strpos( $html, 'pgc-historic-0-0' ), 'Reverse the source order, retaining cell IDs.' );
	$rules = siteorigin_panels_generate_css( 'historic', $doc );
	$expect( strpos( $rules, 'padding-left:0.75em' ) !== false && strpos( $rules, 'width:60%' ) !== false && strpos( $rules, '--so-tracks' ) === false, 'Floats use explicit dimensions.' );
	$expect( strpos( $render->generate_css( 'modern', $doc ), '--so-tracks' ) !== false, 'Directly requesting a grid is independent of the selected renderer.' );
	$appearance = 'legacy';
	$expect( strpos( $render->render( 'flex', false, $doc ), 'data-so-layout="classic"' ) !== false, 'Classic opts into flex rows.' );
	$flex = $render->generate_css( 'flex', $doc );
	$expect( strpos( $flex, 'width:60%' ) !== false && strpos( $flex, 'column-reverse' ) !== false && strpos( $flex, '--so-tracks' ) === false, 'Classic uses flex widths and reversed stacking.' );
	$old = $floats->generate_css( 'historic', $doc );
	$expect( Plugin::renderer() === $floats && strpos( $old, 'float:right' ) !== false && strpos( $old, 'width:60%' ) !== false && strpos( $old, 'padding-left:0.75em' ) !== false, 'Both preferences retain explicit floats and the saved proportions.' );
	$expect( strpos( $old, '--so-tracks' ) === false && strpos( $old, 'column-reverse' ) === false && strpos( $old, '#pl-historic .so-panel:last-child' ) !== false, 'Classic float layouts retain their own widget spacing.' );
} finally {
	remove_filter( 'siteorigin_css_mode', $pick );
	if ( $before === null ) {
		unset( $_SERVER['HTTP_USER_AGENT'] );
	} else {
		$_SERVER['HTTP_USER_AGENT'] = $before;
	}
	$render->inline_css = $css;
	remove_filter( 'siteorigin_panels_settings', $config, 100 );
	Settings::single()->clear_cache();
}
WP_CLI::success( "$checks renderer selection checks passed." );
