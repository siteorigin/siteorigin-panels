<?php
namespace SiteOrigin\Panels;

/**
 * Traverse values from PHP filters without mutating a caller's references.
 * The explicit stack also works for deep JSON data and shared object graphs.
 */
final class LayoutValues {
	const OPEN = 1;
	const END  = 2;
	const LEAF = 3;

	/**
	 * PHP's own recursive counter can see back-references even in values read
	 * from old metadata where a reference has just one remaining owner.
	 */
	private static function checkArrays( array $items ) {
		set_error_handler(
			static function ( $severity, $message ) {
				throw new \UnexpectedValueException( $message );
			},
			E_WARNING
		);
		try {
			count( $items, COUNT_RECURSIVE );
		} finally {
			restore_error_handler();
		}
	}

	/** Emit opening and closing markers, with typed keys and scalar leaves. */
	private static function visit( $source, bool $sort = false ): \Generator {
		if ( is_array( $source ) ) {
			self::checkArrays( $source );
		}
		$seen  = array();
		$stack = array( array( 0, $source, false ) );
		while ( $stack ) {
			list( $key, $item, $end ) = array_pop( $stack );
			if ( $end ) {
				if ( $item !== null ) {
					unset( $seen[ $item ] );
				}
				yield array( self::END, $key, $item !== null );
				continue;
			}
			$identity = null;
			if ( is_object( $item ) && get_class( $item ) === 'stdClass' ) {
				$identity = spl_object_hash( $item );
				if ( isset( $seen[ $identity ] ) ) {
					throw new \UnexpectedValueException( 'Object cycle in layout.' );
				}
				// Retain the object until its children have been visited.
				$seen[ $identity ] = $item;
				$item              = (array) $item;
				self::checkArrays( $item );
			}
			if ( ! is_array( $item ) ) {
				yield array( self::LEAF, $key, $item );
				continue;
			}
			yield array( self::OPEN, $key, $identity !== null );
			$stack[] = array( $key, $identity, true );
			$keys    = array_keys( $item );
			if ( $sort ) {
				sort( $keys, SORT_STRING );
			}
			for ( $i = count( $keys ) - 1; $i >= 0; --$i ) {
				$name    = $keys[ $i ];
				$stack[] = array( $name, $item[ $name ], false );
			}
		}
	}

	public static function walkable( $value ): bool {
		try {
			foreach ( self::visit( $value ) as $part ) {
				// Exhaust the iterator so that every branch is checked.
			}
			return true;
		} catch ( \UnexpectedValueException $error ) {
			return false;
		}
	}

	/** Canonical tokens preserve list order, field types and object boundaries. */
	public static function key( $value ) {
		$context = hash_init( 'sha256' );
		try {
			foreach ( self::visit( $value, true ) as $part ) {
				if ( is_object( $part[2] ) || is_resource( $part[2] ) ) {
					return null;
				}
				hash_update( $context, serialize( $part ) );
			}
		} catch ( \UnexpectedValueException $error ) {
			return null;
		}
		return hash_final( $context );
	}

	/** Rebuild containers with fresh value slots, retaining stdClass semantics. */
	public static function copy( $value, bool $filter ) {
		return self::rebuild( $value, $filter, false );
	}

	/** Project a plain JSON tree for display without asking objects to serialize themselves. */
	public static function arrays( $value ) {
		try {
			return self::rebuild( $value, false, true );
		} catch ( WriteAborted $error ) {
			return null;
		}
	}

	private static function rebuild( $value, bool $filter, bool $arrays ) {
		$parents = array();
		$group   = array();
		try {
			foreach ( self::visit( $value ) as $event ) {
				list( $type, $name, $item ) = $event;
				if ( $type === self::OPEN ) {
					$parents[] = $group;
					$group     = array();
					continue;
				}
				if ( $type === self::END ) {
					$item  = $item && ! $arrays ? (object) $group : $group;
					$group = array_pop( $parents );
				} elseif ( ! $filter && ( is_object( $item ) || is_resource( $item ) ) ) {
					self::unsupported();
				} elseif ( $filter && is_string( $item ) ) {
					$item = Widgets::clean( $item );
				}
				$group[ $name ] = $item;
			}
		} catch ( \UnexpectedValueException $exception ) {
			self::unsupported();
		}
		return $group[0];
	}

	public static function unsupported() {
		throw new WriteAborted(
			new \WP_Error(
				'siteorigin_panels_layout_update_unsupported_value',
				__( 'The layout contains a value that cannot be saved by a layout update.', 'siteorigin-panels' )
			)
		);
	}
}
