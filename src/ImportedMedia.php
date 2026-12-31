<?php
namespace SiteOrigin\Panels;

use SiteOrigin\Widgets\ImportedMedia as BundleMedia;

/** Map attachment selectors once. A destination ID may also be another source ID. */
final class ImportedMedia {
	private static $depth = 0;

	public static function register() {
		ImportBatch::begin();
	}

	private static function selection( $value, array $ids ) {
		$source = MediaCache::id( $value );
		$target = $source ? MediaCache::id( $ids[ $source ] ?? null ) : 0;
		if ( ! $target || $target === $source ) {
			return $value;
		}
		return is_string( $value ) ? (string) $target : $target;
	}

	private static function style( array $item, array $ids ): array {
		if ( is_array( $item['style'] ?? null ) && isset( $item['style']['background_image_attachment'] ) ) {
			$item['style']['background_image_attachment'] = self::selection( $item['style']['background_image_attachment'], $ids );
		}
		return $item;
	}

	/** Keep JSON wrappers in legacy Layout Builder instances, including map types. */
	public static function stored( $value, array $ids ) {
		$layout = Layout::decode( $value );
		if ( ! $layout ) {
			return $value;
		}
		$next = self::layout( $layout, $ids );
		if ( $layout === $next ) {
			return $value;
		}
		if ( ! is_string( $value ) ) {
			return $next;
		}
		$source = $value;
		$layers = 0;
		while ( is_string( $source ) && $layers < 3 ) {
			$source = json_decode( $source, false, 256, JSON_BIGINT_AS_STRING );
			++$layers;
		}
		$encoded = BlockSpans::restoreContainers( $next, $source );
		while ( $layers-- ) {
			$encoded = wp_json_encode( $encoded );
			if ( false === $encoded ) {
				return $value;
			}
		}
		return $encoded;
	}

	/** The same visitor handles an inner Layout Builder in a Bundle repeater. */
	public static function layout( array $layout, array $ids ): array {
		if ( ! $ids || self::$depth >= 32 || ! is_array( $layout['grids'] ?? null ) || ! is_array( $layout['grid_cells'] ?? null ) ) {
			return $layout;
		}
		++self::$depth;
		try {
			foreach ( array( 'grids', 'grid_cells' ) as $field ) {
				foreach ( $layout[ $field ] as $index => $item ) {
					if ( is_array( $item ) ) {
						$layout[ $field ][ $index ] = self::style( $item, $ids );
					}
				}
			}
			if ( is_array( $layout['widgets'] ?? null ) ) {
				foreach ( $layout['widgets'] as $index => $widget ) {
					if ( is_array( $widget ) ) {
						$layout['widgets'][ $index ] = self::widget( $widget, $ids );
					}
				}
			}
			return $layout;
		} finally {
			--self::$depth;
		}
	}

	private static function widget( array $widget, array $ids ): array {
		$key = isset( $widget['panels_info'] ) ? 'panels_info' : 'info';
		if ( ! is_array( $widget[ $key ] ?? null ) ) {
			return $widget;
		}
		$widget[ $key ] = self::style( $widget[ $key ], $ids );
		$class          = Layout::widgetClass( $widget[ $key ]['class'] ?? null );
		if ( Layout::isBuilderWidget( $class ) ) {
			if ( isset( $widget['panels_data'] ) ) {
				$widget['panels_data'] = self::stored( $widget['panels_data'], $ids );
			}
			return $widget;
		}
		switch ( $class ) {
			case 'WP_Widget_Media_Image':
			case 'WP_Widget_Media_Audio':
			case 'WP_Widget_Media_Video':
				if ( isset( $widget['attachment_id'] ) ) {
					$widget['attachment_id'] = self::selection( $widget['attachment_id'], $ids );
				}
				break;
			case 'WP_Widget_Media_Gallery':
				if ( is_array( $widget['ids'] ?? null ) ) {
					foreach ( $widget['ids'] as $index => $value ) {
						$widget['ids'][ $index ] = self::selection( $value, $ids );
					}
				}
				break;
			default:
				if ( is_callable( array( BundleMedia::class, 'instance' ) ) ) {
					return BundleMedia::instance( $class, $widget, $ids );
				}
				// Page Builder can be upgraded before the original Bundle.
				if ( 'SiteOrigin_Widget_Image_Widget' === $class && isset( $widget['image'] ) ) {
					$widget['image'] = self::selection( $widget['image'], $ids );
				}
		}
		return $widget;
	}

	private static function visit( array $blocks, array $ids ): array {
		foreach ( $blocks as $index => $block ) {
			if ( Editor::BLOCK === ( $block['blockName'] ?? null ) ) {
				if ( isset( $block['attrs']['panelsData'] ) ) {
					$blocks[ $index ]['attrs']['panelsData'] = self::stored( $block['attrs']['panelsData'], $ids );
				}
			} elseif ( ! empty( $block['innerBlocks'] ) ) {
				$blocks[ $index ]['innerBlocks'] = self::visit( $block['innerBlocks'], $ids );
			}
		}
		return $blocks;
	}

	public static function blocks( string $body, array $ids ): string {
		if ( Sources::hasLayout( $body ) ) {
			$blocks = parse_blocks( $body );
			$body   = BlockSpans::rewrite( $body, $blocks, self::visit( $blocks, $ids ) );
		}
		return false !== strpos( $body, 'wp:sowb/' ) && is_callable( array( BundleMedia::class, 'blocks' ) )
			? BundleMedia::blocks( $body, $ids ) : $body;
	}
}
