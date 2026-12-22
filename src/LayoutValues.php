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
				$item              = get_object_vars( $item );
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
		return self::rebuild( $value, $filter ? 'clean' : 'copy' );
	}

	/**
	 * A metadata read creates fresh objects. Compare their properties while
	 * retaining strict scalar types, container types and storage order.
	 */
	public static function sameStored( $left, $right ): bool {
		return self::compare( $left, $right, 0 );
	}

	private static function compare( $left, $right, int $depth ): bool {
		if ( is_object( $right ) || is_resource( $right ) || $depth >= 64 ) {
			return self::compareTree( $left, $right );
		}
		if ( ! is_array( $left ) || ! is_array( $right ) ) {
			return $left === $right;
		}
		if ( array_keys( $left ) !== array_keys( $right ) ) {
			return false;
		}
		foreach ( $right as $key => $value ) {
			if ( ( $value === null || is_scalar( $value ) ) && $left[ $key ] === $value ) {
				continue;
			}
			if ( ! self::compare( $left[ $key ], $value, $depth + 1 ) ) {
				return false;
			}
		}
		return true;
	}

	/** Only objects and unusually deep branches need the full iterator. */
	private static function compareTree( $left, $right ): bool {
		try {
			$items = self::visit( $left );
			foreach ( self::visit( $right ) as $part ) {
				if ( $part !== $items->current() || is_object( $part[2] ) || is_resource( $part[2] ) ) {
					return false;
				}
				$items->next();
			}
			return ! $items->valid();
		} catch ( \UnexpectedValueException $error ) {
			return false;
		}
	}

	/**
	 * wp_slash() walks arrays, while metadata writes also unslash object
	 * properties in place. Supply a detached tree with every string escaped.
	 */
	public static function forMetadata( $value, &$objects = null ) {
		$objects = false;
		try {
			return self::escape( $value, $objects, 0 );
		} catch ( WriteAborted $error ) {
			return null;
		}
	}

	private static function escape( $value, &$objects, int $depth ) {
		if ( is_object( $value ) || is_resource( $value ) || $depth >= 64 ) {
			return self::rebuild( $value, 'metadata', $objects );
		}
		if ( ! is_array( $value ) ) {
			return is_string( $value ) ? wp_slash( $value ) : $value;
		}
		$result = array();
		foreach ( $value as $key => $field ) {
			$result[ $key ] = $field === null || is_scalar( $field ) ? wp_slash( $field ) :
				self::escape( $field, $objects, $depth + 1 );
		}
		return $result;
	}

	/** A cast on PHP 7.0 and 7.1 leaves numeric properties inaccessible. */
	public static function objectFrom( array $properties ): \stdClass {
		if ( PHP_VERSION_ID >= 70200 ) {
			return (object) $properties;
		}
		$value = new \stdClass();
		foreach ( $properties as $name => $item ) {
			$value->{ (string) $name} = $item;
		}
		return $value;
	}

	/** Project a plain JSON tree for display without asking objects to serialize themselves. */
	public static function arrays( $value ) {
		try {
			return self::rebuild( $value, 'arrays' );
		} catch ( WriteAborted $error ) {
			return null;
		}
	}

	private static function rebuild( $value, string $mode, &$objects = null ) {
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
					if ( $item ) {
						$objects = true;
					}
					$item  = $item && $mode !== 'arrays' ? self::objectFrom( $group ) : $group;
					$group = array_pop( $parents );
				} elseif ( $mode !== 'clean' && ( is_object( $item ) || is_resource( $item ) ) ) {
					self::unsupported();
				} elseif ( $mode === 'metadata' && is_string( $item ) ) {
					$item = wp_slash( $item );
				} elseif ( $mode === 'clean' && is_string( $item ) ) {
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
