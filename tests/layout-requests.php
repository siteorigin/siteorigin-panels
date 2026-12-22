<?php
/** The read-only layout endpoint and direct callbacks on every supported WordPress version. */
use SiteOrigin\Panels\Abilities;
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Layouts;
use SiteOrigin\Panels\Portable;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a local administrator test account.' );
}

$checks  = 0;
$expect  = static function ( $ok, $message ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
$owner   = get_current_user_id();
$service = Layouts::single();
$ability = Abilities::single();
$id      = wp_insert_post(
	array(
		'post_type'  => 'page',
		'post_title' => 'Layout request',
	),
	true
);
$expect( ! is_wp_error( $id ) && $id > 0, 'Create a draft.' );
try {
	$route = '/siteorigin-panels/v1/layouts/' . $id;
	$doc   = array(
		'grids'      => array( array( 'cells' => 1 ) ),
		'grid_cells' => array(
			array(
				'grid'   => 0,
				'weight' => 1,
			),
		),
		'widgets'    => array(
			array(
				'title'       => 'Pier',
				'text'        => 'Sea forecast',
				'panels_info' => array(
					'grid'  => 0,
					'cell'  => 0,
					'class' => 'WP_Widget_Text',
				),
			),
		),
	);
	$read  = static function ( $source, $positions ) use ( $expect, $route, $id, $service, $ability ) {
		$response = rest_do_request( new WP_REST_Request( 'GET', $route ) );
		$expect( $response->get_status() === 200, "Cannot read $source layout over REST." );
		$data = $response->get_data();
		$expect( $data['post_id'] === $id && $data['source'] === $source, "Wrong $source response." );
		$expect( array_column( $data['layouts'], 'block_index' ) === $positions, 'Visible block positions must be stable.' );
		$expect(
			array_column( $data['layouts'], 'storage' ) === array_map(
				static function ( $position ) {
					return $position === null ? 'meta' : 'block';
				},
				$positions
			),
			'Each layout needs a storage label.'
		);
		$expect( $service->get_layout( array( 'id' => '00' . $id ) )->get_data() === $data, 'Decimal strings address the same post.' );
		$expect( $ability->layout_get( array( 'post_id' => $id ) ) === $data, 'The same plain layout has different readers.' );
	};
	$read( 'none', array() );
	update_post_meta( $id, 'panels_data', $doc );
	$read( 'meta', array( null ) );
	$first                      = serialize_block( Blocks::block( $doc ) );
	$doc['widgets'][0]['title'] = 'Cliffs';
	$second                     = serialize_block( Blocks::block( $doc ) );
	$body                       = $first . "\n<!-- wp:paragraph --><p>Other block</p><!-- /wp:paragraph -->\n" . $second;
	$expect(
		wp_update_post(
			wp_slash(
				array(
					'ID'           => $id,
					'post_content' => $body,
				)
			)
		) === $id,
		'Store both blocks.'
	);
	$read( 'mixed', array( null, 0, 1 ) );
	delete_post_meta( $id, 'panels_data' );
	$read( 'block', array( 0, 1 ) );

	$request = new WP_REST_Request( 'GET', $route );
	$request->set_url_params( array( 'id' => (string) $id ) );
	$expect( $service->get_layout_permissions_check( $request ) === true, 'An editor needs permission.' );
	$raw = get_post_field( 'post_content', $id, 'raw' );
	$bad = array( $id . 'px', $id . '.4', $id . 'e0', true, -$id, 0, PHP_INT_MAX . '1', array( $id ), new stdClass(), null );
	foreach ( $bad as $offset => $invalid ) {
		$input = array( 'post_id' => $invalid );
		$args  = array( 'id' => $invalid );
		$expect( is_wp_error( $service->get_layout_permissions_check( $args ) ), "REST permission accepted malformed ID $offset." );
		$expect( is_wp_error( $service->get_layout( $args ) ), "Direct REST read accepted malformed ID $offset." );
		$expect( is_wp_error( $ability->layout_get( $input ) ), "Direct read accepted malformed ID $offset." );
		$expect(
			is_wp_error(
				$ability->layout_update(
					$input + array(
						'panels_data' => $doc,
						'block_index' => 0,
					)
				)
			),
			"Direct update accepted malformed ID $offset."
		);
	}
	foreach ( array( null, false, array(), new stdClass() ) as $missing ) {
		$expect( is_wp_error( $service->get_layout( $missing ) ) && is_wp_error( $ability->layout_get( $missing ) ) && is_wp_error( $ability->layout_update( $missing ) ), 'Missing request data must fail closed.' );
	}
	wp_set_current_user( 0 );
	$expect( is_wp_error( $service->get_layout_permissions_check( $request ) ), 'A guest has no permission.' );
	$expect( is_wp_error( $service->get_layout( $request ) ), 'The direct callback must check edit access itself.' );
	$expect( rest_do_request( new WP_REST_Request( 'GET', $route ) )->get_status() === 401, 'Anonymous request refused.' );
	$expect( is_wp_error( $ability->layout_get( array( 'post_id' => $id ) ) ), 'No access to a guest through the read ability.' );
	$expect(
		is_wp_error(
			$ability->layout_update(
				array(
					'post_id'     => $id,
					'panels_data' => $doc,
					'block_index' => 0,
				)
			)
		),
		'No guest edit through the update ability.'
	);
	wp_set_current_user( $owner );
	$expect( get_post_field( 'post_content', $id, 'raw' ) === $raw && ! metadata_exists( 'post', $id, 'panels_data' ), 'A refused operation changed one of the sources.' );

	// A PHP integration may pass both form values as decimal strings.
	$update = static function ( $position, $title ) use ( $ability, $doc, $id ) {
		$doc['widgets'][0]['title'] = $title;
		return $ability->layout_update(
			array(
				'post_id'     => (string) $id,
				'block_index' => $position,
				'panels_data' => $doc,
			)
		);
	};
	foreach ( array( '0e0', '0.1', '0px', '-1', '', false, array( 0 ), PHP_INT_MAX . '0' ) as $position ) {
		$result = $update( $position, 'Out of bounds' );
		$expect( ! is_wp_error( $result ) && $result['updated'] === false && get_post_field( 'post_content', $id, 'raw' ) === $raw, 'Malformed block positions cannot select a layout.' );
	}
	$titles = array( 'Pier', 'Cliffs' );
	foreach ( array( '0', '01', '00', '1' ) as $i => $position ) {
		$title  = 'Station ' . $i;
		$result = $update( $position, $title );
		$expect( ! is_wp_error( $result ) && $result['updated'] && $result['block_index'] === (int) $position, "Select decimal block position $position." );
		$titles[ (int) $position ] = $title;
		$data                      = $service->read_layouts( $id );
		$expect(
			array_map(
				static function ( $entry ) {
					return $entry['panels_data']['widgets'][0]['title'];
				},
				$data['layouts']
			) === $titles,
			'A different block was updated.'
		);
	}
} finally {
	wp_set_current_user( $owner );
	wp_delete_post( $id, true );
}
$removed = $service->read_layouts( $id );
$expect( is_wp_error( $removed ) && $removed->get_error_data()['status'] === 404, 'A removed post cannot look like an empty layout.' );

// An old Contact widget may have saved private settings alongside its public
// fields. Exercise both storage formats with and without its provider installed.
$markers          = array( 'demo-layout-only-two', 'demo-layout-only-three' );
$doc['widgets'][] = array(
	'panels_info' => array(
		'grid'  => 0,
		'cell'  => 0,
		'class' => 'SiteOrigin_Widgets_ContactForm_Widget',
	),
	'title'       => 'Tide enquiries',
	'fields'      => array(
		array(
			'type'  => 'name',
			'label' => 'Name',
		),
	),
	'spam'        => array(
		'recaptcha' => array(
			'use_captcha'   => 'v2',
			'site_key'      => 'demo-layout-public',
			'secret_key'    => $markers[0],
			'secret_key_v3' => $markers[1],
		),
	),
);
$request          = static function ( $path, $context, $include = null ) {
	$read = new WP_REST_Request( 'GET', $path );
	$read->set_param( 'context', $context );
	if ( $include ) {
		$read->set_param( 'include', array( $include ) );
	}
	return rest_do_request( $read );
};
foreach ( array( 'meta', 'block' ) as $kind ) {
	$portable = Portable::layout( $doc );
	$body     = $kind === 'block' ? serialize_block( Blocks::block( $doc ) ) : $portable;
	$page     = wp_insert_post(
		wp_slash(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Tide calendar',
				'post_content' => $body,
			)
		),
		true
	);
	$expect( $page && ! is_wp_error( $page ), 'Publish the layout fixture.' );
	try {
		if ( $kind === 'meta' ) {
			update_post_meta( $page, 'panels_data', wp_slash( $doc ) );
		}
		$path = '/wp/v2/pages/' . $page;
		$api  = '/siteorigin-panels/v1/layouts/' . $page;
		$edit = $request( $api, 'view' );
		$expect( $edit->get_status() === 200 && $edit->get_data()['source'] === $kind, 'An authorized editor needs the saved layout.' );
		$text = wp_json_encode( $edit->get_data() );
		foreach ( $markers as $marker ) {
			$expect( strpos( $text, $marker ) !== false && strpos( $portable, $marker ) === false, 'Only the editor can see private Contact settings.' );
		}
		wp_set_current_user( 0 );
		$expect( $request( $api, 'view' )->get_status() === 401 && $request( $path, 'edit' )->get_status() >= 400, 'Publishing a page does not grant editing access.' );
		$expect( is_wp_error( $ability->layout_get( array( 'post_id' => $page ) ) ), 'Public pages still require permission to read widget settings.' );
		foreach ( array( 'view', 'embed' ) as $context ) {
			foreach ( array( $request( $path, $context ), $request( '/wp/v2/pages', $context, $page ) ) as $visible ) {
				$json = wp_json_encode( $visible->get_data() );
				$expect( $visible->get_status() === 200 && false !== strpos( $json, 'Tide calendar' ), 'A visitor can read the published page.' );
				foreach ( $markers as $marker ) {
					$expect( false === strpos( $json, $marker ), "A private field reached the $kind page in $context context." );
				}
				if ( $context === 'view' ) {
					$expect( false !== strpos( $json, 'Sea forecast' ), 'Require actual page content in the public response.' );
				}
			}
		}
	} finally {
		wp_set_current_user( $owner );
		wp_delete_post( $page, true );
	}
}
WP_CLI::success( "$checks layout request checks passed." );
