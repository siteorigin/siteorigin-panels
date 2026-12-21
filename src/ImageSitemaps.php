<?php
namespace SiteOrigin\Panels;

/** Supplement each provider's image list without writing to its index. */
final class ImageSitemaps {
	private static $rankPost = 0;

	/** Yoast first scans raw HTML, before providing a post ID. Skip known
	 * Layout mirrors here so a migrated site does not also list the old URL.
	 * All surrounding blocks stay byte-for-byte intact. */
	public static function withoutMirrors( $content ) {
		if ( ! is_string( $content ) || stripos( $content, '<img' ) === false || ! has_block( Editor::BLOCK, $content ) ) {
			return $content;
		}
		try {
			return Rollback::prepare( $content );
		} catch ( \InvalidArgumentException $error ) {
			return $content;
		}
	}

	/** Rank Math parses this HTML and calls the list filter immediately afterwards. */
	public static function rankContent( $content, $id ) {
		$page           = $id ? get_post( $id ) : null;
		$markup         = Seo::media( null, $page );
		self::$rankPost = $markup !== null ? (int) $page->ID : 0;
		return $markup ?? $content;
	}

	/** Keep distinct provider metadata, even if two descriptions share an image. */
	public static function rankImages( $list, $id ) {
		$rendered       = self::$rankPost;
		self::$rankPost = 0;
		$id             = $id->ID ?? $id;
		if ( ! $rendered || ! is_numeric( $id ) || $rendered !== (int) $id || ! is_array( $list ) || count( $list ) < 2 ) {
			return $list;
		}
		$seen = array();
		foreach ( $list as $key => $image ) {
			$url = is_array( $image ) ? ( $image['src'] ?? null ) : null;
			if ( is_string( $url ) && $url !== '' ) {
				if ( isset( $seen[ $url ] ) && $seen[ $url ] === $image ) {
					unset( $list[ $key ] );
				} else {
					$seen[ $url ] = $image;
				}
			}
		}
		return $list;
	}

