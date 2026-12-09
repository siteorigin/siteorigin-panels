<?php
/**
 * Plugin Name: Panels E2E widget cache
 * Description: Test-only. A theme switch that recommends a widget, for the Add Widget dialog cache tests.
 */

// Stands in for a theme that recommends a widget: the recommended group gives
// the Add Widget dialog a Recommended Widgets tab.
add_filter(
	'siteorigin_panels_widgets',
	function ( $widgets ) {
		if ( get_option( 'panels_e2e_recommend_widget' ) && isset( $widgets['Panels_E2E_Text_Widget'] ) ) {
			$widgets['Panels_E2E_Text_Widget']['groups'] = array( 'recommended' );
		}

		return $widgets;
	},
	20
);

add_action(
	'rest_api_init',
	function () {
		// Turn the recommended widget on or off, then switch to the active theme
		// again. WordPress runs the whole theme switch, after_switch_theme
		// included, but the site looks the same to the specs that run alongside.
		register_rest_route(
			'panels-e2e/v1',
			'/ui/switch-theme',
			array(
				'methods'             => 'POST',
				'permission_callback' => function () {
					return current_user_can( 'switch_themes' );
				},
				'callback'            => function ( WP_REST_Request $request ) {
					if ( $request->get_param( 'recommend' ) === true ) {
						update_option( 'panels_e2e_recommend_widget', 1 );
					} else {
						delete_option( 'panels_e2e_recommend_widget' );
					}

					switch_theme( get_stylesheet() );

					return array( 'theme_switched' => get_option( 'theme_switched' ) );
				},
			)
		);
	}
);
