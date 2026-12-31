<?php
namespace SiteOrigin\Panels;

use SiteOrigin\Widgets\ImportedAuthor;

/** Walk a single document. Nested groups share this save's history and widget report. */
final class BlockSave {
	private $report;
	private $import;
	private $history;
	private $revision;
	private $format;
	private $links;
	private $authorImport = false;
	private $repair       = false;
	private $untrusted    = false;

	public function __construct( $report = null, $import = null, string $format = '', $original = null ) {
		$this->report = $report;
		$this->import = $import;
		$this->format = $format;
		// Use the Bundle's proof of this exact insertion or follow-up ID
		// remap. Other saves in the same request must use the normal form.
		if ( is_array( $original ) && ( $import || ! empty( $original['_so_panels_review'] ) ) &&
			is_callable( array( ImportedAuthor::class, 'matches' ) ) && is_callable( array( ImportedAuthor::class, 'during' ) ) ) {
			$this->authorImport = ImportedAuthor::matches( $original );
		}
	}

	public static function single( $block, bool $untrusted ) {
		$save            = new self();
		$save->untrusted = $untrusted;
		return $save->map( array( $block ), array(), false )[0];
	}

	public static function visibility( string $content, bool $restricted, int $id ): string {
		$blocks        = parse_blocks( $content );
		$save          = new self( null, null, Unwind::copyFormat( $id ) );
		$save->history = new BlockHistory( $blocks, $blocks, ! $restricted );
		return $save->rewrite( $content, $blocks, array(), $restricted );
	}

	public function content( string $content, string $before, bool $repair, string $original, bool $conditional, int $post = 0 ): string {
		$this->revision = $post && $content !== $before && ! $this->import ? new RevisionOrder( $post, $content ) : null;
		$previous       = $before && Sources::hasLayout( $before ) ? parse_blocks( $before ) : array();
		$blocks         = parse_blocks( $content );
		$input          = $repair && $original ? ( $content === $original ? $blocks : parse_blocks( $original ) ) : array();
		$this->repair   = $repair;
		$this->history  = $previous ? new BlockHistory( $previous, $blocks, $conditional ) : null;
		return ThemeGalleries::protect( $this->rewrite( $content, $blocks, $input, $conditional, $before ), $before );
	}

	private function rewrite( string $content, array $blocks, array $input, bool $conditional, string $before = '' ): string {
		$this->links = $this->format ? new UnwindLinks( $this->format ) : null;
		$next        = $this->map( $blocks, $input, $conditional );
		if ( $this->links ) {
			$next = $this->links->apply( $next );
		}
		$saved = BlockSpans::rewrite( $content, $blocks, $next );
		return 'video' === $this->format ? ThemeVideo::settings( $saved, $before ) : $saved;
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
				if ( $this->import && $this->import->missingSettings( $node ) ) {
					$blocks[ $index ] = $this->import->retain( __( 'The saved Layout is missing its settings.', 'siteorigin-panels' ) );
					if ( $this->links ) {
						$this->links->layout( false );
					}
					continue;
				}
				if ( ! isset( $attrs['panelsData'] ) || $attrs['panelsData'] === array() || ( $node === $old && $hidden === $priorHidden ) ) {
					if ( $this->links ) {
						$this->links->layout( false );
					}
					continue;
				}
				$prior = ( $old['blockName'] ?? '' ) === Editor::BLOCK ? Layout::decode( $old['attrs']['panelsData'] ?? null ) : null;
				if ( $node === $old && ! $this->untrusted ) {
					// Parent-only change. Refresh the mirror without migrating the
					// stored layout or calling any widget's update method.
					$complete = (bool) Layout::validate( $prior, true );
					if ( $this->links ) {
						$this->links->layout( $complete );
					}
					if ( $complete ) {
						$blocks[ $index ]                        = Blocks::block( $prior, $attrs, $hidden );
						$blocks[ $index ]['attrs']['panelsData'] = $attrs['panelsData'];
					}
					continue;
				}
				if ( $this->links ) {
					$this->links->layout( true );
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
		} elseif ( $this->revision && $this->revision->supplies( $decoded, $prior ) ) {
			// A historical order belongs to this revision. It cannot supply
			// trusted widget fields or identify a widget in the current layout.
			$orderSource = $decoded;
			$prior       = null;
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
		$prepare = function () use ( $filtered, $prior, $limit, $orderSource ) {
			return Widgets::prepare( $filtered, $prior, $limit, 0, array(), $this->report, $orderSource );
		};
		$next    = $this->authorImport ? ImportedAuthor::during( $prepare ) : $prepare();
		return Blocks::block( StyleFields::forSave( $next, $limit, $this->report ), $attrs, $hidden );
	}
}
