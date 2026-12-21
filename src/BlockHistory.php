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
		// Reserve identified and unchanged layouts first. Inserting a paragraph
		// or wrapping a layout in a group invalidates its old block position.
		foreach ( array( 'id', 'data', 'keys', 'path' ) as $field ) {
			if ( ! $stored || ! $current ) {
				break;
			}
			$index = self::unique( $stored, $field );
			foreach ( self::unique( $current, $field ) as $value => $position ) {
				if ( ! isset( $index[ $value ], $position ) ) {
					continue;
				}
				$previous = $index[ $value ];
				$id       = $current[ $position ]['id'];
				if ( $id !== '' && $stored[ $previous ]['id'] !== '' && $stored[ $previous ]['id'] !== $id ) {
					continue;
				}
				$this->matches[ $position ] = array( $stored[ $previous ]['block'], $stored[ $previous ]['hidden'] );
				unset( $current[ $position ], $stored[ $previous ] );
			}
		}
	}

	public function next(): array {
		return $this->matches[ $this->offset++ ] ?? array( array(), false );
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
