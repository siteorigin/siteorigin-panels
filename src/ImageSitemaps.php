<?php
namespace SiteOrigin\Panels;

/** Supplement each provider's image list without writing to its index. */
final class ImageSitemaps {
	private static $rankPost     = 0;
	private static $rankExcluded = array();

	/** Yoast first scans raw HTML, before providing a post ID. Skip known
	 * Layout mirrors here so a migrated site does not also list the old URL.
	 * All surrounding blocks stay byte-for-byte intact. */
	public static function withoutMirrors( $content ) {
		if ( ! is_string( $content ) || stripos( $content, '<img' ) === false || ! Sources::hasLayout( $content ) ) {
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
		$page     = Seo::post( $id );
		$excluded = array();
		$markup   = Seo::media( null, $page, $excluded );
		if ( $excluded && $markup ) {
			foreach ( self::sources( $markup ) as $src ) {
				unset( $excluded[ MediaReview::address( self::url( $src ) ) ] );
			}
		}
		self::$rankPost     = $markup !== null ? (int) $page->ID : 0;
		self::$rankExcluded = $excluded;
		return $markup ?? $content;
	}

	/** Keep distinct provider metadata, even if two descriptions share an image. */
	public static function rankImages( $list, $id ) {
		$rendered           = self::$rankPost;
		$excluded           = self::$rankExcluded;
		self::$rankPost     = 0;
		self::$rankExcluded = array();
		$id                 = Layout::positiveInt( $id->ID ?? $id, true );
		if ( ! $rendered || $rendered !== $id || ! is_array( $list ) ) {
			return $list;
		}
		$list = self::withoutExcluded( $list, $excluded );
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

	/** Only remove an exact attachment URL. Preserve unrelated provider entries and metadata. */
	private static function withoutExcluded( array $items, array $excluded ): array {
		if ( ! $excluded ) {
			return $items;
		}
		foreach ( $items as $key => $entry ) {
			$raw = is_array( $entry ) ? ( $entry['src'] ?? null ) : $entry;
			if ( isset( $excluded[ MediaReview::address( self::url( $raw ) ) ] ) ) {
				unset( $items[ $key ] );
			}
		}
		return $items;
	}

	private static function imageUrls( $post, array &$excluded ): array {
		$html = Seo::media( '', $post, $excluded );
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
				// A separate native block may legitimately use the same URL.
				unset( $excluded[ MediaReview::address( $url ) ] );
				$urls[ $url ] = $url;
			}
		}
		return $urls;
	}

	/** AIOSEO already renders blocks. For mixed pages reconcile stale entries
	 * only. Supplement a missing or partial mirror on Classic pages. */
	public static function classicImages( $list, $row ) {
		$id = Layout::positiveInt( $row->ID ?? null, true );
		if ( ! is_array( $list ) || ! $id ) {
			return $list;
		}
		// Scheduled scans pass a partial row. Resolve the full post for visibility.
		$page    = get_post( $id );
		$classic = Sources::classic( $id );
		if ( ! $classic && ( ! $list || ! Sources::hasLayout( $page->post_content ?? '' ) ) ) {
			return $list;
		}
		$excluded = array();
		$urls     = self::imageUrls( $page, $excluded );
		$list     = self::withoutExcluded( $list, $excluded );
		if ( ! $classic || ! $urls ) {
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

	private static function xmlPath( string $value ): string {
		$raw = preg_replace( '~^<!\[CDATA\[(.*)\]\]>$~s', '$1', trim( $value ) );
		return MediaReview::address( self::url( wp_specialchars_decode( $raw, ENT_QUOTES ) ) );
	}

	/** SEOPress may drop this site's explicit port. Never guess a foreign host. */
	private static function localAlias( string $path, array $site ): string {
		if ( isset( $site['port'] ) && wp_parse_url( $path, PHP_URL_PORT ) === $site['port'] && wp_parse_url( $path, PHP_URL_HOST ) === $site['host'] ) {
			return str_replace( '://' . $site['host'] . ':' . $site['port'] . '/', '://' . $site['host'] . '/', $path );
		}
		return '';
	}

	/** SEOPress sends the current URL fragment just before closing its <url> tag. */
	public static function xmlImages( $xml, $page ) {
		$id = Layout::positiveInt( $page->ID ?? $page, true );
		if ( ! is_string( $xml ) || $xml === '' || ! $id || get_post_meta( $id, '_seopress_robots_imageindex', true ) === 'yes' ) {
			return $xml;
		}
		$excluded = array();
		$urls     = self::imageUrls( get_post( $id ), $excluded );
		if ( ! $urls && ! $excluded ) {
			return $xml;
		}
		$wanted  = array();
		$aliases = array();
		$site    = (array) wp_parse_url( home_url() );
		foreach ( $urls as $url ) {
			$value = self::url( apply_filters( 'seopress_sitemaps_single_img_url', $url ) );
			$path  = preg_replace( '~[?#].*$~', '', $value );
			if ( ! $path ) {
				continue;
			}
			$wanted[ $path ] = true;
			$alias           = self::localAlias( $path, $site );
			if ( $alias !== '' ) {
				$aliases[ $alias ] = $path;
			}
		}
		foreach ( array_keys( $excluded ) as $url ) {
			$alias = self::localAlias( $url, $site );
			if ( $alias !== '' && ! isset( $wanted[ $alias ] ) ) {
				$excluded[ $alias ] = true;
			}
		}
		$excluded = array_diff_key( $excluded, $wanted );
		$aliases  = array_diff_key( $aliases, $wanted );
		$offset   = (int) strrpos( $xml, '<url>' );
		$fragment = substr( $xml, $offset );
		if ( $excluded ) {
			// A caption describes the removed photo. Keep the rest of this URL
			// and every preceding page in the sitemap exactly as supplied.
			$fragment = preg_replace_callback(
				'~<image:image>.*?</image:image>~s',
				static function ( $match ) use ( $excluded ) {
					if ( ! preg_match( '~<image:loc>(.*?)</image:loc>~s', $match[0], $location ) ) {
						return $match[0];
					}
					return isset( $excluded[ self::xmlPath( $location[1] ) ] ) ? '' : $match[0];
				},
				$fragment
			);
			if ( ! is_string( $fragment ) ) {
				return $xml;
			}
		}
		$current = preg_replace_callback(
			'~<image:loc>(.*?)</image:loc>~s',
			static function ( $match ) use ( &$wanted, $aliases ) {
				$path = self::xmlPath( $match[1] );
				if ( isset( $aliases[ $path ], $wanted[ $aliases[ $path ] ] ) ) {
					$path = $aliases[ $path ];
					unset( $wanted[ $path ] );
					return '<image:loc>' . esc_xml( $path ) . '</image:loc>';
				}
				unset( $wanted[ $path ] );
				return $match[0];
			},
			$fragment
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
		$post = Seo::post( $id );
		if ( ! $post || ! is_array( $list ) ) {
			return $list;
		}
		$excluded = array();
		$urls     = self::imageUrls( $post, $excluded );
		$list     = self::withoutExcluded( $list, $excluded );
		$seen     = array();
		foreach ( $list as $item ) {
			if ( is_array( $item ) ) {
				$seen[ self::url( $item['src'] ?? null ) ] = true;
			}
		}
		foreach ( $urls as $url ) {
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
