<?php
/** The provider can request a listing description or schema from a different page. */
use SiteOrigin\Panels\Blocks;

return static function ( callable $create, callable $expect, array $layout ) {
	global $post;
	$host  = $create();
	$outer = $layout;
	array_pop( $outer['widgets'] );
	$outer['widgets'][0]['content'] = '<p>Surrounding page</p>';
	update_post_meta( $host, 'panels_data', wp_slash( $outer ) );
	$post = get_post( $host );
	setup_postdata( $post );
	$prior = $post;
	foreach ( array( 'classic', 'block', 'native' ) as $format ) {
		$id = $create( 'event_listing' );
		if ( 'classic' === $format ) {
			update_post_meta( $id, 'panels_data', wp_slash( $layout ) );
		} elseif ( 'block' === $format ) {
			wp_update_post(
				wp_slash(
					array(
						'ID'           => $id,
						'post_content' => serialize_block( Blocks::block( $layout ) ),
					)
				)
			);
		}
		$target   = get_post( $id );
		$expected = 'native' === $format ? 'Before the hike' : 'New trail bulletin';
		$views    = array( wpem_get_event_description( $id ) );
		if ( function_exists( 'event_manager_get_event_listing_structured_data' ) ) {
			$data    = event_manager_get_event_listing_structured_data( $target );
			$views[] = $data['description'];
		}
		foreach ( $views as $view ) {
			$expect( strpos( $view, $expected ) !== false && strpos( $view, 'Surrounding page' ) === false, "The $format listing described the surrounding page." );
		}
		$expect( $post === $prior && get_the_ID() === $host && get_post( $id )->post_content === $target->post_content, 'A description changed the host or listing.' );
		$post = $target;
		setup_postdata( $target );
		try {
			$own = wpem_get_event_description( $target );
			$expect( strpos( $own, $expected ) !== false && strpos( $own, 'wp:siteorigin-panels/layout-block' ) === false, "The $format listing description did not resolve its own body." );
			$expect( apply_filters( 'event_manager_get_event_description', 'Provider choice', $target ) === 'Provider choice', 'The listing replaced an existing description.' );
		} finally {
			$post = $prior;
			setup_postdata( $prior );
		}
		wp_update_post(
			array(
				'ID'            => $id,
				'post_password' => wp_generate_password( 12 ),
			)
		);
		$expect( wpem_get_event_description( $id ) === '', 'A protected event exposed a page description.' );
	}
	$expect( apply_filters( 'event_manager_get_event_description', 'Original text', $prior ) === 'Original text', 'A non-listing argument replaced the description.' );
};
