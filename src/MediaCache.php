<?php
namespace SiteOrigin\Panels;

/** Warm WordPress's own post and metadata caches. Never cache markup or visibility. */
final class MediaCache {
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
		if ( ! is_int( $id ) && ( ! is_string( $id ) || ! preg_match( '/^[0-9]+\z/', $id ) ) ) {
			return 0;
		}
		return max( 0, (int) $id );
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
		if ( count( $ids ) > 1 && ! wp_suspend_cache_addition() ) {
			foreach ( array_chunk( array_keys( $ids ), 100 ) as $batch ) {
				_prime_post_caches( $batch, false, true );
			}
		}
		return array_keys( $bundle );
	}
}
