<?php
/**
 * Plugin Name: Panels E2E dialog fields
 * Description: Test-only. Dropdowns with long labels in a widget form and in the style sidebar, for the dialog dropdown tests.
 */

/**
 * A widget whose form has a dropdown with a long selected option and a multi-select list.
 */
class Panels_E2E_Select_Widget extends WP_Widget {
	public function __construct() {
		parent::__construct( 'panels_e2e_select', 'Panels E2E Select' );
	}

	public function widget( $args, $instance ) {
	}

	public function update( $new_instance, $old_instance ) {
		return array();
	}

	public function form( $instance ) {
		?>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'format' ) ); ?>">Date format</label>
			<select class="panels-e2e-long-select" id="<?php echo esc_attr( $this->get_field_id( 'format' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'format' ) ); ?>">
				<option value="default" selected="selected">Default (September 1, 2026)</option>
				<option value="short">Short</option>
			</select>
		</p>
		<p>
			<select class="panels-e2e-multi-select" multiple="multiple" name="<?php echo esc_attr( $this->get_field_name( 'tags' ) ); ?>[]">
				<option value="one">One</option>
				<option value="two">Two</option>
			</select>
		</p>
		<?php
	}
}

add_action(
	'widgets_init',
	function () {
		register_widget( 'Panels_E2E_Select_Widget' );
	}
);

// Stands in for a theme image size with a long name, as listed in the
// Background Image Size dropdown of the style sidebar.
add_filter(
	'siteorigin_panels_image_sizes',
	function ( $sizes ) {
		$sizes['panels_e2e_extra_wide_theme_image_size_name'] = array(
			'width'  => 1200,
			'height' => 800,
			'crop'   => true,
		);

		return $sizes;
	}
);
