<?php
/** Local theme that renders the only page layout from a late footer hook. */
namespace SiteOrigin\Panels\Tests\Footer;

use SiteOrigin\Panels\Blocks;

if ( ! defined( 'ABSPATH' ) || wp_get_environment_type() !== 'local' || is_multisite() || empty( $_SERVER['HTTP_X_SO_FOOTER_TEST'] ) ) {
	return;
}
$request = sanitize_key( wp_unslash( $_SERVER['HTTP_X_SO_FOOTER_TEST'] ) );
if ( ! preg_match( '/^(auto|header|footer)-(10|20|100|max)-(block|widget|same|change|discard)$/D', $request, $case ) ) {
	return;
}
list( , $location, $order, $variant ) = $case;
$priority                             = 'max' === $order ? PHP_INT_MAX : (int) $order;

add_filter(
	'siteorigin_panels_settings',
	static function ( $settings ) use ( $location ) {
		$settings['output-css-header']    = $location;
		$settings['full-width-container'] = 'body';
		$settings['legacy-layout']        = 'never';
		$settings['margin-sides']         = 0;
		return $settings;
	},
	PHP_INT_MAX
);
add_filter( 'siteorigin_panels_container_settings', '__return_empty_array', PHP_INT_MAX );

/** Two unequal columns make the generated rules observable on screen. */
function layout( $width ): array {
	$doc = array(
		'grids'      => array(
			array(
				'cells' => 2,
				'style' => array(
					'row_stretch' => 'full',
					'background'  => '#28acce',
					'gutter'      => '0px',
				),
			),
		),
		'grid_cells' => array(),
		'widgets'    => array(),
	);
	foreach ( array( $width, 1 - $width ) as $index => $weight ) {
		$doc['grid_cells'][] = array(
			'grid'   => 0,
			'weight' => $weight,
		);
		$doc['widgets'][]    = array(
			'content'     => '<a href="#footer">Footer link</a>',
			'panels_info' => array(
				'class' => 'WP_Widget_Custom_HTML',
				'grid'  => 0,
				'cell'  => $index,
			),
		);
	}
	return $doc;
}

add_action(
	'template_redirect',
	static function () use ( $priority, $variant ) {
		$doc = layout( 0.35 );
		// Supply a page to the normal wp_head callbacks without saving a post.
		$page                                   = new \WP_Post(
			(object) array(
				'ID'           => 2147483647,
				'filter'       => 'raw',
				'post_title'   => 'Late layout',
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => 'block' === $variant ? serialize_block( Blocks::block( $doc, array( 'builder_id' => 'coast' ) ) ) : '',
			)
		);
		$GLOBALS['post']                        = $page;
		$GLOBALS['wp_query']->queried_object    = $page;
		$GLOBALS['wp_query']->queried_object_id = $page->ID;
		add_action(
			'wp_footer',
			static function () use ( $doc, $page, $variant ) {
				echo '<footer id="footer">';
				if ( 'block' === $variant ) {
					echo do_blocks( $page->post_content );
				} elseif ( 'widget' === $variant ) {
					the_widget(
						'SiteOrigin_Panels_Widgets_Layout',
						array(
							'panels_data' => $doc,
							'builder_id'  => 'coast',
						)
					);
				} else {
					if ( 'discard' === $variant ) {
						// A theme inspected and discarded the first captured render.
						siteorigin_panels_render( 'dropped', true, $doc );
					}
					echo siteorigin_panels_render( 'coast', true, $doc );
				}
				echo '</footer>';
			},
			$priority
		);
		if ( in_array( $variant, array( 'same', 'change' ), true ) ) {
			add_action(
				'wp_footer',
				static function () use ( $variant ) {
					echo siteorigin_panels_render( 'coast', true, layout( 'change' === $variant ? 0.65 : 0.35 ) );
				},
				150
			);
		}
		status_header( 200 );
		nocache_headers();
		echo '<!doctype html><html><head><meta charset="utf-8">';
		wp_head();
		echo '<style>body{margin:0;padding:0}#area{width:68%;margin:0 auto}#footer{padding:0;margin:0}</style></head><body><div id="area">';
		wp_footer();
		echo '</div></body></html>';
		exit;
	},
	-100
);
