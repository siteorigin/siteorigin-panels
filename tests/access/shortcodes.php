<?php
/** Classic excerpts and raw REST reads can bypass the normal content pagination filter. */
use SiteOrigin\Panels\Blocks;

return static function ( array $layout, callable $expect ) {
	$owner                        = $GLOBALS['shortcode_tags']['toggle_visibility'] ?? null;
	$admin                        = get_current_user_id();
	$prior                        = $GLOBALS['post'] ?? null;
	$query                        = $GLOBALS['wp_query'];
	$main                         = $GLOBALS['wp_the_query'];
	$created                      = array();
	$pair                         = '[toggle_visibility logged="in"]Protected crossing[/toggle_visibility]';
	$manual                       = "Outward $pair homeward";
	$paragraph                    = '<!-- wp:paragraph --><p>' . $manual . '</p><!-- /wp:paragraph -->';
	$layout['widgets'][0]['text'] = 'Ferry times';
	$block                        = serialize_block( Blocks::block( $layout ) );
	$group                        = '<!-- wp:group --><div class="wp-block-group">' . $paragraph . $block . '</div><!-- /wp:group -->';
	$restore                      = static function () use ( $owner ) {
		remove_shortcode( 'toggle_visibility' );
		if ( null !== $owner ) {
			add_shortcode( 'toggle_visibility', $owner );
		}
	};
	$check                        = static function ( $value, $where ) use ( $expect ) {
		$expect( false === strpos( $value, 'Protected crossing' ) && false === strpos( $value, 'toggle_visibility' ), "Omit reader-specific text from $where." );
		$expect( false !== strpos( $value, 'Outward' ) && false !== strpos( $value, 'homeward' ), "Keep public neighbors in $where." );
	};
	try {
		remove_shortcode( 'toggle_visibility' );
		foreach ( array(
			'classic' => 'Ferry times',
			'layout'  => $block,
			'group'   => $group,
		) as $kind => $body ) {
			wp_set_current_user( $admin );
			$id = wp_insert_post(
				wp_slash(
					array(
						'post_status'  => 'publish',
						'post_type'    => 'post',
						'post_title'   => 'Tide tables',
						'post_content' => $body,
						'post_excerpt' => $manual,
					)
				),
				true
			);
			$expect( is_int( $id ) && $id > 0, "Create $kind for summary checks." );
			$created[] = $id;
			if ( 'classic' === $kind ) {
				update_post_meta( $id, 'panels_data', $layout );
			}
			$post                      = get_post( $id );
			$GLOBALS['wp_query']       = new WP_Query();
			$GLOBALS['wp_the_query']   = $GLOBALS['wp_query'];
			$GLOBALS['post']           = $post;
			$GLOBALS['wp_query']->post = $post;
			$GLOBALS['wp_query']->setup_postdata( $post );
			wp_set_current_user( 0 );
			$check( get_the_excerpt( $post ), "a manual $kind excerpt" );
			if ( 'group' === $kind ) {
				$check( apply_filters( 'the_content', $body ), 'the full Group' );
				$expect( false !== strpos( apply_filters( 'the_content', $body ), 'Ferry times' ), 'Keep a Layout next to a paragraph.' );
			}
			$request = new WP_REST_Request( 'GET', '/wp/v2/posts/' . $id );
			$request->set_param( '_fields', 'content.rendered,excerpt.rendered' );
			$response = rest_do_request( $request );
			$expect( 200 === $response->get_status(), "Read the public $kind post." );
			$record = $response->get_data();
			$check( $record['excerpt']['rendered'], "the $kind REST excerpt" );
			if ( 'group' === $kind ) {
				$check( $record['content']['rendered'], 'the Group REST body' );
			}
			$expect( get_post( $id )->post_content === $post->post_content && get_post( $id )->post_excerpt === $manual, 'Leave the editable source intact.' );

			foreach ( array( '[[toggle_visibility]]Example[[/toggle_visibility]]', '[[toggle_visibility]Example[/toggle_visibility]]', "<code>$pair</code>", "<pre>$pair</pre>" ) as $literal ) {
				$expect( apply_filters( 'get_the_excerpt', $literal, $post ) === $literal, 'Leave a literal shortcode example in a manual summary.' );
			}
			$expect( '' === trim( apply_filters( 'get_the_excerpt', $pair, $post ) ), 'A private manual excerpt cannot trigger a replacement from the post body.' );
			add_shortcode( 'toggle_visibility', '__return_empty_string' );
			$expect( $manual === get_the_excerpt( $post ), 'Leave another provider’s manual summary policy intact.' );
			remove_shortcode( 'toggle_visibility' );
		}
	} finally {
		$restore();
		wp_set_current_user( $admin );
		$GLOBALS['post']         = $prior;
		$GLOBALS['wp_query']     = $query;
		$GLOBALS['wp_the_query'] = $main;
		if ( $prior instanceof WP_Post && $query instanceof WP_Query ) {
			$query->setup_postdata( $prior );
		}
		foreach ( $created as $id ) {
			wp_delete_post( $id, true );
		}
	}
};
