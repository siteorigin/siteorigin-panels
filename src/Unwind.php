<?php
namespace SiteOrigin\Panels;

/** Several SiteOrigin themes lift a raw picture above an Image post before rendering. */
final class Unwind {
	private static $images = array();

	public static function theme( bool $checkFunctions = false ): bool {
		$theme = get_template();
		if ( ! in_array( $theme, array( 'siteorigin-unwind', 'siteorigin-north', 'siteorigin-corp', 'vantage' ), true ) ) {
			return false;
		}
		$prefix = str_replace( '-', '_', $theme );
		return ! $checkFunctions || ( function_exists( $prefix . '_get_image' ) && function_exists( $prefix . '_strip_image' ) );
	}

	/** REST assigns the requested format only after WordPress has written the body. */
	public static function imagePost( int $id, $format = null, $type = null ): bool {
		return 'image' === self::copyFormat( $id, $format, $type );
	}

	public static function copyFormat( int $id, $format = null, $type = null ): string {
		if ( ! self::theme() || 'post' !== ( $type ?? ( $id ? get_post_type( $id ) : '' ) ) ) {
			return '';
		}
		$format = $format ?? ( $id ? get_post_format( $id ) : '' );
		return 'image' === $format || ( 'video' === $format && 'siteorigin-unwind' === get_template() ) ? $format : '';
	}

	public static function copy( string $html, string $format ): string {
		if ( 'video' === $format ) {
			return ThemeVideo::addresses( $html );
		}
		return 'image' === $format ? self::label( $html ) : $html;
	}

	/**
	 * With the plugin switched off the theme moves the first image outside the
	 * entry. Leave its destination in the original link, without changing
	 * headings or importing the image's alt text into the visible copy.
	 */
	public static function label( string $html ): string {
		if ( false === stripos( $html, '<img' ) || false === stripos( $html, 'href' ) ) {
			return $html;
		}
		$tokens = wp_html_split( $html );
		foreach ( $tokens as $i => $token ) {
			if ( ! preg_match( '~^<img(?:\s|/?>)~i', $token ) ) {
				continue;
			}
			if ( ! preg_match( '~^<a\s+(.+)>$~is', $tokens[ $i - 2 ] ?? '', $anchor ) ||
				trim( $tokens[ $i - 1 ] ) !== '' || trim( $tokens[ $i + 1 ] ?? '' ) !== '' ||
				! preg_match( '~^</a\s*>$~i', $tokens[ $i + 2 ] ?? '' ) ) {
				break;
			}
			$attrs = wp_kses_hair( $anchor[1], wp_allowed_protocols() );
			if ( trim( $attrs['href']['value'] ?? '' ) !== '' ) {
				$tokens[ $i ] .= '<span>' . esc_html__( 'Open link', 'siteorigin-panels' ) . '</span>';
				return implode( '', $tokens );
			}
			break;
		}
		return $html;
	}

	public static function pages( $pages, $post ) {
		if ( ! is_array( $pages ) || ! $post instanceof \WP_Post || 'post' !== $post->post_type ||
			is_admin() || is_feed() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ||
			doing_filter( 'get_the_excerpt' ) || false === stripos( $post->post_content, '<img' ) ||
			! self::theme() || 'image' !== get_post_format( $post ) ) {
			return $pages;
		}

		// Classic replaces the entire generated copy. Leave imported HTML,
		// an archived layout or a disabled renderer entirely to the theme.
		$key = get_current_blog_id() . ':' . $post->ID;
		if ( 1 === count( $pages ) && reset( $pages ) === $post->post_content && Portable::recognizes( $post->post_content ) &&
			false !== has_filter( 'the_content', array( Plugin::single(), 'generate_post_content' ) ) &&
			Layout::complete( Layout::decode( Sources::classic( $post->ID ) ) ) ) {
			$pages[ key( $pages ) ] = self::defer( $post->post_content, $key );
			return $pages;
		}

		if ( ! Sources::hasLayout( $post ) || false === has_filter( 'the_content', 'do_blocks' ) ) {
			return $pages;
		}
		$type = \WP_Block_Type_Registry::get_instance()->get_registered( Editor::BLOCK );
		if ( ! $type || array( Blocks::single(), 'render_layout_block' ) !== $type->render_callback ) {
			return $pages;
		}
		foreach ( $pages as $index => $page ) {
			if ( is_string( $page ) && false !== stripos( $page, '<img' ) ) {
				$pages[ $index ] = BlockSpans::previewCopies(
					$page,
					'<img',
					static function ( $preview ) use ( $key ) {
						return self::defer( $preview, $key );
					}
				);
			}
		}
		return $pages;
	}

	/** The theme can keep the next native image. Return our original tags
	 * before the content filters, even if an extension vetoes rendering. */
	private static function defer( string $html, string $key ): string {
		return preg_replace_callback(
			'/<img\b[^>]*>/i',
			static function ( $match ) use ( $key ) {
				if ( ! isset( self::$images[ $key ][ $match[0] ] ) ) {
					self::$images[ $key ][ $match[0] ] = '<!--sop-unwind-' . wp_generate_uuid4() . '-->';
				}
				return self::$images[ $key ][ $match[0] ];
			},
			$html
		);
	}

	public static function restore( $content ) {
		if ( is_string( $content ) && false !== strpos( $content, '<!--sop-unwind-' ) ) {
			$key = get_current_blog_id() . ':' . get_the_ID();
			if ( isset( self::$images[ $key ] ) ) {
				return strtr( $content, array_flip( self::$images[ $key ] ) );
			}
		}
		return $content;
	}
}
