<?php
namespace SiteOrigin\Panels;

/**
 * A draft can reconnect an exported cell to its row when the entire table
 * still has an exact ordering. Never reconstruct a missing record or index.
 */
final class RowReferences {
	public static function reconnect( array $doc ) {
		$rows  = $doc['grids'] ?? null;
		$cells = $doc['grid_cells'] ?? null;
		if ( ! is_array( $rows ) || ! $rows || ! is_array( $cells ) || ! $cells ||
			! is_array( $doc['widgets'] ?? null ) || Layout::validate( array( 'widgets' => array() ) + $doc, true ) ) {
			return null;
		}
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || empty( $row['cells'] ) ) {
				return null;
			}
		}

		// When the entire document uses offsets, keep the original keys by
		// translating offsets back to those keys in both collections.
		$ordered   = array_values( $rows );
		$ordinal   = $rows !== $ordered && Layout::validate( array( 'grids' => $ordered ) + $doc, true );
		$keys      = array_keys( $rows );
		$positions = Layout::cellPositions( $ordinal ? $ordered : $rows, $cells );
		if ( ! $positions ) {
			return null;
		}
		$names = array();
		foreach ( $positions as $key => $grid ) {
			$prior = $cells[ $key ]['grid'] ?? null;
			if ( null !== $prior && ! is_scalar( $prior ) ) {
				return null;
			}
			if ( $ordinal ) {
				$grid = $keys[ $grid ];
			} elseif ( is_string( $prior ) && ! is_numeric( $prior ) && $prior !== '' && ! isset( $rows[ $prior ] ) ) {
				// A name present on more than one row cannot identify a widget's owner.
				if ( isset( $names[ $prior ] ) && $names[ $prior ]['grid'] !== $grid ) {
					return null;
				}
				if ( ! isset( $names[ $prior ] ) ) {
					$names[ $prior ] = array(
						'grid'  => $grid,
						'cells' => 0,
					);
				}
				++$names[ $prior ]['cells'];
			}
			if ( (string) $prior !== (string) $grid || ( ! is_int( $prior ) && ! is_string( $prior ) ) ) {
				$doc['grid_cells'][ $key ]['grid'] = $grid;
			}
		}
		foreach ( $doc['widgets'] as $key => $widget ) {
			if ( ! is_array( $widget ) ) {
				return null;
			}
			$field = array_key_exists( 'panels_info', $widget ) ? 'panels_info' : 'info';
			if ( ! is_array( $widget[ $field ] ?? null ) ) {
				return null;
			}
			$prior = $widget[ $field ]['grid'] ?? null;
			if ( $ordinal ) {
				if ( ( ! is_int( $prior ) && ! is_string( $prior ) ) || ! isset( $keys[ $prior ] ) ) {
					return null;
				}
				$target = $keys[ $prior ];
			} elseif ( is_string( $prior ) && isset( $names[ $prior ] ) && Layout::identifier( $prior ) === $prior ) {
				$target = $names[ $prior ]['grid'];
				if ( (int) $rows[ $target ]['cells'] !== $names[ $prior ]['cells'] ) {
					return null;
				}
			} else {
				continue;
			}
			if ( (string) $target !== (string) $prior ) {
				$doc['widgets'][ $key ][ $field ]['grid'] = $target;
			}
		}
		// Reject the whole draft if any key, cell or widget is still unresolved.
		return Layout::validate( $doc, true );
	}
}
