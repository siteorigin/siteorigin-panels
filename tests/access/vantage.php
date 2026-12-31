<?php
/** Only the main article can replace a null returned by the Vantage Video template. */
use SiteOrigin\Panels\ThemeVideo;

return static function ( int $id, string $body, callable $expect ) {
	$globals                  = array( 'wp_query', 'wp_the_query', 'post', 'page', 'pages', 'multipage', 'more', 'numpages', 'id', 'authordata', 'currentday', 'currentmonth' );
	$before                   = array_intersect_key( $GLOBALS, array_flip( $globals ) );
	$query                    = new WP_Query();
	$article                  = get_post( $id );
	$article->post_content    = $body;
	$query->is_singular       = true;
	$query->is_single         = true;
	$query->queried_object    = $article;
	$query->queried_object_id = $id;
	$query->post              = $article;
	try {
		$GLOBALS['wp_query']     = $query;
		$GLOBALS['wp_the_query'] = $query;
		$GLOBALS['post']         = $article;
		$query->setup_postdata( $article );
		$expect( null === ThemeVideo::vantage( null ), 'A caller outside the main loop cannot restore the body.' );
		$query->in_the_loop = true;
		$read               = get_the_content();
		$expect( '' !== $read && $read === ThemeVideo::vantage( null ), 'Restore a Layout when Vantage has no embeddable link.' );
		foreach ( array( false, '0', '', 'Theme text', $read ) as $incoming ) {
			$expect( $incoming === ThemeVideo::vantage( $incoming ), 'Never replace intentional output from the theme or a plugin.' );
		}
		$query->queried_object_id = $id + 1;
		$expect( null === ThemeVideo::vantage( null ), 'A secondary post is independent.' );
		$query->queried_object_id = $id;
		$GLOBALS['wp_the_query']  = new WP_Query();
		$expect( null === ThemeVideo::vantage( null ), 'A secondary loop does not own the main body.' );
		$GLOBALS['wp_the_query'] = $query;
		$query->is_feed          = true;
		$expect( null === ThemeVideo::vantage( null ), 'Leave feeds unchanged.' );
		$query->is_feed         = false;
		$article->post_password = 'local-example';
		$expect( null === ThemeVideo::vantage( null ), 'An inaccessible document is never substituted into an empty slot.' );
		$article->post_password = '';
		$article->post_content  = 'Ordinary WordPress content';
		$expect( null === ThemeVideo::vantage( null ), 'Leave the native template alone.' );
	} finally {
		foreach ( $globals as $key ) {
			if ( array_key_exists( $key, $before ) ) {
				$GLOBALS[ $key ] = $before[ $key ];
			} else {
				unset( $GLOBALS[ $key ] );
			}
		}
	}
};
