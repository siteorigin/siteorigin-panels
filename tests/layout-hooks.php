<?php
/** Classic callback identities and the distinction between early assets and explicit header styles. */
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Html;
use SiteOrigin\Panels\Plugin;
use SiteOrigin\Panels\Settings;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Run as a local administrator on a disposable site.' );
}

$checks      = 0;
$expect      = static function ( $ok, $details ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $details );
	}
	++$checks;
};
$block       = SiteOrigin_Panels_Compat_Layout_Block::single();
$register    = array( SiteOrigin_Panels_Styles::single(), 'register_scripts' );
$head        = array( $block, 'maybe_generate_layout_block_css' );
$validate    = array( $block, 'validate_post_data' );
$widgetBlock = array( $block, 'validate_widget_block_option' );
$expect( has_action( 'wp_enqueue_scripts', $register ) === 5, 'Missing front script registration callback.' );
$expect( has_action( 'wp_head', $head ) === 10, 'Layout header hook is not removable.' );
$expect( has_filter( 'wp_insert_post_data', $validate ) === 97 && has_filter( 'wp_insert_post_data', array( Blocks::class, 'post' ) ) === false, 'Save filters should reach one layout validator.' );
$expect( has_filter( 'pre_update_option_widget_block', $widgetBlock ) === 30 && has_filter( 'pre_update_option_widget_block', array( Blocks::class, 'widgetAreas' ) ) === false, 'The block widget validator should run once.' );
$old = array( 19 => array( 'content' => '<p>Original widget</p>' ) );
$expect( apply_filters( 'pre_update_option_widget_block', 'invalid', $old, 'widget_block' ) === $old, 'The block widget filter ignored the value WordPress supplied.' );
$expect( $block->validate_widget_block_option( 'invalid' ) === get_option( 'widget_block', array() ), 'A single-argument extension call lost its fallback.' );

$expect( Html::tokens( array( 'widget', ' featured  widget', "\t0  featured", "coast\flink\r\n", null, array(), false, 0 ) ) === 'widget featured 0 coast link', 'Filter classes changed order or gained duplicates.' );
$expect(
	Html::attributes(
		array(
			'id'         => 'cliff',
			'data-level' => 0,
			'class'      => array( 'group', 'dark group' ),
			'title'      => false,
		)
	) === ' id="cliff" data-level="0" class="group dark"',
	'Builder attributes did not keep their HTML representation.'
);
$widgetOutput = Html::capture(
	static function () use ( $expect ) {
		$pagination           = 7;
		$GLOBALS['multipage'] = &$pagination;
		$GLOBALS['numpages']  = null;
		unset( $GLOBALS['pages'] );
		$level = ob_get_level();
		try {
			Html::capture(
				static function () {
					$GLOBALS['multipage'] = 25;
					$GLOBALS['numpages']  = 13;
					$GLOBALS['pages']     = array( 'Nested' );
					ob_start();
					echo 'abandoned content';
					throw new RuntimeException( 'Nested widget stopped.' );
				}
			);
		} catch ( RuntimeException $failure ) {
			$expect( $failure->getMessage() === 'Nested widget stopped.' && ob_get_level() === $level, 'A nested widget left an extra buffer open.' );
		}
		$expect( $pagination === 7 && $GLOBALS['multipage'] === 7, 'A widget changed the outer loop through a reference.' );
		$expect( array_key_exists( 'numpages', $GLOBALS ) && $GLOBALS['numpages'] === null && ! array_key_exists( 'pages', $GLOBALS ), 'A widget confused absent and null loop globals.' );
		echo 'outer';
	}
);
$expect( $widgetOutput === 'outer', 'An interrupted widget wrote to the surrounding layout.' );

$doc                                    = array(
	'grids'      => array(
		array(
			'cells' => 1,
			'style' => array( 'background' => '#abc805' ),
		),
	),
	'grid_cells' => array(
		array(
			'grid'   => 0,
			'weight' => 1,
		),
	),
	'widgets'    => array(),
);
$make                                   = static function ( $doc, $name ) {
	return wp_insert_post(
		wp_slash(
			array(
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_title'   => 'Load ' . $name,
				'post_content' => serialize_block( Blocks::block( $doc, array( 'builder_id' => $name ) ) ),
			)
		)
	);
};
$id                                     = $make( $doc, 'gb_head_1' );
$doc['grids'][0]['style']['background'] = '#ee2333';
$other                                  = $make( $doc, 'gb_head_2' );
$original                               = $GLOBALS['post'] ?? null;
$query                                  = $GLOBALS['wp_query'];
$mode                                   = 'header';
$settings                               = static function ( $options ) use ( &$mode ) {
	$options['output-css-header'] = $mode;
	return $options;
};
$visited                                = array();
$observe                                = static function ( $sheet, $data, $key ) use ( &$visited ) {
	$visited[] = $key;
	return $sheet;
};
$early                                  = false;
$styles                                 = static function () use ( &$early ) {
	$early = wp_style_is( 'siteorigin-panels-front', 'enqueued' );
};
add_filter( 'siteorigin_panels_settings', $settings, 100 );
add_filter( 'siteorigin_panels_css_object', $observe, 100, 3 );
Settings::single()->clear_cache();

