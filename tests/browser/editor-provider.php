<?php
/**
 * Plugin Name: SiteOrigin Ferry Guide Test
 * Description: A local provider registered by a factory key unrelated to its class.
 */
namespace SiteOrigin\Panels\Tests\Recovery;

if ( ! defined( 'ABSPATH' ) || wp_get_environment_type() !== 'local' ) {
	return;
}

final class Ferry_Guide extends \WP_Widget {
	public function __construct() {
		parent::__construct( 'ferry-guide-fixture', 'Ferry Guide' );
	}

	public function widget( $args, $instance ) {
		echo '<p>', esc_html( $instance['port'] ?? '' ), '</p>';
	}

	public function form( $instance ) {
		echo '<label>Port of call <input type="text" name="', esc_attr( $this->get_field_name( 'port' ) ), '" value="', esc_attr( $instance['port'] ?? '' ), '"></label>';
	}

	public function update( $new_instance, $old_instance ) {
		$new_instance['port'] = sanitize_text_field( $new_instance['port'] ?? '' );
		return $new_instance + $old_instance;
	}
}

add_action(
	'widgets_init',
	static function () {
		$GLOBALS['wp_widget_factory']->widgets['FerryGuideSidebar'] = new Ferry_Guide();
	}
);
