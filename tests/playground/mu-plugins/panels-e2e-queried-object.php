<?php
/**
 * Plugin Name: Panels E2E Queried Object
 * Description: Test-only must-use plugin. With ?panels_e2e_queried_object=ID on an archive or search page, prints that post's layout as the archive's description. Never shipped (the release build excludes tests/).
 *
 * This is how WooCommerce prints the Shop page. From WooCommerce 11.0.0, the Shop archive also
 * reports the Shop page as its queried object; &panels_e2e_match=1 does the same here.
 */
if ( isset( $_GET['panels_e2e_queried_object'] ) ) {
	add_action(
		'pre_get_posts',
		function ( $query ) {
			$queried = get_post( absint( $_GET['panels_e2e_queried_object'] ) );

			if ( ! isset( $_GET['panels_e2e_match'] ) || ! $query->is_main_query() || $query->is_singular() || ! $queried ) {
				return;
			}

			$query->queried_object    = $queried;
			$query->queried_object_id = $queried->ID;
		}
	);

	add_action(
		'wp_body_open',
		function () {
			global $post;

			$described = get_post( absint( $_GET['panels_e2e_queried_object'] ) );

			if ( is_singular() || ! $described || $described->post_status !== 'publish' ) {
				return;
			}

			$original_post = $post;
			$post          = $described;
			echo '<div id="panels-e2e-description">' . apply_filters( 'the_content', $described->post_content ) . '</div>';
			$post = $original_post;
		}
	);
}
