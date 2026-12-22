<?php
namespace SiteOrigin\Panels;

/**
 * Preserve ambiguous JSON objects without putting objects in panels_data.
 * Hints carry only container positions, bound to the exact saved PHP array.
 * They are consumed at JSON boundaries, never by widgets or their filters.
 */
final class ClassicMaps {
	const KEY = '_so_panels_maps';

	/** A pre-order index avoids storing any extension keys, strings or values. */
	private static function walk( array $items, array &$indexes, int &$position, bool $capture, int $depth = 0 ): array {
		if ( $depth > 256 ) {
			return $items;
		}
		$layout = isset( $items['grids'], $items['grid_cells'] );
		foreach ( $items as $key => $item ) {
			if ( ! is_array( $item ) && ! ( $item instanceof \stdClass ) ) {
				continue;
			}
			$index = ++$position;
			$child = is_array( $item ) ? $item : get_object_vars( $item );
			$list  = $layout && in_array( $key, array( 'widgets', 'grids', 'grid_cells' ), true );
			if ( $capture && ! $list && $item instanceof \stdClass && $child === array_values( $child ) ) {
				$indexes[ $index ] = true;
			}
			$next = self::walk( $child, $indexes, $position, $capture, $depth + 1 );
			if ( ! $capture ) {
				$map           = ! $list && isset( $indexes[ $index ] ) && $next === array_values( $next );
				$items[ $key ] = $map ? LayoutValues::objectFrom( $next ) : $next;
			}
		}
		return $items;
	}

	/** Collect only objects whose keys survived validation at the same location. */
	public static function capture( $clean, $source ): array {
		if ( ! is_array( $clean ) || ! $source ) {
			return array();
		}
		if ( is_string( $source ) ) {
			$source = BlockSpans::layoutObject( $source );
		}
		if ( ! is_array( $source ) && ! ( $source instanceof \stdClass ) ) {
			return array();
		}
		$indexes  = array();
		$position = 0;
		self::walk( BlockSpans::restoreContainers( $clean, $source ), $indexes, $position, true );
		return $indexes ? array( hash( 'sha256', serialize( $clean ) ), array_keys( $indexes ) ) : array();
	}

	private static function valid( $data, $hints ): bool {
		return is_array( $data ) && is_array( $hints ) && isset( $hints[0], $hints[1] ) &&
			is_array( $hints[1] ) && $hints[1] && $hints[0] === hash( 'sha256', serialize( $data ) );
	}

	public static function read( int $id, $data ): array {
		$hints = get_post_meta( $id, self::KEY, true );
		return self::valid( $data, $hints ) ? $hints : array();
	}

	/** update_metadata also works on a revision without redirecting to its parent. */
	public static function store( int $id, $data, array $hints ): bool {
		if ( ! $hints ) {
			if ( metadata_exists( 'post', $id, self::KEY ) ) {
				delete_metadata( 'post', $id, self::KEY );
				return ! metadata_exists( 'post', $id, self::KEY );
			}
			return true;
		}
		if ( ! self::valid( $data, $hints ) ) {
			return false;
		}
		update_metadata( 'post', $id, self::KEY, $hints );
		return get_post_meta( $id, self::KEY, true ) === $hints;
	}

	public static function apply( array $data, array $hints ): array {
		if ( ! self::valid( $data, $hints ) ) {
			return $data;
		}
		$indexes = array();
		foreach ( $hints[1] as $ordinal ) {
			if ( ! is_int( $ordinal ) || $ordinal <= 0 ) {
				return $data;
			}
			$indexes[ $ordinal ] = true;
		}
		$position = 0;
		return self::walk( $data, $indexes, $position, false );
	}

	/** Only expose types from the source. The caller supplies every output value. */
	public static function source( $stored, array $hints ) {
		if ( is_string( $stored ) ) {
			return BlockSpans::layoutObject( $stored );
		}
		return $hints && is_array( $stored ) ? self::apply( $stored, $hints ) : null;
	}

	public static function editor( int $id, $data ) {
		if ( ! $id || ! is_array( $data ) ) {
			return $data;
		}
		$stored = get_post_meta( $id, 'panels_data', true );
		$source = self::source( $stored, self::read( $id, $stored ) );
		return $source ? self::apply( $data, self::capture( $data, $source ) ) : $data;
	}
}
