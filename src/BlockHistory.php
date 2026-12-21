<?php
namespace SiteOrigin\Panels;

/** Pair each editor layout with at most one prior layout in the same document. */
final class BlockHistory {
	private $matches = array();
	private $offset  = 0;

	public function __construct( array $before, array $after, bool $restricted ) {
		$stored  = array();
		$current = array();
		self::collect( $before, $restricted, '', $stored );
		if ( $before === $after ) {
			foreach ( $stored as $row ) {
				$this->matches[] = array( $row['block'], $row['hidden'] );
			}
			return;
		}
		self::collect( $after, $restricted, '', $current );
		$originals = $stored;
		// Reserve identified and unchanged layouts first. Inserting a paragraph
		// or wrapping a layout in a group invalidates its old block position.
		foreach ( array( 'id', 'data', 'keys', 'path' ) as $field ) {
			if ( ! $current || ! $originals ) {
				break;
			}
			if ( $field === 'path' ) {
				$this->copies( $originals, $stored, $current );
			}
			$index = self::unique( $stored, $field );
			foreach ( self::unique( $current, $field ) as $value => $position ) {
				if ( ! isset( $index[ $value ], $position ) ) {
					continue;
				}
				$previous = $index[ $value ];
				$id       = $current[ $position ]['id'];
				$priorId  = $stored[ $previous ]['id'];
				if ( $id !== $priorId && ( $field === 'path' || ( $id !== '' && $priorId !== '' ) ) ) {
					continue;
				}
				if ( $field === 'path' ) {
					// An inserted duplicate may occupy the old address of the next
					// anonymous layout. Two different maps cannot share that slot.
					$from = self::keyed( $stored[ $previous ]['block']['attrs']['panelsData'] ?? null );
					$to   = self::keyed( $current[ $position ]['block']['attrs']['panelsData'] ?? null );
					if ( $from !== '' && $to !== '' && $from !== $to ) {
						continue;
					}
				}
				$this->matches[ $position ] = array( $stored[ $previous ]['block'], $stored[ $previous ]['hidden'] );
				unset( $current[ $position ], $stored[ $previous ] );
			}
		}
	}

	public function next(): array {
		return ( $this->matches[ $this->offset++ ] ?? array( array(), false ) ) + array( 2 => null );
	}

	/**
	 * Gutenberg duplicates the same block attributes. A second occurrence
	 * needs the original PHP key order but has no prior widget values, saved
	 * HTML or inherited visibility of its own. Only supply an order source
	 * if it is unambiguous and its original also occurs in this document.
	 */
	private function copies( array $originals, array &$unused, array &$added ) {
		$templates = array();
		$available = array();
		foreach ( $originals as $index => $row ) {
			$data  = $row['block']['attrs']['panelsData'] ?? null;
			$order = Layout::order( $data );
			if ( ! $order ) {
				continue;
			}
			$key       = $row['id'] . '/' . self::keyed( $data );
			$signature = serialize( $order );
			if ( ! isset( $templates[ $key ] ) ) {
				$templates[ $key ] = array( $index, $signature );
			} elseif ( $templates[ $key ][1] !== $signature ) {
				$templates[ $key ][0] = null;
			}
			if ( isset( $unused[ $index ] ) ) {
				$available[ $key ][] = $index;
			}
		}
		$next = array();
		foreach ( $added as $position => $row ) {
			$key    = $row['id'] . '/' . self::keyed( $row['block']['attrs']['panelsData'] ?? null );
			$cursor = $next[ $key ] ?? 0;
			if ( isset( $available[ $key ][ $cursor ] ) ) {
				// A native sibling inserted above two copies shifts both paths.
				// After exact matches, pair remaining occurrences in their order.
				$index                      = $available[ $key ][ $cursor ];
				$source                     = $unused[ $index ];
				$this->matches[ $position ] = array( $source['block'], $source['hidden'] );
				$next[ $key ]               = $cursor + 1;
				unset( $unused[ $index ], $added[ $position ] );
			} elseif ( isset( $templates[ $key ][0] ) ) {
				$source                     = $originals[ $templates[ $key ][0] ];
				$template                   = Layout::decode( $source['block']['attrs']['panelsData'] );
				$this->matches[ $position ] = array( array(), false, $template );
				unset( $added[ $position ] );
			}
		}
	}

	private static function unique( array $records, string $field ): array {
		$result = array();
		foreach ( $records as $position => $item ) {
			$value = $item[ $field ] ?? '';
			if ( $field === 'data' || $field === 'keys' ) {
				$raw   = $item['block']['attrs']['panelsData'] ?? null;
				$value = $field === 'keys' ? self::keyed( $raw ) : ( $raw ? hash( 'sha256', serialize( $raw ) ) : '' );
			}
			if ( $value !== '' ) {
				$result[ $value ] = array_key_exists( $value, $result ) ? null : $position;
			}
		}
		return $result;
	}

	/** A sparse document without a builder ID can still have a distinctive set of original keys. */
	private static function keyed( $raw ): string {
		$doc = Layout::decode( $raw );
		if ( ! $doc ) {
			return '';
		}
		$shape      = array();
		$historical = false;
		foreach ( array( 'grids', 'grid_cells', 'widgets' ) as $field ) {
			$keys = array_keys( (array) ( $doc[ $field ] ?? array() ) );
			if ( $keys !== array_keys( $keys ) ) {
				$historical = true;
				sort( $keys, SORT_STRING );
			}
			$shape[] = $keys;
		}
		return $historical ? hash( 'sha256', serialize( $shape ) ) : '';
	}

	private static function collect( array $blocks, bool $hidden, string $path, array &$out ) {
		foreach ( $blocks as $index => $block ) {
			$location = $path . '/' . $index;
			if ( ( $block['blockName'] ?? null ) === Editor::BLOCK ) {
				$id    = $block['attrs']['builder_id'] ?? '';
				$out[] = array(
					'id'     => is_string( $id ) ? $id : '',
					'path'   => $location,
					'block'  => $block,
					'hidden' => $hidden,
				);
			} elseif ( ! empty( $block['innerBlocks'] ) ) {
				self::collect( $block['innerBlocks'], $hidden || Audience::conditional( $block['attrs']['siteoriginPremium'] ?? null ), $location, $out );
			}
		}
	}
}