// Keep real plugin callbacks, excluding the theme and unrelated outputs
// such as canonical URLs and analytics on this command-line request.
$hooks = array();
foreach ( array( 'wp_enqueue_scripts', 'wp_head', 'wp_footer' ) as $action ) {
	$hooks[ $action ]                = $GLOBALS['wp_filter'][ $action ];
	$GLOBALS['wp_filter'][ $action ] = new WP_Hook();
}
$restore = static function ( $action, $callback ) use ( $hooks ) {
	$priority = $hooks[ $action ]->has_filter( $action, $callback );
	if ( $priority !== false ) {
		add_action( $action, $callback, $priority );
	}
};
try {
	$GLOBALS['wp_query']                    = new WP_Query();
	$GLOBALS['wp_query']->queried_object    = get_post( $id );
	$GLOBALS['wp_query']->queried_object_id = $id;
	$GLOBALS['wp_query']->is_singular       = true;
	$GLOBALS['post']                        = get_post( $other );
	$restore( 'wp_enqueue_scripts', $register );
	$restore( 'wp_enqueue_scripts', array( Plugin::single(), 'generate_post_css' ) );
	add_action( 'wp_head', 'wp_enqueue_scripts', 1 );
	add_action( 'wp_head', $styles, 8 );
	$restore( 'wp_head', $head );
	$restore( 'wp_head', array( Plugin::renderer(), 'print_inline_css' ) );
	wp_deregister_script( 'siteorigin-panels-front' );
	wp_dequeue_style( 'siteorigin-panels-front' );
	$html = Html::capture( 'wp_head' );
	$expect( $early && wp_script_is( 'siteorigin-panels-front', 'registered' ), 'The script or stylesheet was unavailable at print time.' );
	$expect( $visited === array( 'gb_head_1' ), 'The header processed the wrong layout or ran twice.' );
	$expect( strpos( $html, '#abc805' ) !== false && strpos( $html, '#ee2333' ) === false, 'An unrelated loop replaced the requested page styles.' );
	$expect( Plugin::renderer()->pending_css() === '', 'Header left styles in the footer queue.' );
	$expect( remove_action( 'wp_head', $head, 10 ), 'A theme could not detach the layout header.' );
	$visited  = array();
	$detached = Html::capture( 'wp_head' );
	$expect( ! $visited && strpos( $detached, '#abc805' ) === false, 'Header CSS was added despite a theme removing the callback.' );
	$restore( 'wp_head', $head );
	$mode = 'auto';
	Settings::single()->clear_cache();
	Html::capture( 'wp_head' );
	$expect( $visited === array( 'gb_head_1' ), 'Automatic CSS repeated layout preparation.' );
	$visited = array();
	$mode    = 'footer';
	Settings::single()->clear_cache();
	Html::capture( 'wp_head' );
	$expect( ! $visited, 'The footer setting still generated styles in the header.' );
	// A theme may discover an archive layout inside wp_head, after its
	// stylesheet callback, or while rendering the archive description.
	$mode = 'header';
	Settings::single()->clear_cache();
	$restore( 'wp_footer', array( Plugin::renderer(), 'print_inline_css' ) );
	foreach ( array(
		87  => 'early',
		102 => 'after',
	) as $priority => $when ) {
		add_action(
			'wp_head',
			static function () use ( $when, $doc ) {
				siteorigin_panels_render( $when, true, $doc );
			},
			$priority
		);
	}
	$html = Html::capture( 'wp_head' );
	siteorigin_panels_render( 'archive', true, $doc );
	$footer = Html::capture( 'wp_footer' );
	$expect( 1 === substr_count( $html, '/* Layout early */' ) && false === strpos( $footer, '/* Layout early */' ), 'Head discovery must print only once.' );
	foreach ( array( 'after', 'archive' ) as $late ) {
		$marker = '/* Layout ' . $late . ' */';
		$expect( false === strpos( $html, $marker ) && 1 === substr_count( $footer, $marker ), 'Preserve styles queued after the header print pass for ' . $late );
	}
	$expect( '' === Plugin::renderer()->pending_css(), 'The final stylesheet pass drains the queue.' );
} finally {
	foreach ( $hooks as $action => $hook ) {
		$GLOBALS['wp_filter'][ $action ] = $hook;
	}
	$GLOBALS['post']     = $original;
	$GLOBALS['wp_query'] = $query;
	remove_filter( 'siteorigin_panels_css_object', $observe, 100 );
	remove_filter( 'siteorigin_panels_settings', $settings, 100 );
	Settings::single()->clear_cache();
	wp_delete_post( $id, true );
	wp_delete_post( $other, true );
}
WP_CLI::success( "$checks layout callback checks passed." );
