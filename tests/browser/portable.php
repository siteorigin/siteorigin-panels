<?php
/**
 * Disposable WordPress fixture managed by portability.browser.mjs.
 * Use the public plugin APIs so the page passes through the actual save paths.
 */
use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\Conversion;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || is_multisite() ||
	! current_user_can( 'manage_options' ) || ! class_exists( Admin::class ) || ! function_exists( 'siteorigin_widgets_render_fallback' ) ) {
	throw new RuntimeException( 'Use an isolated single-site test install with both plugins active.' );
}
if ( ! isset( $args[0] ) || ! preg_match( '/^[a-f0-9-]+$/', $args[0] ) ) {
	throw new RuntimeException( 'A unique fixture name is required.' );
}
$suffix = $args[0];
$specs  = array(
	array(
		'Headline',
		array(
			'headline'     => array( 'text' => '<b>Out</b> beyond the harbour' ),
			'sub_headline' => array( 'text' => 'A guide to the shoreline' ),
		),
	),
	array(
		'Editor',
		array(
			'title' => 'Field journal',
			'text'  => '<p>Follow the headland to the lighthouse.</p><img width="1024" height="1024" alt="Trail marker" src="' . esc_url( includes_url( 'images/w-logo-blue-white-bg.png' ) ) . '">',
		),
	),
	array(
		'Button',
		array(
			'text' => 'Read the route',
			'url'  => '/guide/',
		),
	),
	array(
		'Cta',
		array(
			'title'     => 'A quiet place',
			'sub_title' => 'Pack a picnic',
			'button'    => array(
				'text' => 'Plan the day',
				'url'  => '/plan/',
			),
		),
	),
	array(
		'Features',
		array(
			'features' => array(
				array(
					'title' => 'The dune path',
					'text'  => 'Walk at low tide',
				),
				array(
					'title' => 'The ridge',
					'text'  => 'Look for fynbos',
				),
			),
		),
	),
	array(
		'Tabs',
		array(
			'title' => 'Before you go',
			'tabs'  => array(
				array(
					'title'        => 'Access',
					'content_text' => 'Arrive early.',
				),
				array(
					'title'        => 'Route',
					'content_text' => 'Use the footbridge.',
				),
			),
		),
	),
	array(
		'Accordion',
		array(
			'title'  => 'Pack list',
			'panels' => array(
				array(
					'title'        => 'Equipment',
					'content_text' => 'Bring binoculars.',
				),
			),
		),
	),
	array(
		'Hero',
		array(
			'frames' => array(
				array(
					'content'    => '<h2>Where the cliffs end</h2><p style="text-align:center">[buttons]</p>',
					'buttons'    => array(
						array(
							'button' => array(
								'text' => 'Back to the harbour',
								'url'  => '#harbour',
							),
						),
					),
					'background' => array( 'color' => '#e3f4ed' ),
				),
			),
		),
	),
	array(
		'SiteOrigin_Widgets_Testimonials_Widget',
		array(
			'testimonials' => array(
				array(
					'name'           => 'Mia',
					'location'       => 'Hout Bay',
					'image_fallback' => includes_url( 'images/w-logo-blue-white-bg.png' ),
					'text'           => 'We saw dolphins.',
				),
			),
		),
	),
	array(
		'SiteOrigin_Panels_Widgets_Layout',
		array(
			'panels_data' => array(
				'grids'      => array( array( 'cells' => 1 ) ),
				'grid_cells' => array(
					array(
						'grid'   => 0,
						'weight' => 1,
					),
				),
				'widgets'    => array(
					array(
						'panels_info' => array(
							'class' => 'WP_Widget_Text',
							'grid'  => 0,
							'cell'  => 0,
						),
						'title'       => 'Nested note',
						'text'        => 'Keep to the path.',
					),
				),
			),
		),
	),
	array(
		'SiteOrigin_Widgets_ContactForm_Widget',
		array(
			'title'         => 'Ask the guide',
			'display_title' => true,
			'settings'      => array( 'to' => 'staff-only@example.test' ),
		),
	),
);
$doc    = array(
	'grids'      => array(),
	'grid_cells' => array(),
	'widgets'    => array(),
);
foreach ( $specs as $key => $entry ) {
	list($class, $widget)  = $entry;
	$row                   = (int) floor( $key / 2 );
	$total                 = $key + 1 === count( $specs ) && ! ( $key % 2 ) ? 1 : 2;
	$doc['grids'][ $row ]  = array(
		'cells' => $total,
		'style' => array(
			'gutter'        => '24px',
			'bottom_margin' => '24px',
		),
	);
	$doc['grid_cells'][]   = array(
		'grid'   => $row,
		'weight' => 1 / $total,
	);
	$widget['panels_info'] = array(
		'class'     => strpos( $class, 'SiteOrigin_' ) === 0 ? $class : 'SiteOrigin_Widget_' . $class . '_Widget',
		'grid'      => $row,
		'cell'      => $key % 2,
		'widget_id' => 'demo-' . $key,
	);
	$doc['widgets'][]      = $widget;
}
$doc['grids'][0]['style']['id'] = 'harbour';
$extra                          = count( $doc['grids'] );
$doc['grids'][]                 = array(
	'cells' => 1,
	'style' => array( 'disable_logged_out' => true ),
);
$doc['grid_cells'][]            = array(
	'grid'   => $extra,
	'weight' => 1,
);
$doc['widgets'][]               = array(
	'panels_info' => array(
		'class' => 'WP_Widget_Text',
		'grid'  => $extra,
		'cell'  => 0,
	),
	'text'        => 'The club meeting point',
);
$doc['widgets'][]               = array(
	'panels_info' => array(
		'class' => 'WP_Widget_Text',
		'grid'  => 0,
		'cell'  => 0,
		'style' => array( 'toggle_scheduling_toggle_date_from' => '2099-10-12' ),
	),
	'text'        => 'Next season announcement',
);
$doc['widgets'][]               = array(
	'panels_info' => array(
		'class' => 'WP_Widget_Text',
		'grid'  => 1,
		'cell'  => 1,
	),
	'text'        => 'Path open [toggle_visibility logged="in"]Team pass needed[/toggle_visibility] from sunrise.',
);
$doc['widgets'][]               = array(
	'panels_info' => array(
		'class' => 'WP_Widget_Block',
		'grid'  => 0,
		'cell'  => 0,
	),
	'content'     => '<!-- wp:paragraph --><p>From the journal</p><!-- /wp:paragraph -->' .
		'<!-- wp:group --><div class="wp-block-group">' .
		'<!-- wp:sowb/siteorigin-widget-button-widget {"widgetClass":"SiteOrigin_Widget_Button_Widget","widgetData":{"text":"Harbour sailings","url":"/sailings/"},"widgetMarkup":"Old sailing preview"} /-->' .
		'<!-- wp:sowb/widget-block {"widgetClass":"SiteOrigin_Widget_Button_Widget","widgetData":{"text":"Island walks","url":"/walks/"}} /-->' .
		'<!-- wp:sowb/siteorigin-widget-button-widget {"siteoriginPremium":{"disable_logged_out":true},"widgetData":{"text":"Crew schedule","url":"/crew/"}} /-->' .
		'</div><!-- /wp:group --><!-- wp:latest-posts {"postsToShow":10} /-->',
);
$classic                        = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_title'  => 'Shoreline classic ' . $suffix,
		'post_status' => 'draft',
	),
	true
);
if ( is_wp_error( $classic ) ) {
	throw new RuntimeException( $classic->get_error_message() );
}
try {
	$article = wp_insert_post(
		array(
			'post_type'   => 'post',
			'post_title'  => 'High water ' . $suffix,
			'post_status' => 'publish',
		),
		true
	);
	if ( is_wp_error( $article ) ) {
		throw new RuntimeException( $article->get_error_message() );
	}
	$saved = Admin::single()->save( $classic, $doc );
	if ( empty( $saved['grids'][ $extra ]['style']['disable_logged_out'] ) || empty( $saved['widgets'][ count( $specs ) + 1 ]['panels_info']['style']['toggle_scheduling_toggle_date_from'] ) ) {
		throw new RuntimeException( 'The saved page lost a visibility setting.' );
	}
	$block = Conversion::run( $classic, 'block' );
	if ( is_wp_error( $block ) ) {
		throw new RuntimeException( $block->get_error_message() );
	}
	$pages = array();
	foreach ( array( $classic, $block ) as $id ) {
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'publish',
			)
		);
		$pages[] = array(
			'id'  => $id,
			'url' => get_permalink( $id ),
		);
	}
	echo wp_json_encode(
		array(
			'pages'   => $pages,
			'article' => $article,
			'archive' => get_post_type_archive_link( 'post' ),
		),
		JSON_UNESCAPED_SLASHES
	);
} catch ( Throwable $error ) {
	wp_delete_post( $classic, true );
	if ( ! empty( $article ) && is_int( $article ) ) {
		wp_delete_post( $article, true );
	}
	if ( ! empty( $block ) && is_int( $block ) ) {
		wp_delete_post( $block, true );
	}
	throw $error;
}
