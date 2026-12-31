<?php
/**
 * Plugin Name: SiteOrigin Page Template Fixture
 * Description: Start a new page with a default block layout and two neighboring sections.
 */
namespace SiteOrigin\Panels\Tests\PageTemplate;

if ( ! defined( 'ABSPATH' ) || wp_get_environment_type() !== 'local' ) {
	return;
}

add_action(
	'init',
	static function () {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$widgets = array();
		for ( $i = 1; $i <= 7; ++$i ) {
			$widgets[] = array(
				'title'       => 'Trail ' . $i,
				'text'        => '<p>Continue past the breakwater.</p>',
				'languages'   => array(
					'fr' => new \stdClass(),
					'en' => (object) array( 'Trail ' . $i ),
					'ar' => array(),
				),
				'panels_info' => array(
					'class'     => 'WP_Widget_Text',
					'widget_id' => 'path-' . $i,
					'id'        => $i - 1,
					'grid'      => 0,
					'cell'      => 0,
				),
			);
		}
		$layout         = array(
			'grids'      => array( array( 'cells' => 1 ) ),
			'grid_cells' => array(
				array(
					'grid'   => 0,
					'weight' => 1,
				),
			),
			'widgets'    => $widgets,
		);
		$page           = get_post_type_object( 'page' );
		$page->template = array(
			array( 'core/paragraph', array( 'content' => 'Harbour walks' ) ),
			array( 'siteorigin-panels/layout-block', array( 'panelsData' => $layout ) ),
			array( 'core/heading', array( 'content' => 'Other routes' ) ),
			array( 'core/paragraph', array( 'content' => 'Head for the cliffs' ) ),
		);
	},
	20
);
