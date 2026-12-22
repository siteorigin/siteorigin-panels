<?php
/** Run through WP-CLI against a separate, disposable HTTP server with one real SEO plugin. */
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Compatibility;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\SharedDescriptions;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'local' !== wp_get_environment_type() ||
	! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! WP_HTTP_BLOCK_EXTERNAL || ! current_user_can( 'manage_options' ) ||
	'1' !== getenv( 'WP_ALLOW_WRITES' ) || ! preg_match( '~^http://127\.0\.0\.1:[0-9]+$~D', home_url() ) ||
	home_url() !== site_url() || ! get_option( 'permalink_structure' ) ) {
	throw new RuntimeException( 'Use a local loopback server with pretty permalinks, external requests blocked and WP_ALLOW_WRITES=1.' );
}
$providers = array_keys( array_filter( Compatibility::seo() ) );
if ( count( $providers ) !== 1 || ! isset( SharedDescriptions::FIELDS[ $providers[0] ] ) ) {
	throw new RuntimeException( 'Activate one supported SEO plugin on the test site.' );
}
$provider = $providers[0];
$yoast    = 'yoast' === $provider;
$api      = $yoast || 'aioseo' === $provider;
$checks   = 0;
$expect   = static function ( $ok, $message ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
$run      = wp_generate_password( 16, false );
$headline = 'Walking guide ' . $run;
$marked   = 'AccessTrail' . $run;
$public   = 'InformationDesk' . $run;
$chosen   = 'RiverRoute' . $run;
$ids      = array();
$read     = static function ( $url, $json = false ) {
	if ( ! is_string( $url ) || strpos( $url, home_url( '/' ) ) !== 0 ) {
		throw new RuntimeException( 'Expected a request on the local test site.' );
	}
	$response = wp_remote_get(
		$url,
		array(
			'timeout'     => 15,
			'redirection' => 0,
			'cookies'     => array(),
		)
	);
	if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
		throw new RuntimeException( 'Expected a successful public response on the fixture server.' );
	}
	$body = wp_remote_retrieve_body( $response );
	if ( ! $json ) {
		return $body;
	}
	$data = json_decode( $body, true );
	if ( ! is_array( $data ) ) {
		throw new RuntimeException( 'Expected a JSON response.' );
	}
	return $data;
};
// The Yoast URL lookup removes the port. Match that index format for these
// test records only, while sending requests to the original loopback port.
$index     = static function ( $link, $target ) use ( $headline ) {
	$page = get_post( $target );
	return $page && 0 === strpos( $page->post_title, $headline ) ? str_replace( home_url( '/' ), 'http://127.0.0.1/', $link ) : $link;
};
$paragraph = '<!-- wp:paragraph --><p>' . $marked . ' booking details.</p><!-- /wp:paragraph -->';
$photo     = '<!-- wp:image --><figure class="wp-block-image"><img src="' . esc_url( includes_url( 'images/w-logo-blue-white-bg.png' ) . '?walk=' . $marked ) . '" alt="' . $marked . '"></figure><!-- /wp:image -->';
$layout    = serialize_block(
	Blocks::block(
		array(
			'grids'      => array( array( 'cells' => 1 ) ),
			'grid_cells' => array(
				array(
					'grid'   => 0,
					'weight' => 1,
				),
			),
			'widgets'    => array(
				array(
					'text'        => $public,
					'panels_info' => array(
						'class' => 'WP_Widget_Text',
						'grid'  => 0,
						'cell'  => 0,
					),
				),
			),
		)
	)
);
$rule      = '<!-- wp:group {"siteoriginPremium":{"disable_logged_out":true}} --><div class="wp-block-group">' . $paragraph . $photo . '</div><!-- /wp:group -->';
$sources   = array(
	'ordinary'    => $paragraph . $photo . $layout,
	'conditional' => $rule . $layout,
	'hidden'      => str_replace( '"siteoriginPremium":{"disable_logged_out":true}', '"metadata":{"blockVisibility":false}', $rule ) . $layout,
	'authored'    => $rule . $layout,
	'whole'       => $paragraph . $layout,
);
$fields    = array_flip( SharedDescriptions::PUBLIC_FIELDS );
$verify    = static function ( $data, $key ) use ( $expect, $fields, $marked, &$ids ) {
	$expect( $data['id'] === $ids[ $key ], 'Expected the requested item in the REST response.' );
	$expect( (bool) array_intersect_key( $data, $fields ) === ( 'ordinary' === $key ), 'Incorrect provider fields in ' . $key . '.' );
	$expect( 'ordinary' === $key || false === strpos( wp_json_encode( $data ), $marked ), 'Restricted text in a public REST response.' );
};
try {
	if ( $yoast ) {
		add_filter( 'Yoast\WP\SEO\should_index_indexables', '__return_true' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Provider API.
		add_filter( 'page_link', $index, 99, 2 );
	}
	foreach ( $sources as $key => $body ) {
		$id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => 'page',
					'post_status'  => 'publish',
					'post_title'   => $headline . ' ' . $key,
					'post_content' => $body,
					'post_excerpt' => 'authored' === $key ? $chosen : '',
				)
			),
			true
		);
		$expect( is_int( $id ) && $id > 0, 'Could not create the temporary page.' );
		$ids[ $key ] = $id;
		if ( 'whole' === $key ) {
			update_post_meta(
				$id,
				'siteorigin_premium_meta',
				array(
					'toggle_visibility' => array(
						'action' => 'disable_logged_out',
						'target' => 'content',
					),
				)
			);
			foreach ( SharedDescriptions::FIELDS[ $provider ] as $field ) {
				update_post_meta( $id, $field, $marked );
			}
		}
	}
	remove_filter( 'page_link', $index, 99 );
	remove_filter( 'Yoast\WP\SEO\should_index_indexables', '__return_true' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Provider API.
	foreach ( $ids as $key => $id ) {
		$before = Documents::read( $id );
		$url    = get_permalink( $id );
		$page   = $read( $url );
		$expect( false !== strpos( $page, '</head>' ) && false !== strpos( $page, $run ), 'Expected the actual temporary page.' );
		list( $header, $body ) = explode( '</head>', $page, 2 );
		$expect( ( 'ordinary' === $key ) === ( false !== strpos( $header, $marked ) ), 'Public head mismatch for ' . $key . '.' );
		$expect( ( 'authored' === $key ) === ( false !== strpos( $header, $chosen ) ), 'Public excerpt mismatch for ' . $key . '.' );
		$expect( ( 'whole' !== $key ) === ( false !== strpos( wp_strip_all_tags( $body ), $public ) ), 'Unexpected visible Layout text for ' . $key . '.' );
		if ( $api ) {
			$route = rest_url( 'wp/v2/pages/' . $id );
			$verify( $read( $route, true ), $key );
			$verify( $read( add_query_arg( '_fields', implode( ',', array_merge( array( 'id' ), array_keys( $fields ) ) ), $route ), true ), $key );
		}
		if ( $yoast ) {
			$local = $url . '?page_id=' . $ids['ordinary'] . '#walk';
			$head  = $read( add_query_arg( 'url', rawurlencode( $local ), rest_url( 'yoast/v1/get_head' ) ), true );
			$expect( 200 === $head['status'] && ( 'ordinary' === $key ) === (bool) ( ! empty( $head['html'] ) || ! empty( $head['json'] ) ), 'The separate provider head did not match the indexed post.' );
		}
		$expect( Documents::read( $id ) === $before, 'A preview changed the saved document.' );
	}
	if ( $api ) {
		$items = $read( add_query_arg( 'include', implode( ',', $ids ), rest_url( 'wp/v2/pages' ) ), true );
		$expect( count( $items ) === count( $ids ), 'The list did not return every test page.' );
		foreach ( $items as $item ) {
			$verify( $item, array_search( $item['id'], $ids, true ) );
		}
	}
	WP_CLI::success( $checks . ' public metadata checks passed with ' . $provider . '.' );
} finally {
	remove_filter( 'page_link', $index, 99 );
	remove_filter( 'Yoast\WP\SEO\should_index_indexables', '__return_true' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Provider API.
	foreach ( $ids as $id ) {
		wp_delete_post( $id, true );
	}
}
