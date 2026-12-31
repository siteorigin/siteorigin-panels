<?php
namespace SiteOrigin\Panels;

/**
 * Gallery templates inspect shortcodes before WordPress renders blocks.
 * A shortcode inside a Layout setting belongs to the widget renderer.
 */
final class ThemeGalleries {
	public static function register() {
		if ( Unwind::theme() && function_exists( str_replace( '-', '_', get_template() ) . '_strip_gallery' ) ) {
			add_filter( 'get_post_galleries', array( self::class, 'native' ), 2, 2 );
			add_filter( 'content_pagination', array( self::class, 'pages' ), 21, 2 );
		}
	}

	private static function applies( $post ): bool {
		return $post instanceof \WP_Post && 'post' === $post->post_type &&
			false !== strpos( $post->post_content, '[gallery' ) && Sources::hasLayout( $post ) &&
			'gallery' === get_post_format( $post ) && Unwind::theme();
	}

	/**
	 * Core emits one result per shortcode, then appends native Gallery blocks.
	 * Keep the original indices. The Bundle may have handled its own entries.
	 */
	public static function native( $items, $post ) {
		if ( ! is_array( $items ) || ! $items || ! self::applies( $post ) ) {
			return $items;
		}
		if ( Audience::document( $post->ID ) || post_password_required( $post ) ) {
			return array();
		}
		$source = $post->post_content;
		if ( ! preg_match_all( '/' . get_shortcode_regex() . '/s', $source, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return $items;
		}
		$ranges = BlockSpans::attributes( $source );
		$slot   = 0;
		$key    = 0;
		foreach ( $matches as $entry ) {
			if ( 'gallery' !== $entry[2][0] ) {
				continue;
			}
			$offset = $entry[0][1];
			while ( isset( $ranges[ $slot ] ) && $offset >= $ranges[ $slot ][0] + strlen( $ranges[ $slot ][1] ) ) {
				++$slot;
			}
			if ( ! isset( $ranges[ $slot ] ) ) {
				break;
			}
			if ( $offset >= $ranges[ $slot ][0] ) {
				unset( $items[ $key ] );
			}
			++$key;
		}
		return $items;
	}

	/** Mask raw brackets while the theme strips its featured shortcode. The
	 * JSON decoder gives the block its original value without a second pass. */
	public static function pages( $pages, $post ) {
		if ( ! is_array( $pages ) || ! self::applies( $post ) || is_admin() || is_feed() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return $pages;
		}
		foreach ( $pages as $index => $page ) {
			if ( is_string( $page ) ) {
				$pages[ $index ] = self::protect( $page );
			}
		}
		return $pages;
	}

	/**
	 * JSON escapes survive plugin deactivation. Preserve an unchanged historical
	 * block on a sibling edit, even on a site that has never refreshed its copies.
	 */
	public static function protect( string $body, string $prior = '' ): string {
		if ( $body === $prior || ( false === strpos( $body, '[gallery' ) && false === strpos( $body, '[/gallery' ) ) || ! Sources::hasLayout( $body ) ) {
			return $body;
		}
		$kept = array();
		if ( false !== strpos( $prior, 'gallery' ) ) {
			foreach ( BlockSpans::attributes( $prior ) as $range ) {
				$json          = $range[1];
				$kept[ $json ] = ( $kept[ $json ] ?? 0 ) + 1;
			}
		}
		$output = '';
		$offset = 0;
		foreach ( BlockSpans::attributes( $body ) as $range ) {
			list( $start, $json ) = $range;
			if ( ! empty( $kept[ $json ] ) ) {
				--$kept[ $json ];
				continue;
			}
			$masked = preg_replace( '~\[(?=/?gallery(?![\w-]))~', '\u005b', $json );
			if ( $json !== $masked && is_string( $masked ) ) {
				$output .= substr( $body, $offset, $start - $offset ) . $masked;
				$offset  = $start + strlen( $json );
			}
		}
		return $offset ? $output . substr( $body, $offset ) : $body;
	}
}