	private static function sources( string $html ): \Generator {
		$hidden = '~(?:^|;)\s*(?:display\s*:\s*none|visibility\s*:\s*hidden)\b~i';
		if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
			$tags = new \WP_HTML_Tag_Processor( $html );
			while ( $tags->next_tag( 'IMG' ) ) {
				if ( $tags->get_attribute( 'hidden' ) !== null || preg_match( $hidden, (string) $tags->get_attribute( 'style' ) ) ) {
					continue;
				}
				yield $tags->get_attribute( 'data-src' ) ?: $tags->get_attribute( 'src' );
			}
		} elseif ( $html !== '' && class_exists( 'DOMDocument' ) ) {
			$doc = new \DOMDocument();
			$doc->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
			foreach ( $doc->getElementsByTagName( 'img' ) as $tag ) {
				if ( $tag->hasAttribute( 'hidden' ) || preg_match( $hidden, $tag->getAttribute( 'style' ) ) ) {
					continue;
				}
				yield $tag->getAttribute( 'data-src' ) ?: $tag->getAttribute( 'src' );
			}
		}
	}

	private static function url( $candidate ): string {
		if ( ! is_string( $candidate ) || trim( $candidate ) === '' ) {
			return '';
		}
		$candidate = trim( $candidate );
		if ( strpos( $candidate, '//' ) === 0 ) {
			$candidate = set_url_scheme( $candidate );
		} elseif ( strpos( $candidate, '/' ) === 0 ) {
			// A root-relative image starts at the host, even on a subsite.
			$home      = wp_parse_url( home_url() );
			$candidate = $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . $candidate;
		} elseif ( ! preg_match( '~^https?://~i', $candidate ) ) {
			return '';
		}
		$url   = esc_url_raw( $candidate, array( 'http', 'https' ) );
		$parts = wp_parse_url( $url );
		return ! empty( $parts['host'] ) && ! isset( $parts['user'] ) && ! isset( $parts['pass'] ) ? $url : '';
	}

	private static function imageUrls( $post ): array {
		$html = Seo::media( '', $post );
		if ( ! $html ) {
			return array();
		}
		// Widgets Bundle 2 resolves native widget blocks at a later priority
		// with their parent visibility and current settings. The serialized
		// fallback beside a Layout may still describe an older image.
		if ( is_callable( array( \SiteOrigin\Widgets\Indexing::class, 'withoutWidgets' ) ) ) {
			$html = \SiteOrigin\Widgets\Indexing::withoutWidgets( $html );
		}
		$urls = array();
		foreach ( self::sources( $html ) as $raw ) {
			$url = self::url( $raw );
			if ( $url ) {
				$urls[ $url ] = $url;
			}
		}
		return $urls;
	}

	/** AIOSEO already renders blocks. Supplement only a missing or partial classic mirror. */
	public static function classicImages( $list, $row ) {
		$id = $row->ID ?? null;
		if ( ! is_array( $list ) || ! is_numeric( $id ) || $id <= 0 || ! Sources::classic( (int) $id ) ) {
			return $list;
		}
		// Scheduled scans pass a partial row. Resolve the full post for visibility.
		$urls = self::imageUrls( get_post( (int) $id ) );
		if ( ! $urls ) {
			return $list;
		}
		$helper = function_exists( 'aioseo' ) ? ( aioseo()->helpers ?? null ) : null;
		$seen   = array();
		foreach ( $list as $item ) {
			$seen[ self::url( $item ) ] = true;
		}
		foreach ( $urls as $url ) {
			$original = is_callable( array( $helper, 'removeImageDimensions' ) ) ? self::url( $helper->removeImageDimensions( $url ) ) : $url;
			if ( $original && ! isset( $seen[ $original ] ) && ! isset( $seen[ $url ] ) ) {
				$list[]            = $original;
				$seen[ $original ] = true;
			}
		}
		return $list;
	}

	/** SEOPress sends the current URL fragment just before closing its <url> tag. */
	public static function xmlImages( $xml, $page ) {
		$id = $page->ID ?? $page;
		if ( ! is_string( $xml ) || $xml === '' || ! is_numeric( $id ) || $id <= 0 || get_post_meta( (int) $id, '_seopress_robots_imageindex', true ) === 'yes' ) {
			return $xml;
		}
		$urls = self::imageUrls( get_post( (int) $id ) );
		if ( ! $urls ) {
			return $xml;
		}
		$wanted  = array();
		$aliases = array();
		$site    = wp_parse_url( home_url() );
		foreach ( $urls as $url ) {
			$value = self::url( apply_filters( 'seopress_sitemaps_single_img_url', $url ) );
			$path  = preg_replace( '~[?#].*$~', '', $value );
			if ( ! $path ) {
				continue;
			}
			$wanted[ $path ] = true;
			// SEOPress can drop an explicit port when rebuilding the URL.
			// Only repair a match to this site's own image.
			if ( isset( $site['port'] ) && wp_parse_url( $path, PHP_URL_PORT ) === $site['port'] && wp_parse_url( $path, PHP_URL_HOST ) === $site['host'] ) {
				$aliases[ str_replace( '://' . $site['host'] . ':' . $site['port'] . '/', '://' . $site['host'] . '/', $path ) ] = $path;
			}
		}
		$aliases = array_diff_key( $aliases, $wanted );
		$offset  = (int) strrpos( $xml, '<url>' );
		$current = preg_replace_callback(
			'~<image:loc>(.*?)</image:loc>~s',
			static function ( $match ) use ( &$wanted, $aliases ) {
				$raw    = preg_replace( '~^<!\[CDATA\[(.*)\]\]>$~s', '$1', trim( $match[1] ) );
				$source = self::url( wp_specialchars_decode( $raw, ENT_QUOTES ) );
				$path   = preg_replace( '~[?#].*$~', '', $source );
				if ( isset( $aliases[ $path ], $wanted[ $aliases[ $path ] ] ) ) {
					$path = $aliases[ $path ];
					unset( $wanted[ $path ] );
					return '<image:loc>' . esc_xml( $path ) . '</image:loc>';
				}
				unset( $wanted[ $path ] );
				return $match[0];
			},
			substr( $xml, $offset )
		);
		if ( ! is_string( $current ) ) {
			return $xml;
		}
		foreach ( array_keys( $wanted ) as $path ) {
			$current .= '<image:image><image:loc>' . esc_xml( $path ) . '</image:loc></image:image>';
		}
		return substr( $xml, 0, $offset ) . $current;
	}

	public static function yoast( $list, $id ) {
		$post = $id ? get_post( $id ) : null;
		if ( ! is_array( $list ) ) {
			return $list;
		}
		$seen = array();
		foreach ( $list as $item ) {
			if ( is_array( $item ) ) {
				$seen[ self::url( $item['src'] ?? null ) ] = true;
			}
		}
		foreach ( self::imageUrls( $post ) as $url ) {
			if ( isset( $seen[ $url ] ) ) {
				continue;
			}
			$seen[ $url ] = true;
			$source       = apply_filters( 'wpseo_xml_sitemap_img_src', $url, $post );
			$item         = apply_filters( 'wpseo_xml_sitemap_img', array( 'src' => $source ), $post );
			$final        = is_array( $item ) ? self::url( $item['src'] ?? null ) : '';
			if ( is_array( $item ) && $final && ( $final === $url || ! isset( $seen[ $final ] ) ) ) {
				$item['src']    = $final;
				$list[]         = $item;
				$seen[ $final ] = true;
			}
		}
		return $list;
	}
}
