<?php
namespace SiteOrigin\Panels;

use SiteOrigin\Widgets\ImportedMedia as BundleMedia;
use SiteOrigin\Widgets\ImportedQuery;

/** Map attachment selectors once. A destination ID may also be another source ID. */
final class ImportedMedia {
	private static $depth = 0;

	public static function register() {
		ImportBatch::begin();
	}

	private static function selection( $value, array $ids, $observe, bool $displayed = true ) {
		$source = MediaCache::id( $value );
		if ( $source && $observe ) {
			$observe( $source, $displayed );
		}
		$target = $source ? MediaCache::id( $ids[ $source ] ?? null ) : 0;
		if ( ! $target || $target === $source ) {
			return $value;
		}
		return is_string( $value ) ? (string) $target : $target;
	}

	/** The portable copy never embeds background images. Only the selector can change. */
	private static function style( array $item, array $ids, $observe ): array {
		if ( is_array( $item['style'] ?? null ) && isset( $item['style']['background_image_attachment'] ) ) {
			$item['style']['background_image_attachment'] = self::selection( $item['style']['background_image_attachment'], $ids, $observe, false );
		}
		return $item;
	}

	/** Keep JSON wrappers in legacy Layout Builder instances, including map types. */
	public static function stored( $value, array $ids, $observe = null ) {
		$layout = Layout::decode( $value );
		if ( ! $layout ) {
			return $value;
		}
		$next = self::layout( $layout, $ids, $observe );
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
	public static function layout( array $layout, array $ids, $observe = null ): array {
		if ( ( ! $ids && ! $observe ) || self::$depth >= 32 || ! is_array( $layout['grids'] ?? null ) || ! is_array( $layout['grid_cells'] ?? null ) ) {
			return $layout;
		}
		++self::$depth;
		try {
			foreach ( array( 'grids', 'grid_cells' ) as $field ) {
				foreach ( $layout[ $field ] as $index => $item ) {
					if ( is_array( $item ) ) {
						$layout[ $field ][ $index ] = self::style( $item, $ids, $observe );
					}
				}
			}
			if ( is_array( $layout['widgets'] ?? null ) ) {
				foreach ( $layout['widgets'] as $index => $widget ) {
					if ( is_array( $widget ) ) {
						$layout['widgets'][ $index ] = self::widget( $widget, $ids, $observe );
					}
				}
			}
			return $layout;
		} finally {
			--self::$depth;
		}
	}

	private static function widget( array $widget, array $ids, $observe = null ): array {
		$key = isset( $widget['panels_info'] ) ? 'panels_info' : 'info';
		if ( ! is_array( $widget[ $key ] ?? null ) ) {
			return $widget;
		}
		$widget[ $key ] = self::style( $widget[ $key ], $ids, $observe );
		$class          = Layout::widgetClass( $widget[ $key ]['class'] ?? null );
		if ( Layout::isBuilderWidget( $class ) ) {
			if ( isset( $widget['panels_data'] ) ) {
				$widget['panels_data'] = self::stored( $widget['panels_data'], $ids, $observe );
			}
			return $widget;
		}
		switch ( $class ) {
			case 'SiteOrigin_Panels_Widgets_PostLoop':
				if ( is_callable( array( ImportedQuery::class, 'rewrite' ) ) ) {
					return ImportedQuery::rewrite( $widget, $ids, $observe, true );
				}
				break;
			case 'WP_Widget_Media_Image':
			case 'WP_Widget_Media_Audio':
			case 'WP_Widget_Media_Video':
				if ( isset( $widget['attachment_id'] ) ) {
					$widget['attachment_id'] = self::selection( $widget['attachment_id'], $ids, $observe );
				}
				break;
			case 'WP_Widget_Media_Gallery':
				if ( is_array( $widget['ids'] ?? null ) ) {
					foreach ( $widget['ids'] as $index => $value ) {
						$widget['ids'][ $index ] = self::selection( $value, $ids, $observe );
					}
				}
				break;
			default:
				if ( is_callable( array( BundleMedia::class, 'instance' ) ) ) {
					return BundleMedia::instance( $class, $widget, $ids, $observe );
				}
				// Page Builder can be upgraded before the original Bundle.
				if ( 'SiteOrigin_Widget_Image_Widget' === $class && isset( $widget['image'] ) ) {
					$widget['image'] = self::selection( $widget['image'], $ids, $observe );
				}
		}
		return $widget;
	}

	private static function visit( array $blocks, array $ids, $isLate, bool $parentVisible = true ): array {
		foreach ( $blocks as $index => $block ) {
			$visible = $parentVisible && $isLate && ! Audience::blockRestricted( $block['attrs'] ?? null );
			if ( Editor::BLOCK === ( $block['blockName'] ?? null ) ) {
				if ( isset( $block['attrs']['panelsData'] ) ) {
					$late                                    = false;
					$observe                                 = $isLate ? static function ( $source, $displayed = true ) use ( $isLate, $visible, &$late ) {
						// Hidden controls need new IDs too. Only visible fields need to refresh a late copy.
						$late = $late || $isLate( $source, $visible && $displayed );
					} : null;
					$blocks[ $index ]['attrs']['panelsData'] = self::stored( $block['attrs']['panelsData'], $ids, $observe );
					if ( $late ) {
						// Invalidate only this block's generated copy. The normal save
						// runs after all targets exist and still enforces parent visibility.
						unset( $blocks[ $index ]['attrs']['contentPreview'] );
					}
				}
			} elseif ( ! empty( $block['innerBlocks'] ) ) {
				$blocks[ $index ]['innerBlocks'] = self::visit( $block['innerBlocks'], $ids, $isLate, $visible );
			}
		}
		return $blocks;
	}

	public static function blocks( string $body, array $ids, $isLate = null, &$refresh = false ): string {
		if ( Sources::hasLayout( $body ) ) {
			$blocks = parse_blocks( $body );
			$body   = BlockSpans::rewrite( $body, $blocks, self::visit( $blocks, $ids, $isLate ) );
		}
		return false !== strpos( $body, 'wp:sowb/' ) && is_callable( array( BundleMedia::class, 'blocks' ) )
			? BundleMedia::blocks( $body, $ids, $isLate, $refresh ) : $body;
	}
}
