<?php
namespace SiteOrigin\Panels;

/**
 * Refresh existing Layout blocks as a unit. Other plugins own the surrounding
 * bytes. A refresh does not move content, create widgets or run update methods.
 */
final class BlockCopies {
	private static $writing = null;
	private $body;
	private $recover;
	private $layouts     = array();
	private $conditional = false;
	private $media       = false;

	public static function reviewPositions( string $content, PlacementRecovery $review ): self {
		return new self( $content, false, false, $review );
	}

	public function __construct( string $content, bool $restricted, bool $recover = false, $placements = null ) {
		$this->recover = $recover;
		$before        = parse_blocks( $content );
		$after         = $this->visit( $before, $restricted, 0, $placements );
		if ( ! $this->layouts ) {
			throw new \InvalidArgumentException( __( 'No complete SiteOrigin Layout block was found.', 'siteorigin-panels' ) );
		}
		$this->body = BlockSpans::rewrite( $content, $before, $after );
	}

	public function html(): string {
		return $this->body;
	}

	public function layouts(): array {
		return $this->layouts;
	}

	public function media(): bool {
		return $this->media;
	}

	public function conditional(): bool {
		return $this->conditional;
	}

	private function visit( array $blocks, bool $restricted, int $depth, $placements ): array {
		if ( $depth > 128 ) {
			throw new \InvalidArgumentException( __( 'This document has too many nested groups to verify.', 'siteorigin-panels' ) );
		}
		foreach ( $blocks as $index => $block ) {
			$attrs  = (array) ( $block['attrs'] ?? array() );
			$hidden = $restricted || Audience::conditional( $attrs['siteoriginPremium'] ?? null );
			if ( ( $block['blockName'] ?? '' ) !== Editor::BLOCK ) {
				if ( ! empty( $block['innerBlocks'] ) ) {
					$blocks[ $index ]['innerBlocks'] = $this->visit( $block['innerBlocks'], $hidden, $depth + 1, $placements );
				}
				continue;
			}
			$data  = Layout::decode( $attrs['panelsData'] ?? null );
			$prior = $placements ? $placements->changes() : 0;
			$doc   = $placements ? $placements->arrange( $data ) : Layout::complete( $data );
			if ( ! $doc || ! empty( $block['innerBlocks'] ) ) {
				throw new \InvalidArgumentException( __( 'Check incomplete or nested Layout blocks in the editor before refreshing.', 'siteorigin-panels' ) );
			}
			if ( ( $this->recover && ! NestedPlacement::available( $doc ) ) || ( $placements && $placements->changes() === $prior ) ) {
				// Leave unrelated Layout blocks byte-for-byte intact in a recovery draft.
				$this->layouts[] = $doc;
				continue;
			}
			if ( $placements && $hidden ) {
				throw new \InvalidArgumentException( 'Placement recovery cannot change the contents of a restricted block.' );
			}
			$inner = trim( $block['innerHTML'] ?? '' );
			if ( $inner !== '' && ( $inner !== ( $attrs['contentPreview'] ?? null ) || ! Portable::recognizes( $inner ) ) ) {
				throw new \InvalidArgumentException( __( 'A Layout block has other HTML. Review it in the editor before replacing the saved copy.', 'siteorigin-panels' ) );
			}
			if ( ! current_user_can( 'unfiltered_html' ) && Widgets::clean( $doc ) !== $doc ) {
				throw new \InvalidArgumentException( __( 'A user who can save the original widget markup must refresh this layout.', 'siteorigin-panels' ) );
			}
			if ( $this->recover ) {
				$doc = NestedPlacement::recover( $doc );
				// JSON from old widget forms may have contained encoded markup.
				// Validate again after decoding it, without filtering away saved fields.
				if ( ! current_user_can( 'unfiltered_html' ) && Widgets::clean( $doc ) !== $doc ) {
					throw new \InvalidArgumentException( __( 'A user who can save the original widget markup must restore this layout.', 'siteorigin-panels' ) );
				}
			}
			$conditional       = $hidden || Audience::contains( $doc );
			$this->conditional = $this->conditional || $conditional;
			$this->layouts[]   = $doc;
			$next              = Blocks::block( $doc, $attrs, $hidden );
			// The original can be JSON in a string or use keyed collections.
			// The readable copy is independent of that storage convention.
			if ( ! $this->recover && ! $placements ) {
				$next['attrs']['panelsData'] = $attrs['panelsData'];
			}
			$stale = MediaReview::stale( $doc, $inner );
			if ( $stale ) {
				if ( MediaReview::stale( $doc, $next['innerHTML'] ) ) {
					throw new \InvalidArgumentException( MediaReview::manual() );
				}
				$this->media = true;
			}
			$notice = $conditional || $stale ? '' : Portable::refreshNotice( $inner, $next['innerHTML'] );
			if ( $notice !== '' ) {
				throw new \InvalidArgumentException( $notice );
			}
			if ( $block['attrs'] !== $next['attrs'] || $inner !== $next['innerHTML'] ) {
				$blocks[ $index ] = $next;
			}
		}
		return $blocks;
	}

	/**
	 * A companion plugin may normally update its own saved HTML on every edit.
	 * A Page Builder copy deliberately omits that step. Match the exact proposed
	 * body, site, user and post so unrelated and filtered saves stay independent.
	 */
	public static function preservesSiblings( int $id, string $body ): bool {
		return self::$writing !== null && self::$writing === array( get_current_blog_id(), get_current_user_id(), $id, $body );
	}

	/** WordPress must be able to store a reviewed copy without rewriting any sibling. */
	public function store( int $id ) {
		return self::storeExact( $id, $this->body );
	}

	/** @internal Only for the result of a copy review or an authorized restore. */
	public static function storeExact( int $id, string $body ) {
		$original = get_post_field( 'post_content', $id, 'raw' );
		$site     = get_current_blog_id();
		$previous = self::$writing;
		$changed  = false;
		// Let core reject the update before writing when content_save_pre
		// filters (including KSES) changed any part of the proposed document.
		$check = static function ( $empty, $post ) use ( $site, $id, $body, &$changed ) {
			if ( get_current_blog_id() === $site && (int) ( $post['ID'] ?? 0 ) === $id && wp_unslash( $post['post_content'] ?? '' ) !== $body ) {
				$changed = true;
				return true;
			}
			return $empty;
		};
		// A later editor or translation filter can still revise the body
		// after the empty-content check. Leave the previous content in place.
		$guard = static function ( $data, $post ) use ( $site, $id, $body, $original, &$changed ) {
			if ( get_current_blog_id() === $site && (int) ( $post['ID'] ?? 0 ) === $id && wp_unslash( $data['post_content'] ?? '' ) !== $body ) {
				$changed              = true;
				$data['post_content'] = wp_slash( $original );
			}
			return $data;
		};
		add_filter( 'wp_insert_post_empty_content', $check, PHP_INT_MAX, 2 );
		add_filter( 'wp_insert_post_data', $guard, PHP_INT_MAX, 2 );
		self::$writing = array( $site, get_current_user_id(), $id, $body );
		try {
			$result = Blocks::storePrepared( $id, $body );
		} finally {
			self::$writing = $previous;
			remove_filter( 'wp_insert_post_empty_content', $check, PHP_INT_MAX );
			remove_filter( 'wp_insert_post_data', $guard, PHP_INT_MAX );
		}
		if ( $changed ) {
			return new \WP_Error( 'so_refresh_filtered', __( 'A save filter would have changed the page content. Check the blocks in the editor before refreshing.', 'siteorigin-panels' ) );
		}
		return $result;
	}
}
