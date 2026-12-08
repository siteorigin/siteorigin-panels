<?php
/**
 * Plugin Name: Page Builder e2e Layouts Directory stand-in
 * Description: Test-only must-use plugin for the Layouts Directory browser tests. Never shipped (the release build excludes tests/).
 *
 * Answers the Layouts Directory query (layouts.siteorigin.com, action=query_layouts)
 * with fixed pages, so the tests never call the live server: page 1 has 16
 * layouts, page 2 has 12. Every other HTTP request passes through.
 */

/**
 * One page of fixture layouts, titled "Fixture Layout P-N".
 */
function panels_e2e_layouts_directory_page( $page ) {
	$counts = array(
		1 => 16,
		2 => 12,
	);
	$items = array();

	for ( $i = 1; $i <= ( isset( $counts[ $page ] ) ? $counts[ $page ] : 0 ); $i++ ) {
		$items[] = array(
			'slug'        => 'fixture-layout-' . $page . '-' . $i,
			'title'       => 'Fixture Layout ' . $page . '-' . $i,
			'description' => '',
			'preview'     => '',
			'screenshot'  => includes_url( 'images/blank.gif' ),
		);
	}

	return array(
		'items'         => $items,
		'max_num_pages' => count( $counts ),
	);
}

add_filter(
	'pre_http_request',
	function ( $response, $args, $url ) {
		$parts = wp_parse_url( $url );

		if (
			empty( $parts['host'] ) ||
			$parts['host'] !== 'layouts.siteorigin.com' ||
			empty( $parts['query'] )
		) {
			return $response;
		}

		wp_parse_str( $parts['query'], $query );

		if ( empty( $query['action'] ) || $query['action'] !== 'query_layouts' ) {
			return $response;
		}

		$page = ! empty( $query['page'] ) ? (int) $query['page'] : 1;

		return array(
			'headers'  => array( 'content-type' => 'application/json' ),
			'body'     => wp_json_encode( panels_e2e_layouts_directory_page( $page ) ),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	},
	10,
	3
);
