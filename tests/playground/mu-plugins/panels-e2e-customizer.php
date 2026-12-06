<?php
/**
 * Plugin Name: Panels E2E Customizer
 * Description: Test-only must-use plugin for the Layout Block Customizer spec (tests/e2e/layout-block-customizer.test.js). Never shipped (the release build excludes tests/).
 */

/**
 * Add the Customizer's widgets component, which a block theme drops.
 *
 * @param string[] $components Customizer components.
 * @return string[]
 */
function panels_e2e_customizer_widgets_component( $components ) {
	if ( ! in_array( 'widgets', $components, true ) ) {
		$components[] = 'widgets';
	}

	return $components;
}

// Load the widgets for requests that carry the spec's cookie: the controls,
// the preview and shared preview links alike.
if ( ! empty( $_COOKIE['panels_e2e_customizer_widgets'] ) ) {
	add_filter( 'customize_loaded_components', 'panels_e2e_customizer_widgets_component' );
}

/*
 * Deny unfiltered_html to one user, the way WordPress core does on multisite
 * for a site administrator who is not a super admin. Kept apart from the
 * listener state in panels-e2e.php, which other specs reset.
 */
add_filter(
	'map_meta_cap',
	function ( $caps, $cap, $user_id ) {
		$restricted = (int) get_option( 'panels_e2e_customizer_restricted_user', 0 );
		if ( 'unfiltered_html' === $cap && $restricted && (int) $user_id === $restricted ) {
			$caps[] = 'do_not_allow';
		}

		return $caps;
	},
	10,
	3
);

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'panels-e2e/v1',
			'/customizer',
			array(
				'methods'             => 'POST',
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
				'callback'            => function ( WP_REST_Request $request ) {
					// 0 removes the option, as on a site the spec never ran on.
					if ( $request->has_param( 'restricted_user' ) ) {
						$restricted = (int) $request->get_param( 'restricted_user' );
						if ( $restricted > 0 ) {
							update_option( 'panels_e2e_customizer_restricted_user', $restricted, false );
						} else {
							delete_option( 'panels_e2e_customizer_restricted_user' );
						}
					}

					// Publish a scheduled changeset now, through the post status
					// transition core uses when its date arrives.
					if ( $request->get_param( 'publish_changeset' ) ) {
						$changesets = get_posts(
							array(
								'post_type'   => 'customize_changeset',
								'name'        => sanitize_key( $request->get_param( 'publish_changeset' ) ),
								'post_status' => array( 'auto-draft', 'draft', 'pending', 'future', 'publish', 'trash' ),
								'numberposts' => 1,
							)
						);
						if ( empty( $changesets ) ) {
							return new WP_Error( 'panels_e2e_no_changeset', 'No changeset with that UUID.', array( 'status' => 404 ) );
						}

						// Core builds the Customizer while publishing; give it the
						// widgets, as a classic theme would.
						add_filter( 'customize_loaded_components', 'panels_e2e_customizer_widgets_component' );
						$before = get_post_status( $changesets[0]->ID );
						wp_publish_post( $changesets[0]->ID );

						return array(
							'before' => $before,
							'after'  => get_post_status( $changesets[0]->ID ),
						);
					}

					// Read one changeset's stored data, by its UUID.
					if ( $request->get_param( 'read_changeset' ) ) {
						$changesets = get_posts(
							array(
								'post_type'   => 'customize_changeset',
								'name'        => sanitize_key( $request->get_param( 'read_changeset' ) ),
								'post_status' => array( 'auto-draft', 'draft', 'pending', 'future', 'publish', 'trash' ),
								'numberposts' => 1,
							)
						);

						return empty( $changesets ) ? new WP_Error( 'panels_e2e_no_changeset', 'No changeset with that UUID.', array( 'status' => 404 ) ) : array(
							'status' => get_post_status( $changesets[0]->ID ),
							'data'   => json_decode( $changesets[0]->post_content, true ),
						);
					}

					// Delete one changeset the spec created, by its UUID.
					if ( $request->get_param( 'delete_changeset' ) ) {
						$changesets = get_posts(
							array(
								'post_type'   => 'customize_changeset',
								'name'        => sanitize_key( $request->get_param( 'delete_changeset' ) ),
								'post_status' => array( 'auto-draft', 'draft', 'pending', 'future', 'publish', 'trash' ),
								'numberposts' => 1,
							)
						);

						return array( 'deleted' => ! empty( $changesets ) && (bool) wp_delete_post( $changesets[0]->ID, true ) );
					}

					return array( 'restricted_user' => (int) get_option( 'panels_e2e_customizer_restricted_user', 0 ) );
				},
			)
		);
	}
);
