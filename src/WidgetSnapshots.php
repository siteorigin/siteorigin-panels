<?php
namespace SiteOrigin\Panels;

/**
 * Match saved widgets by content and position, never by a client-supplied ID
 * alone. Duplicate widgets must be unambiguous in both documents.
 */
final class WidgetSnapshots {
	const PLACEMENT_KEYS = array( 'grid', 'cell', 'id' );
	const POSITION_KEYS  = array( 'grid', 'cell', 'id', 'cell_index' );
	const EMULATOR_KEYS  = array( 'so_sidebar_emulator_id', 'option_name' );

	public static function walkable( $value ) {
		return LayoutValues::walkable( $value );
	}

	public static function assert_walkable( $value ) {
		if ( ! self::walkable( $value ) ) {
			LayoutValues::unsupported();
		}
	}

	public static function comparable( $entry ) {
		return is_array( $entry ) && LayoutValues::key( $entry ) !== null;
	}

	public static function same( $a, $b ) {
		$signature = LayoutValues::key( $a );
		return $signature !== null && $signature === LayoutValues::key( $b );
	}

	/**
	 * The first pass pairs widgets which stayed in a given slot. If multiple
	 * entries claim that slot, consume the whole group without keeping any of
	 * them. Only a unique leftover on both sides can be a move.
	 */
	public static function match( array $incoming, array $stored, array $member_only = array() ) {
		$groups = array();
		foreach ( array(
			'past' => $stored,
			'now'  => $incoming,
		) as $side => $widgets ) {
			foreach ( $widgets as $id => $widget ) {
				if ( ! is_array( $widget ) ) {
					continue;
				}
				$field = isset( $widget['panels_info'] ) ? 'panels_info' : 'info';
				$meta  = $widget[ $field ] ?? array();
				if ( ! is_array( $meta ) ) {
					continue;
				}
				// Build a separate structure. The metadata itself may be held by reference.
				$payload           = array_diff_key( $widget, array( $field => true ) );
				$payload[ $field ] = array_diff_key( $meta, array_flip( self::POSITION_KEYS ) );
				$body              = LayoutValues::key( $payload );
				$slot              = LayoutValues::key( array_intersect_key( $meta, array_flip( self::PLACEMENT_KEYS ) ) );
				if ( $body !== null && $slot !== null ) {
					$groups[ $body ][ $slot ][ $side ][] = $id;
				}
			}
		}
		$pairs = array();
		foreach ( $groups as $places ) {
			$available = array();
			$requested = array();
			foreach ( $places as $place ) {
				$previous = $place['past'] ?? array();
				$next     = $place['now'] ?? array();
				if ( ! $previous || ! $next ) {
					foreach ( $previous as $prior ) {
						$available[] = $prior;
					}
					foreach ( $next as $current ) {
						$requested[] = $current;
					}
				} elseif ( count( $previous ) === 1 && count( $next ) === 1 ) {
					$pairs[ $next[0] ] = array(
						'stored' => $previous[0],
						'moved'  => false,
					);
				}
			}
			if ( count( $requested ) === 1 && count( $available ) === 1 ) {
				$pairs[ $requested[0] ] = array(
					'stored' => $available[0],
					'moved'  => true,
				);
			}
		}
		$eligible = array_diff_key( $incoming, array_flip( $member_only ) );
		$ordered  = array();
		foreach ( $eligible as $id => $widget ) {
			if ( isset( $pairs[ $id ] ) ) {
				$ordered[ $id ] = $pairs[ $id ];
			}
		}
		return $ordered;
	}

	public static function restore( array $incoming, array $stored, array $matches ) {
		$restored = array();
		foreach ( $matches as $i => $pair ) {
			$prior = BeforeWrite::detach( $stored[ $pair['stored'] ] );
			if ( $pair['moved'] ) {
				$field = isset( $prior['panels_info'] ) ? 'panels_info' : 'info';
				$keys  = array_flip( self::POSITION_KEYS );
				$to    = array_intersect_key( Layout::info( $incoming[ $i ] ), $keys );
				$old   = array_diff_key( Layout::info( $prior ), $keys );
				$prior = array_replace( $prior, array( $field => $old + self::floor_value( $to ) ) );
			}
			$restored[ $i ] = $prior;
		}
		return $restored;
	}

	public static function emulator_values( $widget ) {
		return is_array( $widget ) ? array_intersect_key( $widget, array_flip( self::EMULATOR_KEYS ) ) : array();
	}

	/** Compare again after all extension filters and sidebar ID allocation. */
	public static function floor( $widgets, array $snapshots, array $emulator = array(), &$kept = null ) {
		$kept = array();
		if ( ! is_array( $widgets ) ) {
			return self::floor_value( $widgets );
		}
		$list = array();
		foreach ( $widgets as $i => $candidate ) {
			if ( isset( $snapshots[ $i ] ) && is_array( $snapshots[ $i ] ) ) {
				$original = $snapshots[ $i ];
				if ( isset( $emulator[ $i ] ) ) {
					$original = array_diff_key( $original, array_flip( self::EMULATOR_KEYS ) ) + self::emulator_values( $emulator[ $i ] );
				}
				if ( self::same( $candidate, $original ) ) {
					$list[ $i ] = BeforeWrite::detach( $original );
					$kept[]     = $i;
					continue;
				}
			}
			$list[ $i ] = self::floor_value( $candidate );
		}
		return $list;
	}

	public static function floor_value( $value ) {
		return LayoutValues::copy( $value, true );
	}
}
