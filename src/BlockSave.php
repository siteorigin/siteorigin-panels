<?php
namespace SiteOrigin\Panels;

/** Walk a single document. Nested groups share this save's history and widget report. */
final class BlockSave {
	private $report;
	private $import;
	private $history;
	private $repair    = false;
	private $untrusted = false;

	public function __construct( $report = null, $import = null ) {
		$this->report = $report;
		$this->import = $import;
	}

	public static function single( $block, bool $untrusted ) {
		$save            = new self();
		$save->untrusted = $untrusted;
		return $save->map( array( $block ), array(), false )[0];
	}

	public static function visibility( string $content, bool $restricted ): string {
		$blocks        = parse_blocks( $content );
		$save          = new self();
		$save->history = new BlockHistory( $blocks, $blocks, ! $restricted );
		$next          = $save->map( $blocks, array(), $restricted );
		return BlockSpans::rewrite( $content, $blocks, $next );
	}

	public function content( string $content, string $before, bool $repair, string $original, bool $conditional ): string {
		$previous      = $before && Sources::hasLayout( $before ) ? parse_blocks( $before ) : array();
		$blocks        = parse_blocks( $content );
		$input         = $repair && $original ? ( $content === $original ? $blocks : parse_blocks( $original ) ) : array();
		$this->repair  = $repair;
		$this->history = $previous ? new BlockHistory( $previous, $blocks, $conditional ) : null;
		$next          = $this->map( $blocks, $input, $conditional );
		return BlockSpans::rewrite( $content, $blocks, $next );
	}

	private function map( array $blocks, array $submitted, bool $hidden ): array {
		foreach ( $blocks as $index => $node ) {
			if ( ( $node['blockName'] ?? '' ) === Editor::BLOCK ) {
				list( $old, $priorHidden, $orderSource ) = $this->history ? $this->history->next() : array( array(), false, null );
				// Discard editor transport data before comparing unchanged blocks.
				unset( $node['attrs']['soLayoutOrder'], $blocks[ $index ]['attrs']['soLayoutOrder'] );
				if ( $this->report ) {
					$this->report->next();
				}
				$attrs = (array) $node['attrs'];
				if ( ! isset( $attrs['panelsData'] ) || $attrs['panelsData'] === array() ) {
					continue;
				}
				if ( $node === $old && $hidden === $priorHidden ) {
					continue;
				}
				$prior = ( $old['blockName'] ?? '' ) === Editor::BLOCK ? Layout::decode( $old['attrs']['panelsData'] ?? null ) : null;
				if ( $node === $old && ! $this->untrusted ) {
					// Parent-only change. Refresh the mirror without migrating the
					// stored layout or calling any widget's update method.
					if ( Layout::validate( $prior, true ) ) {
						$blocks[ $index ]                        = Blocks::block( $prior, $attrs, $hidden );
						$blocks[ $index ]['attrs']['panelsData'] = $attrs['panelsData'];
					}
					continue;
				}
				try {
					$blocks[ $index ] = $this->prepareLayout( $attrs, $prior, $orderSource, $submitted[ $index ] ?? array(), $hidden );
				} catch ( \InvalidArgumentException $error ) {
					if ( ! $this->import ) {
						throw $error;
					}
					$blocks[ $index ] = $this->import->retain( $error->getMessage() );
				}
			} elseif ( ! empty( $node['innerBlocks'] ) ) {
				$nextHidden                      = $hidden || Audience::blockRestricted( $node['attrs'] ?? null );
				$blocks[ $index ]['innerBlocks'] = $this->map( $node['innerBlocks'], $submitted[ $index ]['innerBlocks'] ?? array(), $nextHidden );
			}
		}
		return $blocks;
	}

	private function prepareLayout( array $attrs, $prior, $orderSource, array $submitted, bool $hidden ): array {
		$decoded = Layout::decode( $attrs['panelsData'] );
		if ( $this->import ) {
			// Preserve all original keys. Every widget must still run its own update.
			$orderSource = $decoded;
		}
		$input = Layout::forWrite( $decoded, $prior ?? $orderSource );
		if ( ! $input ) {
			throw new \InvalidArgumentException( __( 'The SiteOrigin layout has missing rows or columns. Please restore the previous version.', 'siteorigin-panels' ) );
		}
		if ( $this->repair ) {
			$input = BlockInputs::repair( $input, Layout::decode( $submitted['attrs']['panelsData'] ?? null ) );
		}
		unset( $input['sanitize_signature'] );
		if ( $prior === $input && ! $this->untrusted ) {
			return Blocks::block( $input, $attrs, $hidden );
		}
		$filtered = apply_filters( 'siteorigin_panels_ai_block_layout_pre_save', $input );
		if ( ! is_array( $filtered ) ) {
			// No layout supplied. Keep the author's input and the original
			// trust level, including for callers that require filtering.
			$filtered = $input;
		}
		$limit = $this->untrusted || $filtered !== $input;
		if ( $this->report ) {
			$this->report->start( $filtered );
		}
		$next = Widgets::prepare( $filtered, $prior, $limit, 0, array(), $this->report, $orderSource );
		return Blocks::block( StyleFields::forSave( $next, $limit, $this->report ), $attrs, $hidden );
	}
}
