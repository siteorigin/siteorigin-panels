<?php
/** Make the same nested documents through Page Builder and the registered block on a local site. */
use SiteOrigin\Panels\Settings;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || wp_get_environment_type() !== 'local' || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use an isolated local WordPress site.' );
}

$wrap   = static function ( $stretch, $child ) {
	$widget                = is_array( $child ) ? array( 'panels_data' => $child ) : array( 'text' => $child );
	$widget['panels_info'] = array(
		'class' => is_array( $child ) ? 'SiteOrigin_Panels_Widgets_Layout' : 'WP_Widget_Text',
		'grid'  => 0,
		'cell'  => 0,
		'id'    => 0,
	);
	$style                 = array( 'row_stretch' => $stretch );
	if ( $stretch ) {
		$style['background'] = '#d6efdf';
	}
	return array(
		'grids'      => array(
			array(
				'cells' => 1,
				'style' => $style,
			),
		),
		'grid_cells' => array(
			array(
				'grid'   => 0,
				'weight' => 1,
			),
		),
		'widgets'    => array( $widget ),
	);
};
$mode   = '';
$target = '';
add_filter( 'siteorigin_panels_container_settings', '__return_empty_array', PHP_INT_MAX );
add_filter(
	'siteorigin_panels_full_width_container',
	static function () use ( &$target ) {
		return $target;
	},
	PHP_INT_MAX
);
add_filter(
	'siteorigin_css_mode',
	static function () use ( &$mode ) {
		return strpos( $mode, 'classic' ) === 0 ? 'legacy' : 'modern';
	}
);
add_filter(
	'siteorigin_panels_settings',
	static function ( $settings ) use ( &$mode ) {
		$settings['legacy-layout'] = strpos( $mode, 'float' ) !== false ? 'always' : 'never';
		return $settings;
	},
	100
);

$visible   = '';
$contained = '';
foreach ( array( 'classic', 'classic-float', 'modern', 'modern-float' ) as $mode ) {
	Settings::single()->clear_cache();
	foreach ( array( 'expanded', 'plain', 'tab', 'inset' ) as $scenario ) {
		$target = $scenario === 'inset' ? '#local-width' : 'body';
		$outer  = $scenario === 'plain' ? '' : 'full-stretched';
		$middle = $scenario === 'tab' ? 'full-width-stretch' : 'full';
		$layout = $wrap( $outer, $wrap( $middle, $wrap( 'full-width-stretch', 'Inlet' ) ) );
		$id     = $mode . '-' . $scenario;
		$attrs  = array(
			'panelsData' => $layout,
			'builder_id' => $id,
		);
		$body   = in_array( $scenario, array( 'tab', 'plain' ), true )
			? do_blocks( '<!-- wp:siteorigin-panels/layout-block ' . serialize_block_attributes( $attrs ) . ' /-->' )
			: siteorigin_panels_render( $id, true, $layout );
		$box    = '<article id="' . esc_attr( $id ) . '"' . ( 'tab' === $scenario ? ' hidden' : '' ) . '>' . $body . '</article>';
		if ( 'inset' === $scenario ) {
			$contained .= $box;
		} else {
			$visible .= $box;
		}
	}
}
$assets = dirname( SITEORIGIN_PANELS_BASE_FILE ) . '/assets/';
echo wp_json_encode(
	array(
		'html'   => $visible . '<section id="local-width">' . $contained . '</section>',
		'css'    => file_get_contents( $assets . 'front.css' ) . SiteOrigin_Panels::renderer()->pending_css(),
		'script' => file_get_contents( $assets . 'front.js' ),
	)
);
