<?php
/** Simulate active widget options only in this local CLI process. */
use SiteOrigin\Panels\Html;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || wp_get_environment_type() !== 'local' || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use an isolated local WordPress site.' );
}

$GLOBALS['post'] = null;
$builder         = SiteOrigin_Panels::single();
$handler         = array( $builder, 'strip_before_js_without_front_styles' );
$reads           = 0;
$areas           = array();
$blocks          = array(
	1 => '<!-- wp:paragraph --><p>Rocks</p><!-- /wp:paragraph -->',
	2 => '<!-- wp:group --><!-- wp:legacy-widget {"idBase":"siteorigin-panels-builder"} /--><!-- /wp:group -->',
	3 => '<!-- wp:legacy-widget {"id":"siteorigin-panels-builder-72"} /-->',
	4 => '<!-- wp:legacy-widget {"id":"custom_html-1"} /-->',
	5 => "<!-- wp:group -->\n<!--\twp:siteorigin-panels/layout-block {} /-->\n<!-- /wp:group -->",
	6 => '<!-- wp:siteorigin-panels/layout-block-other /-->',
	7 => array(),
	9 => '<!-- wp:legacy-widget {"id":"siteorigin-panels-builder-other-7"} /-->',
);
add_filter(
	'sidebars_widgets',
	static function () use ( &$areas ) {
		return $areas;
	},
	PHP_INT_MAX
);
add_filter(
	'pre_option_widget_block',
	static function () use ( &$reads, $blocks ) {
		++$reads;
		return array_map(
			static function ( $content ) {
				return array( 'content' => $content );
			},
			$blocks
		);
	}
);
$widget_id = 'siteorigin-panels-builder-72';
$checks    = array();
foreach (
	array(
		'plain'       => array( 'main' => array( 'text-2' ) ),
		'inactive'    => array( 'wp_inactive_widgets' => array( $widget_id, 'block-5' ) ),
		'orphaned'    => array( 'orphaned_widgets_1' => array( 'block-3', $widget_id ) ),
		'unrelated'   => array( 'main' => array( 'block-1', 'block-4', 'block-6', 'block-7', 'block-8', 'block-9' ) ),
		'legacyBase'  => array( 'main' => array( 'block-2' ) ),
		'legacyId'    => array( 'main' => array( 'block-3' ) ),
		'layoutBlock' => array( 'main' => array( 'block-1', 'block-5' ) ),
		'classic'     => array( 'test-tides' => array( $widget_id ) ),
	) as $label => $areas
) {
	remove_action( 'wp_footer', $handler, 99 );
	$reads            = 0;
	$tokens           = $builder->body_class( array() );
	$checks[ $label ] = array(
		count( array_keys( $tokens, 'siteorigin-panels-before-js', true ) ),
		in_array( 'siteorigin-panels', $tokens, true ),
		has_action( 'wp_footer', $handler ),
		$reads,
	);
}
$without_rows = Html::capture( $handler );

add_filter( 'siteorigin_panels_container_settings', '__return_empty_array', PHP_INT_MAX );
add_filter(
	'siteorigin_panels_full_width_container',
	static function () {
		return 'body';
	},
	PHP_INT_MAX
);
register_sidebar(
	array(
		'id'            => 'test-tides',
		'name'          => 'Tides',
		'before_widget' => '<section>',
		'after_widget'  => '</section>',
	)
);
$doc = array(
	'grids'      => array(),
	'grid_cells' => array(),
	'widgets'    => array(),
);
foreach ( array( 'full', 'full-width-stretch' ) as $grid => $mode ) {
	$doc['grids'][]      = array(
		'cells' => 1,
		'style' => array(
			'row_stretch' => $mode,
			'background'  => '#99d8f7',
		),
	);
	$doc['grid_cells'][] = array(
		'grid'   => $grid,
		'weight' => 1,
	);
	$doc['widgets'][]    = array(
		'content'     => '<a href="#tides">Tide table</a>',
		'panels_info' => array(
			'class' => 'WP_Widget_Custom_HTML',
			'grid'  => $grid,
			'cell'  => 0,
		),
	);
}
$widget = new SiteOrigin_Panels_Widgets_Layout();
add_filter(
	'pre_option_' . $widget->option_name,
	static function () use ( $doc ) {
		return array(
			72             => array( 'panels_data' => $doc ),
			'_multiwidget' => 1,
		);
	}
);
$widget->_set( 72 );
$widget->_register_one( 72 );
$html   = Html::capture(
	static function () {
		dynamic_sidebar( 'test-tides' );
	}
);
$assets = dirname( SITEORIGIN_PANELS_BASE_FILE ) . '/assets/';
echo wp_json_encode(
	array(
		'checks'  => $checks,
		'classes' => implode( ' ', $tokens ),
		'html'    => $html,
		'css'     => file_get_contents( $assets . 'front.css' ) . SiteOrigin_Panels::renderer()->pending_css(),
		'script'  => file_get_contents( $assets . 'front.js' ),
		'active'  => wp_script_is( 'siteorigin-panels-front', 'enqueued' ),
		'cleanup' => Html::capture( $handler ),
		'unused'  => $without_rows,
	)
);
