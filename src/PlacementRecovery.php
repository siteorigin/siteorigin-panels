<?php
namespace SiteOrigin\Panels;

/**
 * Only for an explicit review draft. Keep complete widget records together
 * when a damaged reference makes their original position unknowable.
 */
final class PlacementRecovery {
	private $moved      = 0;
	private $references = 0;
	private $hidden     = false;
	private $document;
	private $totals = array( 0, 0 );

	public static function review( string $source, array $state, int $id = 0 ) {
		$review = new self();
		try {
			if ( in_array( $source, array( 'builder', 'secondary' ), true ) ) {
				$review->document = $review->arrange( Layout::decode( $state['layout'] ) );
			} elseif ( in_array( $source, array( 'block', 'mixed' ), true ) ) {
				$review->document = BlockCopies::reviewPositions( $state['content'], $review, $id );
			}
		} catch ( \InvalidArgumentException $exception ) {
			// Damage beyond placement cannot be repaired without dropping data.
			return null;
		}
		return $review->changes() ? $review : null;
	}

	public function document() {
		return $this->document;
	}

	public function count(): int {
		return $this->moved;
	}

	public function changes(): int {
		return $this->moved + $this->references;
	}

	public function reconnected(): bool {
		return $this->references > 0;
	}

	public function totals(): array {
		return $this->totals;
	}

	public function hidden(): bool {
		return $this->hidden;
	}

	/** Leave sparse maps intact. Appending with [] can overflow on imported IDs. */
	private static function unused( array $map ): int {
		$next = count( $map );
		while ( array_key_exists( $next, $map ) ) {
			++$next;
		}
		return $next;
	}

	private static function decline() {
		throw new \InvalidArgumentException( 'No complete placement review is possible.' );
	}

	/** Preserve every row, cell, widget and key. Never use the partial rendering projection. */
	public function arrange( $doc, int $depth = 0 ): array {
		if ( $depth > Layout::MAX_DEPTH || ! is_array( $doc ) || ! is_array( $doc['widgets'] ?? array() ) ) {
			self::decline();
		}
		$before = $this->changes();
		if ( ! Layout::validate( array( 'widgets' => array() ) + $doc, true ) ) {
			$doc = RowReferences::reconnect( $doc );
			if ( ! $doc ) {
				self::decline();
			}
			++$this->references;
		}
		if ( ! $depth ) {
			$this->totals[0] += count( $doc['grids'] );
			$this->totals[1] += count( $doc['widgets'] ?? array() );
		}
		$counts = array_fill_keys( array_keys( $doc['grids'] ), 0 );
		foreach ( $doc['grid_cells'] as $cell ) {
			++$counts[ $cell['grid'] ];
		}
		$row      = self::unused( $doc['grids'] );
		$position = 0;
		foreach ( $doc['widgets'] ?? array() as $key => $item ) {
			if ( ! is_array( $item ) ) {
				self::decline();
			}
			$field = array_key_exists( 'panels_info', $item ) ? 'panels_info' : 'info';
			$meta  = $item[ $field ] ?? null;
			$class = is_array( $meta ) ? Layout::widgetClass( $meta['class'] ?? '' ) : '';
			if ( $class === '' ) {
				self::decline();
			}
			if ( Layout::isBuilderWidget( $class ) ) {
				$child = Layout::nested( $item['panels_data'] ?? null );
				$total = $this->changes();
				$next  = $this->arrange( $child, $depth + 1 );
				if ( $total !== $this->changes() ) {
					$doc['widgets'][ $key ]['panels_data'] = $next;
				}
			}
			if ( Layout::placed( $item, $counts, true ) ) {
				continue;
			}
			foreach ( array( 'cell', 'grid', 'cell_index' ) as $name ) {
				if ( isset( $meta[ $name ] ) && ! is_scalar( $meta[ $name ] ) ) {
					self::decline();
				}
			}
			$meta['grid'] = $row;
			$meta['cell'] = 0;
			if ( array_key_exists( 'cell_index', $meta ) ) {
				$meta['cell_index'] = $position;
			}
			$doc['widgets'][ $key ][ $field ] = $meta;
			++$position;
			++$this->moved;
		}
		if ( $position ) {
			if ( ! $counts ) {
				self::decline();
			}
			foreach ( $counts as $key => $count ) {
				$size = $doc['grids'][ $key ]['cells'] ?? $count;
				if ( ! $count || ! in_array( $size, array( $count, (string) $count ), true ) ) {
					self::decline();
				}
			}
			$doc['grids'][ $row ]                                    = array(
				'cells' => 1,
				'label' => __( 'Review widget positions', 'siteorigin-panels' ),
			);
			$doc['grid_cells'][ self::unused( $doc['grid_cells'] ) ] = array(
				'grid'   => $row,
				'index'  => 0,
				'weight' => 1,
			);
		}
		if ( ! Layout::validate( $doc, true ) || ( $this->changes() !== $before &&
			( Audience::contains( $doc ) || ( ! current_user_can( 'unfiltered_html' ) && Widgets::clean( $doc ) !== $doc ) ) ) ) {
			self::decline();
		}
		// A review draft preserves the visibility of old nested instances,
		// including a hidden Layout Builder containing a relocated child.
		if ( ! $depth && $before !== $this->changes() && NestedPlacement::available( $doc ) ) {
			$this->hidden = true;
		}
		return $doc;
	}
}
