<?php
namespace SiteOrigin\Panels;

/** Warm WordPress's own post and metadata caches. Never cache markup or visibility. */
final class MediaCache {
	/** Ignore malformed selections and imported IDs that exceed PHP's integer range. */
	public static function id( $value ): int {
		return Layout::positiveInt( $value, true );
	}

	/** Only these widget fields unambiguously represent one selected attachment. */
	public static function selection( string $class, array $widget ): int {
		switch ( $class ) {
			case 'WP_Widget_Media_Image':
			case 'WP_Widget_Media_Audio':
			case 'WP_Widget_Media_Video':
				$id = $widget['attachment_id'] ?? 0;
				break;
			case 'SiteOrigin_Widget_Image_Widget':
				$id = $widget['image'] ?? $widget['attachment_id'] ?? 0;
				break;
			default:
				return 0;
		}
		return self::id( $id );
	}

	/** Only core blocks with an explicit Media Library selection. */
	public static function blockId( string $name, array $attrs ): int {
		switch ( $name ) {
			case 'core/media-text':
				return self::id( $attrs['mediaId'] ?? 0 );
			case 'core/image':
			case 'core/audio':
			case 'core/video':
			case 'core/file':
			case 'core/cover':
				return self::id( $attrs['id'] ?? 0 );
			default:
				return 0;
		}
	}

	/** Galleries can contain many nested Image blocks. Keep their order intact. */
	public static function primeBlocks( array $pending ) {
		$ids = array();
		while ( $pending ) {
			$block = array_pop( $pending );
			$name  = $block['blockName'] ?? '';
			$attrs = $block['attrs'] ?? null;
			if ( is_string( $name ) && is_array( $attrs ) ) {
				$id = self::blockId( $name, $attrs );
				if ( $id ) {
					$ids[ $id ] = true;
				}
			}
			foreach ( $block['innerBlocks'] ?? array() as $child ) {
				$pending[] = $child;
			}
		}
		self::primeIds( array_keys( $ids ), true );
	}

	/**
	 * Follow the resolved tree so that widget and layout filters retain control.
	 * Galleries have their own queries and nested builders have their own rows.
	 * The Bundle can also check file ownership together while preparing a copy.
	 */
	public static function prime( array $rows, bool $copy = false ): array {
		$ids    = array();
		$bundle = array();
		foreach ( $rows as $row ) {
			foreach ( $row['cells'] ?? array() as $cell ) {
				foreach ( $cell['widgets'] ?? array() as $widget ) {
					if ( ! is_array( $widget ) || ( ! isset( $widget['attachment_id'] ) && ! isset( $widget['image'] ) ) ) {
						continue;
					}
					$class = Layout::info( $widget )['class'] ?? '';
					$id    = is_string( $class ) ? self::selection( $class, $widget ) : 0;
					if ( $id ) {
						$ids[ $id ] = true;
						if ( $copy && $class === 'SiteOrigin_Widget_Image_Widget' ) {
							$bundle[ $id ] = true;
						}
					}
				}
			}
		}
		self::primeIds( array_keys( $ids ), $copy );
		return array_keys( $bundle );
	}

	/** Receives the unique positive IDs collected from the current document. */
	public static function primeIds( array $ids, bool $copy = false ) {
		if ( count( $ids ) > 1 && ! wp_suspend_cache_addition() ) {
			foreach ( array_chunk( $ids, 100 ) as $batch ) {
				_prime_post_caches( $batch, false, true );
				if ( $copy ) {
					self::primeParents( wp_cache_get_multiple( $batch, 'posts' ) );
				}
			}
		}
	}

	/** Visibility depends on the immediate parent of each attachment.
	 * Use records WordPress has already loaded and leave the decision to the provider. */
	public static function primeParents( array $records ) {
		if ( count( $records ) < 2 || wp_suspend_cache_addition() ) {
			return;
		}
		$parents = array();
		foreach ( $records as $record ) {
			if ( ( $record->post_type ?? '' ) === 'attachment' ) {
				$parent = self::id( $record->post_parent ?? 0 );
				if ( $parent ) {
					$parents[ $parent ] = true;
				}
			}
		}
		self::primeIds( array_keys( $parents ) );
	}
}
