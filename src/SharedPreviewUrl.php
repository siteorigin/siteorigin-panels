<?php
namespace SiteOrigin\Panels;

/** Identify a Yoast preview's source without relying on the REST request's global post. */
final class SharedPreviewUrl {
	public static function post( $address ) {
		if ( ! is_string( $address ) || ! preg_match( '~^https?://~i', $address ) ) {
			return null;
		}
		$url   = esc_url_raw( utf8_uri_encode( $address ) );
		$parts = wp_parse_url( $url );
		if ( empty( $parts['host'] ) ) {
			return null;
		}
		$host  = strtolower( $parts['host'] );
		$local = array( wp_parse_url( home_url(), PHP_URL_HOST ), wp_parse_url( site_url(), PHP_URL_HOST ) );
		if ( ! in_array( $host, array_map( 'strtolower', $local ), true ) ) {
			return null;
		}
		if ( trailingslashit( home_url() ) === $url && 'page' === get_option( 'show_on_front' ) ) {
			$front = (int) get_option( 'page_on_front' );
			return $front > 0 ? get_post( $front ) : null;
		}
		// Yoast may resolve an old slug or a translated permalink. Use the
		// object it actually indexed, including its distinction between terms and posts.
		if ( function_exists( 'YoastSEO' ) ) {
			$api = YoastSEO()->meta;
			if ( is_callable( array( $api, 'for_url' ) ) ) {
				$meta = $api->for_url( $url );
				if ( $meta instanceof \Yoast\WP\SEO\Surfaces\Values\Meta ) {
					$source = $meta->indexable;
					if ( $source && ! empty( $source->object_type ) ) {
						$id = 'post' === $source->object_type ? Layout::positiveInt( $source->object_id, true ) : 0;
						return $id ? get_post( $id ) : null;
					}
				}
			}
		}
		// Resolve the path before trying a query-string permalink. Yoast ignores
		// the query, whereas url_to_postid gives a ?p= parameter precedence.
		$base   = wp_parse_url( home_url() );
		$path   = $parts['path'] ?? '/';
		$origin = $base['scheme'] . '://' . $base['host'] . ( isset( $base['port'] ) ? ':' . $base['port'] : '' );
		$id     = url_to_postid( $origin . $path );
		if ( ! $id && ! empty( $parts['query'] ) ) {
			$id = url_to_postid( $origin . $path . '?' . $parts['query'] );
		}
		return $id > 0 ? get_post( $id ) : null;
	}
}
