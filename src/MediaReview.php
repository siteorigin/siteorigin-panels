<?php
namespace SiteOrigin\Panels;

/**
 * Check already saved media without executing the layout. Work from attachment
 * IDs in this layout or its HTML. Never guess an attachment from a basename.
 */
final class MediaReview {
	public static function manual(): string {
		return __( 'The new copy still includes restricted media. Check the affected widgets in the editor before replacing the saved HTML.', 'siteorigin-panels' );
	}

	private static function add( array &$ids, $value ) {
		$id = MediaCache::id( $value );
		if ( $id ) {
			$ids[ $id ] = true;
		}
	}

	/** Only inspect known media controls. A generic ID may mean a post or widget. */
	private static function collect( array $layout, array &$ids, int $depth ) {
		foreach ( $layout['widgets'] ?? array() as $widget ) {
			if ( ! is_array( $widget ) ) {
				continue;
			}
			$name = Layout::widgetClass( Layout::info( $widget )['class'] ?? '' );
			if ( Layout::isBuilderWidget( $name ) && $depth < Layout::MAX_DEPTH ) {
				$child = Layout::nested( $widget['panels_data'] ?? null );
				if ( $child && is_array( $child['widgets'] ?? null ) ) {
					self::collect( $child, $ids, $depth + 1 );
				}
				continue;
			}
			$class = Widgets::displayClass( $name );
			$file  = MediaCache::selection( $class, $widget );
			if ( $file ) {
				$ids[ $file ] = true;
				continue;
			}
			switch ( $class ) {
				case 'WP_Widget_Block':
					if ( Sources::hasBlocks( $widget['content'] ?? null ) ) {
						self::blocks( $widget['content'], $ids );
					}
					break;
				case 'SiteOrigin_Panels_Widgets_Gallery':
				case 'WP_Widget_Media_Gallery':
					$list = $widget['ids'] ?? array();
					foreach ( is_string( $list ) ? preg_split( '/[\s,]+/', $list ) : (array) $list as $id ) {
						self::add( $ids, $id );
					}
					break;
				case 'SiteOrigin_Widgets_ImageGrid_Widget':
				case 'SiteOrigin_Widget_Simple_Masonry_Widget':
					foreach ( (array) ( $widget['images'] ?? $widget['items'] ?? array() ) as $item ) {
						self::add( $ids, $item['image'] ?? 0 );
					}
					break;
				case 'SiteOrigin_Widget_Slider_Widget':
					foreach ( (array) ( $widget['frames'] ?? array() ) as $frame ) {
						self::add( $ids, $frame['foreground_image'] ?? 0 );
						self::add( $ids, $frame['background_image'] ?? 0 );
					}
					break;
				case 'SiteOrigin_Widget_Video_Widget':
					$video = (array) ( $widget['video'] ?? array() );
					self::add( $ids, $video['self_poster'] ?? 0 );
					self::add( $ids, $video['self_video'] ?? 0 );
					foreach ( (array) ( $video['self_sources'] ?? array() ) as $file ) {
						self::add( $ids, $file['self_video'] ?? 0 );
					}
					break;
			}
		}
	}

	private static function blocks( string $content, array &$ids ) {
		$pending = parse_blocks( $content );
		while ( $pending ) {
			$block = array_pop( $pending );
			$attrs = $block['attrs'] ?? null;
			$name  = $block['blockName'] ?? '';
			if ( is_string( $name ) && is_array( $attrs ) ) {
				$id = MediaCache::blockId( $name, $attrs );
				if ( $id ) {
					$ids[ $id ] = true;
				} elseif ( $name === 'core/gallery' ) {
					foreach ( (array) ( $attrs['ids'] ?? array() ) as $id ) {
						self::add( $ids, $id );
					}
				} elseif ( strpos( $name, 'sowb/' ) === 0 && is_array( $attrs['widgetData'] ?? null ) ) {
					$class = MissingWidget::bundleClass( $name, $attrs );
					if ( $class !== '' ) {
						$fields                = $attrs['widgetData'];
						$fields['panels_info'] = array( 'class' => $class );
						self::collect( array( 'widgets' => array( $fields ) ), $ids, Layout::MAX_DEPTH );
					}
				}
			}
			foreach ( $block['innerBlocks'] ?? array() as $child ) {
				$pending[] = $child;
			}
		}
	}

