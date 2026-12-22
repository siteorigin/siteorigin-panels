<?php
/** REST projections must use the requested item's current audience, including in a list. */
use SiteOrigin\Panels\SharedDescriptions;
use SiteOrigin\Panels\SharedPreviewUrl;

return static function ( WP_Post $private, WP_Post $public, WP_Post $ordinary, callable $expect ) {
	$keys     = array( 'yoast_head', 'yoast_head_json', 'aioseo_head', 'aioseo_head_json', 'aioseo_meta_data', '_aioseop_title', '_aioseop_description' );
	$aliases  = array_fill_keys( $keys, 'Text from a restricted row' );
	$base     = array(
		'title'   => array( 'rendered' => 'Day trips' ),
		'content' => array( 'rendered' => 'Public footpath' ),
		'_links'  => array( 'self' => array( 'href' => get_permalink( $private ) ) ),
		'custom'  => array( 'other' => 'independent extension' ),
	);
	$response = new WP_REST_Response( $base + $aliases, 200, array( 'X-Page' => '16' ) );
	$read     = new WP_REST_Request( 'GET', '/wp/v2/pages/' . $private->ID );
	$author   = get_current_user_id();
	$edit     = clone $read;
	$edit->set_param( 'context', 'edit' );
	$expect( PHP_INT_MAX === has_filter( 'rest_prepare_page', array( SharedDescriptions::class, 'response' ) ), 'Missing public page response guard.' );
	$expect( PHP_INT_MAX === has_filter( 'rest_request_after_callbacks', array( SharedDescriptions::class, 'head' ) ), 'Missing independent Yoast response guard.' );
	$expect( $response === SharedDescriptions::response( $response, $private, $edit ), 'An authorized editor lost the original provider data.' );
	$result = SharedDescriptions::response( $response, $private, $read );
	$expect( $result !== $response && $base === $result->get_data() && $response->get_headers() === $result->get_headers(), 'Public context must not depend on the current editor’s login.' );
	$expect( $response->get_data() === $base + $aliases, 'A shared object was changed for its other readers.' );
	$expect( $response === SharedDescriptions::response( $response, $ordinary, $read ) && $response === SharedDescriptions::response( $response, $public, $read ), 'An unrelated or public record in the same request lost its fields.' );
	$empty = new WP_REST_Response( $base );
	$expect( $empty === SharedDescriptions::response( $empty, $private, $read ), 'An item without SEO fields should pass through unchanged.' );
	$error = new WP_Error( 'test', 'No response available' );
	$expect( $error === SharedDescriptions::response( $error, $private, $read ), 'An existing error should pass through.' );
	try {
		wp_set_current_user( 0 );
		foreach ( $keys as $key ) {
			$only = new WP_REST_Response( array( $key => 'private' ) );
			$read->set_param( '_fields', $key );
			$expect( array() === SharedDescriptions::response( $only, $private, $read )->get_data(), 'A subset containing just ' . $key . ' bypassed the page rule.' );
		}
		$expect( $base === SharedDescriptions::response( $response, $private, $edit )->get_data(), 'Edit context cannot authorize itself.' );
		$head = new WP_REST_Request( 'GET', '/YOAST/v1/GET_head/' );
		$url  = get_permalink( $private );
		$head->set_param( 'url', $url );
		$raw          = array(
			'html'           => '<meta content="Private path">',
			'json'           => array( 'description' => 'Private path' ),
			'status'         => 200,
			'provider_extra' => 'keep',
		);
		$headResponse = new WP_REST_Response( (object) $raw );
		foreach ( array( 'GET', 'HEAD' ) as $method ) {
			$head->set_method( $method );
			foreach ( array( $raw, (object) $raw ) as $payload ) {
				$item = new WP_REST_Response( $payload, 200, array( 'X-Test' => 'ok' ) );
				$safe = SharedDescriptions::head( $item, array(), $head );
				$data = (array) $safe->get_data();
				$expect( '' === $data['html'] && '{}' === wp_json_encode( $data['json'] ) && 200 === $data['status'], 'Yoast exposed a private head format.' );
				$expect( is_object( $payload ) === is_object( $safe->get_data() ) && $item->get_headers() === $safe->get_headers() && 'keep' === $data['provider_extra'] && $item->get_data() === $payload, 'Head content replacement changed the original or its envelope.' );
			}
		}
		$head->set_method( 'POST' );
		$expect( $headResponse === SharedDescriptions::head( $headResponse, null, $head ), 'A write route must remain untouched.' );
		$head->set_method( 'GET' );
		$head->set_route( '/other/v1/get_head' );
		$expect( $headResponse === SharedDescriptions::head( $headResponse, null, $head ), 'An unrelated route was intercepted.' );
		$head->set_route( '/yoast/v1/get_head' );
		foreach ( array( get_permalink( $public ), 'https://elsewhere.example.org/?page_id=' . $private->ID, false, '', array( $url ) ) as $other ) {
			$head->set_param( 'url', $other );
			$expect( $headResponse === SharedDescriptions::head( $headResponse, null, $head ), 'An ordinary URL or invalid input changed a public response.' );
		}
		if ( get_option( 'permalink_structure' ) && ! wp_parse_url( $url, PHP_URL_QUERY ) ) {
			$target = SharedPreviewUrl::post( $url . '?page_id=' . $public->ID . '&p=' . $ordinary->ID . '#path' );
			$expect( $target && $target->ID === $private->ID, 'A tracking parameter changed the source of an indexed permalink.' );
		}
	} finally {
		wp_set_current_user( $author );
	}
};
