<?php
/**
 * Plugin Name: Page Builder builder e2e helpers
 * Description: Test-only must-use plugin for the builder browser tests. Never shipped (the release build excludes tests/).
 *
 * - A text widget with one text field, so a test can add, edit and find a widget by its text.
 * - A widget area printed in the footer when it holds widgets.
 * - Option switches, all off by default: the custom home page setting, and the classic widgets screen.
 * - REST routes (manage_options only) to read and write an allow-listed option and to seed a layout.
 */

/**
 * Text widget for the builder tests.
 */
class Panels_E2E_Text_Widget extends WP_Widget {
	public function __construct() {
		parent::__construct(
			'panels_e2e_text',
			'Panels E2E Text',
			array( 'description' => 'One text field, for the builder tests.' )
		);
	}

	public function widget( $args, $instance ) {
		echo '<div class="panels-e2e-text">' . esc_html( isset( $instance['text'] ) ? $instance['text'] : '' ) . '</div>';
	}

	public function update( $new_instance, $old_instance ) {
		return array( 'text' => isset( $new_instance['text'] ) ? (string) $new_instance['text'] : '' );
	}

	public function form( $instance ) {
		$text = isset( $instance['text'] ) ? $instance['text'] : '';
		?>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'text' ) ); ?>">Text</label>
			<input
				class="widefat panels-e2e-text-field"
				type="text"
				id="<?php echo esc_attr( $this->get_field_id( 'text' ) ); ?>"
				name="<?php echo esc_attr( $this->get_field_name( 'text' ) ); ?>"
				value="<?php echo esc_attr( $text ); ?>"
			/>
		</p>
		<?php
	}
}

add_action(
	'widgets_init',
	function () {
		register_widget( 'Panels_E2E_Text_Widget' );
		register_sidebar(
			array(
				'id'   => 'panels-e2e-sidebar',
				'name' => 'Panels E2E Sidebar',
			)
		);
	}
);

// Print before priority 10: Page Builder prints the layout CSS for widgets on wp_footer at the
// default priority, so a widget area printed at or after it would render without that CSS.
add_action(
	'wp_footer',
	function () {
		// panels-e2e-css-container.php prints the widget area inside the content instead.
		if ( is_active_sidebar( 'panels-e2e-sidebar' ) && ! isset( $_GET['panels_e2e_sidebar_in_content'] ) ) {
			echo '<div id="panels-e2e-sidebar">';
			dynamic_sidebar( 'panels-e2e-sidebar' );
			echo '</div>';
		}
	},
	5
);

add_filter(
	'siteorigin_panels_settings',
	function ( $settings ) {
		if ( get_option( 'panels_e2e_home_page' ) ) {
			$settings['home-page'] = true;
		}

		if ( isset( $_GET['panels_e2e_legacy_renderer'] ) ) {
			$settings['legacy-layout'] = 'always';
		}

		return $settings;
	}
);

add_filter(
	'use_widgets_block_editor',
	function ( $use ) {
		return get_option( 'panels_e2e_classic_widgets' ) ? false : $use;
	}
);

add_action(
	'rest_api_init',
	function () {
		$permission = function () {
			return current_user_can( 'manage_options' );
		};

		$allowed = array(
			'panels_e2e_home_page',
			'panels_e2e_classic_widgets',
			'sidebars_widgets',
			'widget_siteorigin-panels-builder',
			'widget_block',
			'show_on_front',
			'page_on_front',
			'siteorigin_panels_home_page_id',
			'panels_e2e_wp_rocket_purges',
			'panels_e2e_wp_rocket_purges_home',
			'panels_e2e_wp_rocket_purges_widgets',
			'siteorigin_widgets_active',
		);

		register_rest_route(
			'panels-e2e/v1',
			'/ui/option',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => $permission,
					'callback'            => function ( WP_REST_Request $request ) use ( $allowed ) {
						$name = (string) $request->get_param( 'name' );

						if ( ! in_array( $name, $allowed, true ) ) {
							return new WP_Error( 'panels_e2e_option', 'Option not allowed.', array( 'status' => 400 ) );
						}

						wp_cache_delete( $name, 'options' );
						wp_cache_delete( 'alloptions', 'options' );

						return array(
							'name'   => $name,
							'exists' => get_option( $name, null ) !== null,
							'value'  => get_option( $name, null ),
						);
					},
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => $permission,
					'callback'            => function ( WP_REST_Request $request ) use ( $allowed ) {
						$name = (string) $request->get_param( 'name' );

						if ( ! in_array( $name, $allowed, true ) ) {
							return new WP_Error( 'panels_e2e_option', 'Option not allowed.', array( 'status' => 400 ) );
						}

						// exists: false restores an option that did not exist before the test.
						if ( $request->get_param( 'exists' ) === false ) {
							delete_option( $name );
						} else {
							update_option( $name, $request->get_param( 'value' ) );
						}

						return array(
							'name'   => $name,
							'exists' => get_option( $name, null ) !== null,
							'value'  => get_option( $name, null ),
						);
					},
				),
			)
		);

		register_rest_route(
			'panels-e2e/v1',
			'/ui/seed-layout',
			array(
				'methods'             => 'POST',
				'permission_callback' => $permission,
				'callback'            => function ( WP_REST_Request $request ) {
					$post_id     = (int) $request->get_param( 'post_id' );
					$panels_data = $request->get_param( 'panels_data' );

					if ( ! get_post( $post_id ) || ! is_array( $panels_data ) ) {
						return new WP_Error( 'panels_e2e_seed', 'A post ID and a layout are required.', array( 'status' => 400 ) );
					}

					// Opt into save-time processing for parity with Layout Block saves.
					// Raw seeding remains available for historic-style geometry tests.
					if ( $request->get_param( 'sanitize' ) === true ) {
						// Load lazy widget classes before calling their update() methods.
						if ( class_exists( 'SiteOrigin_Widgets_Bundle' ) ) {
							SiteOrigin_Widgets_Bundle::single()->load_missing_widgets( $panels_data );
						}
						$panels_data['widgets'] = SiteOrigin_Panels_Admin::single()->process_raw_widgets( isset( $panels_data['widgets'] ) ? $panels_data['widgets'] : array() );
						$panels_data = SiteOrigin_Panels_Styles_Admin::single()->sanitize_all( $panels_data );
					}

					update_post_meta( $post_id, 'panels_data', wp_slash( $panels_data ) );

					return array( 'post_id' => $post_id );
				},
			)
		);
	}
);