	public static function address( string $href ): string {
		$href = html_entity_decode( trim( $href ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return preg_replace( '~[?#].*\z~s', '', $href );
	}

	private static function attributes( string $tag ): array {
		$parts = wp_kses_attr_parse( $tag );
		return $parts ? array_change_key_case( wp_kses_hair( implode( '', array_slice( $parts, 1, -1 ) ), wp_allowed_protocols() ) ) : array();
	}

	private static function galleryItem( string $tag ): bool {
		$class = self::attributes( $tag )['class']['value'] ?? '';
		return (bool) preg_match( '/(?:^|\s)blocks-gallery-item(?:\s|$)/', $class );
	}

	private static function references( array $tags, array &$files, array &$classes ) {
		$gallery = false;
		foreach ( $tags as $tag ) {
			if ( ! preg_match( '~^<(/?li|img|video|audio|source|a)(?:\s|>)~i', $tag, $match ) ) {
				continue;
			}
			$type = strtolower( $match[1] );
			if ( $type === 'li' || $type === '/li' ) {
				$gallery = $type === 'li' && self::galleryItem( $tag );
				continue;
			}
			$attrs = self::attributes( $tag );
			if ( $type === 'img' ) {
				if ( preg_match( '/(?:^|\s)wp-image-(\d+)(?:\s|$)/', $attrs['class']['value'] ?? '', $match ) ) {
					self::add( $classes, $match[1] );
				}
				if ( $gallery ) {
					self::add( $classes, $attrs['data-id']['value'] ?? 0 );
				}
			}
			foreach ( array( 'href', 'src', 'data-src', 'poster' ) as $key ) {
				if ( isset( $attrs[ $key ]['value'] ) ) {
					$files[ self::address( $attrs[ $key ]['value'] ) ] = true;
				}
			}
			if ( ! empty( $attrs['srcset']['value'] ) ) {
				foreach ( explode( ',', $attrs['srcset']['value'] ) as $choice ) {
					$files[ self::address( preg_split( '/\s+/', trim( $choice ) )[0] ) ] = true;
				}
			}
		}
	}

	private static function restricted( array $ids ): \Generator {
		MediaCache::primeIds( array_keys( $ids ), true );
		foreach ( $ids as $id => $unused ) {
			if ( get_post_type( $id ) === 'attachment' && PortableMedia::restricted( $id ) ) {
				yield $id;
			}
		}
	}

	private static function addresses( int $id ): array {
		$full = wp_get_attachment_url( $id );
		if ( ! $full ) {
			return array();
		}
		$file   = self::address( $full );
		$files  = array( $file => true );
		$folder = dirname( $file ) . '/';
		$meta   = wp_get_attachment_metadata( $id );
		foreach ( (array) ( $meta['sizes'] ?? array() ) as $size ) {
			if ( is_string( $size['file'] ?? null ) ) {
				$files[ $folder . $size['file'] ] = true;
			}
		}
		return $files;
	}

	/** Before nested Image blocks, Gallery saved one list with an optional caption.
	 * Keep complete public items, including custom links. Leave ambiguous lists for review. */
	public static function gallery( string $html, array $attrs ): string {
		if ( stripos( $html, 'blocks-gallery-item' ) === false ) {
			return $html;
		}
		$ids = array();
		foreach ( (array) ( $attrs['ids'] ?? array() ) as $id ) {
			self::add( $ids, $id );
		}
		$items = array();
		$parts = wp_html_split( $html );
		$start = null;
		foreach ( $parts as $index => $tag ) {
			if ( preg_match( '/^<li(?:\s|>)/i', $tag ) ) {
				if ( $start !== null || ! self::galleryItem( $tag ) ) {
					return $html;
				}
				$start = $index;
			} elseif ( preg_match( '~^</li\s*>~i', $tag ) ) {
				if ( $start === null ) {
					return $html;
				}
				$files   = array();
				$classes = array();
				self::references( array_slice( $parts, $start, $index - $start + 1 ), $files, $classes );
				$ids    += $classes;
				$items[] = array( $start, $index, $files, $classes );
				$start   = null;
			}
		}
		if ( $start !== null || ! $items ) {
			return $html;
		}
		$hidden = array();
		$urls   = array();
		foreach ( self::restricted( $ids ) as $id ) {
			$hidden[ $id ] = true;
			$urls         += self::addresses( $id );
		}
		foreach ( $items as list( $first, $last, $files, $classes ) ) {
			if ( array_intersect_key( $classes, $hidden ) || array_intersect_key( $files, $urls ) ) {
				for ( $i = $first; $i <= $last; ++$i ) {
					$parts[ $i ] = '';
				}
			}
		}
		return implode( '', $parts );
	}

	/**
	 * A public page may still contain a copy from before the parent of a
	 * photo was locked. Keep the editor and front end untouched. Pass exact
	 * file locations to indexers that already parsed the stored HTML.
	 */
	public static function indexImages( array $layout, string $html, array &$excluded ): string {
		$ids = array();
		self::collect( $layout, $ids, 0 );
		if ( ! $ids && stripos( $html, 'wp-image-' ) === false ) {
			return $html;
		}
		$parts  = array();
		$images = array();
		if ( stripos( $html, '<img' ) !== false ) {
			$parts = wp_html_split( $html );
			foreach ( $parts as $index => $tag ) {
				if ( ! preg_match( '/^<img\s/i', $tag ) ) {
					continue;
				}
				$files   = array();
				$classes = array();
				self::references( array( $tag ), $files, $classes );
				$ids             += $classes;
				$images[ $index ] = array( $files, $classes );
			}
		}
		$hidden = array();
		$urls   = array();
		foreach ( self::restricted( $ids ) as $id ) {
			$hidden[ $id ] = true;
			$urls         += self::addresses( $id );
		}
		if ( ! $hidden ) {
			return $html;
		}
		$excluded += $urls;
		foreach ( $images as $index => $image ) {
			list( $files, $classes ) = $image;
			if ( array_intersect_key( $classes, $hidden ) || array_intersect_key( $files, $urls ) ) {
				unset( $parts[ $index ] );
			}
		}
		return $images ? implode( '', $parts ) : $html;
	}

	/** Return only a decision. Reports must not include attachment details. */
	public static function stale( array $layout, string $html ): bool {
		if ( ! preg_match( '/<(?:img|video|audio|source|a)\s/i', $html ) ) {
			return false;
		}
		$ids = array();
		self::collect( $layout, $ids, 0 );
		if ( ! $ids && stripos( $html, 'wp-image-' ) === false && stripos( $html, 'blocks-gallery-item' ) === false ) {
			return false;
		}
		$files   = array();
		$classes = array();
		self::references( wp_html_split( $html ), $files, $classes );
		foreach ( self::restricted( $ids + $classes ) as $id ) {
			if ( isset( $classes[ $id ] ) || array_intersect_key( self::addresses( $id ), $files ) ) {
				return true;
			}
		}
		return false;
	}
}
