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

// Provide extra controls with the unindexed field names used before 3.0.
add_action(
	'in_widget_form',
	static function ( $widget, $result, $instance ) {
		if ( ! $widget instanceof Ferry_Guide || ! isset( $instance['sailings'] ) ) {
			return;
		}
		$choices = array(
			'0' => 'First',
			'1' => 'Middle',
			'2' => 'Last',
		);
		echo '<label>Sailings <select multiple name="', esc_attr( $widget->get_field_name( 'sailings' ) ), '">';
		foreach ( $choices as $index => $label ) {
			$selected = in_array( (string) $index, (array) $instance['sailings'], true );
			echo '<option value="', esc_attr( $index ), '" ', selected( $selected, true, false ), '>', esc_html( $label ), '</option>';
		}
		echo '</select></label>';
		echo '<label><input type="checkbox" value="" name="', esc_attr( $widget->get_field_name( 'return' ) ), '" ', checked( ! empty( $instance['return'] ), true, false ), '> Return ticket</label>';
		echo '<label><input type="checkbox" data-panels-filter="json_parse" value="true" name="', esc_attr( $widget->get_field_name( 'alerts' ) ), '" ', checked( ! empty( $instance['alerts'] ), true, false ), '> Alerts</label>';
	},
	10,
	3
);

add_filter(
	'widget_update_callback',
	static function ( $updated, $input, $previous, $widget ) {
		if ( $widget instanceof Ferry_Guide && is_array( $updated ) ) {
			unset( $updated['retired'] );
		}
		return $updated;
	},
	10,
	4
);

// This theme field exists on one kind of Text instance in wp-admin only.
if ( is_admin() ) {
	add_action(
		'in_widget_form',
		static function ( $widget, $result, $instance ) {
			if ( $widget instanceof \WP_Widget_Text && isset( $instance['ferry_timetable'] ) ) {
				echo '<label>Timetable <input name="', esc_attr( $widget->get_field_name( 'ferry_timetable' ) ), '" value="', esc_attr( $instance['ferry_timetable'] ), '"></label>';
			}
		},
		10,
		3
	);
}

add_filter(
	'widget_update_callback',
	static function ( $updated, $input, $previous, $widget ) {
		if ( $widget instanceof \WP_Widget_Text && is_array( $updated ) && isset( $input['ferry_timetable'] ) ) {
			$updated['ferry_timetable'] = sanitize_text_field( $input['ferry_timetable'] );
		}
		return $updated;
	},
	10,
	4
);
