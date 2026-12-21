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
		if ( ( is_int( $value ) || is_string( $value ) ) && preg_match( '/^[0-9]+\z/', (string) $value ) && (int) $value > 0 ) {
			$ids[ (int) $value ] = true;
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
			switch ( Widgets::displayClass( $name ) ) {
				case 'WP_Widget_Block':
					if ( Sources::hasBlocks( $widget['content'] ?? null ) ) {
						self::blocks( $widget['content'], $ids );
					}
					break;
				case 'WP_Widget_Media_Audio':
				case 'WP_Widget_Media_Video':
				case 'WP_Widget_Media_Image':
					self::add( $ids, $widget['attachment_id'] ?? 0 );
					break;
				case 'SiteOrigin_Panels_Widgets_Gallery':
				case 'WP_Widget_Media_Gallery':
					$list = $widget['ids'] ?? array();
					foreach ( is_string( $list ) ? preg_split( '/[\s,]+/', $list ) : (array) $list as $id ) {
						self::add( $ids, $id );
					}
					break;
				case 'SiteOrigin_Widget_Image_Widget':
					self::add( $ids, $widget['image'] ?? $widget['attachment_id'] ?? 0 );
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
				if ( in_array( $name, array( 'core/image', 'core/media-text', 'core/video', 'core/audio', 'core/cover' ), true ) ) {
					self::add( $ids, $name === 'core/media-text' ? $attrs['mediaId'] ?? 0 : $attrs['id'] ?? 0 );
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

	private static function address( string $href ): string {
		$href = html_entity_decode( trim( $href ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return preg_replace( '~[?#].*\z~s', '', $href );
	}

	private static function references( string $html, array &$files, array &$classes ) {
		foreach ( wp_html_split( $html ) as $tag ) {
			if ( ! preg_match( '/^<(?:img|video|audio|source|a)\s/i', $tag ) ) {
				continue;
			}
			$parts = wp_kses_attr_parse( $tag );
			if ( ! $parts ) {
				continue;
			}
			$attrs = array_change_key_case( wp_kses_hair( implode( '', array_slice( $parts, 1, -1 ) ), wp_allowed_protocols() ) );
			if ( preg_match( '/^<img\s/i', $tag ) && preg_match( '/(?:^|\s)wp-image-(\d+)(?:\s|$)/', $attrs['class']['value'] ?? '', $match ) ) {
				self::add( $classes, $match[1] );
			}
			foreach ( array( 'href', 'src', 'poster' ) as $key ) {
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

	/** Return only a decision. Reports must not include attachment details. */
	public static function stale( array $layout, string $html ): bool {
		if ( ! preg_match( '/<(?:img|video|audio|source|a)\s/i', $html ) ) {
			return false;
		}
		$ids = array();
		self::collect( $layout, $ids, 0 );
		if ( ! $ids && stripos( $html, 'wp-image-' ) === false ) {
			return false;
		}
		$files   = array();
		$classes = array();
		self::references( $html, $files, $classes );
		$ids += $classes;
		if ( ! $ids ) {
			return false;
		}
		_prime_post_caches( array_keys( $ids ), false, true );
		foreach ( $ids as $id => $unused ) {
			if ( get_post_type( $id ) !== 'attachment' || ! PortableMedia::restricted( $id ) ) {
				continue;
			}
			if ( isset( $classes[ $id ] ) ) {
				return true;
			}
			$full = wp_get_attachment_url( $id );
			if ( ! $full ) {
				continue;
			}
			$file = self::address( $full );
			if ( isset( $files[ $file ] ) ) {
				return true;
			}
			$folder = dirname( $file ) . '/';
			$meta   = wp_get_attachment_metadata( $id );
			foreach ( (array) ( $meta['sizes'] ?? array() ) as $size ) {
				if ( is_string( $size['file'] ?? null ) && isset( $files[ $folder . $size['file'] ] ) ) {
					return true;
				}
			}
		}
		return false;
	}
}
