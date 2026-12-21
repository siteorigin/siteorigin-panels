<?php
/** A temporary theme recommendation for the local widget picker check. */
namespace SiteOrigin\Panels\Tests\Recommendation;

if ( ! defined( 'ABSPATH' ) || wp_get_environment_type() !== 'local' ) {
	return;
}

add_action(
	'after_setup_theme',
	static function () {
		add_filter(
			'siteorigin_panels_widgets',
			static function ( $widgets ) {
				if ( isset( $widgets['WP_Widget_Archives'] ) ) {
					$widget                        = $widgets['WP_Widget_Archives'];
					$widget['title']               = 'Harbour archives';
					$widget['groups']              = array_merge( (array) $widget['groups'], array( 'recommended' ) );
					$widgets['WP_Widget_Archives'] = $widget;
				}
				return $widgets;
			},
			30
		);
	}
);
