<?php
/**
 * Plugin Name: Panels E2E Queried Object
 * Description: Test-only must-use plugin. With ?panels_e2e_queried_object=ID, prints that post's layout after the page head, as an archive's description. Never shipped (the release build excludes tests/).
 *
 * This is how WooCommerce prints the Shop page. From WooCommerce 11.0.0, the Shop archive also
 * reports the Shop page as its queried object; &panels_e2e_match=1 does the same here. On the
 * post's own page, it renders the layout after the head, as a classic theme does.
 * &panels_e2e_head_priority=N renders the layout inside wp_head at priority N instead, and prints
 * it after the head.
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

	$panels_e2e_describe = function () {
		global $post;

		$described = get_post( absint( $_GET['panels_e2e_queried_object'] ) );

		if ( ! $described || $described->post_status !== 'publish' ) {
			return '';
		}

		$original_post = $post;
		$post          = $described;
		$html          = '<div id="panels-e2e-description">' . apply_filters( 'the_content', $described->post_content ) . '</div>';
		$post          = $original_post;

		return $html;
	};

	if ( isset( $_GET['panels_e2e_head_priority'] ) ) {
		$panels_e2e_head_html = '';

		add_action(
			'wp_head',
			function () use ( $panels_e2e_describe, &$panels_e2e_head_html ) {
				$panels_e2e_head_html = $panels_e2e_describe();
			},
			absint( $_GET['panels_e2e_head_priority'] )
		);

		add_action(
			'wp_body_open',
			function () use ( &$panels_e2e_head_html ) {
				echo $panels_e2e_head_html;
			}
		);
	} else {
		add_action(
			'wp_body_open',
			function () use ( $panels_e2e_describe ) {
				echo $panels_e2e_describe();
			}
		);
	}
}
