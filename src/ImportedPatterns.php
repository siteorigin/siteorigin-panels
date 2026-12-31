<?php
namespace SiteOrigin\Panels;

/**
 * An imported synced pattern can receive a new post ID. Resolve its users
 * only inside this batch, after the importer and widget selectors finish.
 */
final class ImportedPatterns {
	private $context;
	private $review;
	private $created  = array();
	private $records  = array();
	private $targets  = array();
	private $seen     = array();
	private $resolved = array();
	private $visiting = array();

	public function __construct() {
		$this->context = new EditContext();
		if ( PatternReview::screen() ) {
			$this->review = new PatternReview();
		}
	}

	public function created( \WP_Post $post ) {
		if ( is_string( $post->post_content ) && ( 'wp_block' === $post->post_type || PatternReferences::possible( $post->post_content ) ) ) {
			$this->created[ $post->ID ] = array( $post->post_type, (int) $post->post_author, hash( 'sha256', $post->post_content ) );
		}
	}

	/** Confirm the raw export, processed fields and freshly inserted post agree. */
	public function inserted( int $id, int $source, $fields, $item, $body ) {
		if ( ! isset( $this->created[ $id ] ) || ! is_string( $body ) || ! is_string( $item['post_content'] ?? null ) ||
			! $source || $source !== MediaCache::id( $item['post_id'] ?? null ) || ! empty( $fields['ID'] ) ) {
			return;
		}
		list( $type, $author, $digest ) = $this->created[ $id ];
		unset( $this->created[ $id ] );
		if ( $type !== ( $item['post_type'] ?? null ) || $type !== ( $fields['post_type'] ?? null ) ||
			! $author || $author !== MediaCache::id( $fields['post_author'] ?? null ) || hash( 'sha256', $body ) !== $digest ||
			( 'wp_block' !== $type && ! is_post_type_viewable( $type ) ) ) {
			return;
		}

		$refs = PatternReferences::scan( $body, $owned );
		if ( ! $refs && ( 'wp_block' !== $type || ! $owned ) ) {
			return;
		}
		if ( $body !== $item['post_content'] ) {
			$raw = PatternReferences::scan( $item['post_content'], $original );
			if ( array_values( $raw ) !== array_values( $refs ) || $original !== $owned ) {
				return;
			}
		}
		$this->records[ $id ] = compact( 'source', 'type', 'author', 'digest', 'refs', 'owned' );
	}

	public function tracks( int $id ): bool {
		return isset( $this->records[ $id ] );
	}

	/** The metadata pass also sees reused destinations. A second match is ambiguous. */
	public function record( int $id, int $source, array $item ) {
		if ( $this->review && 'wp_block' === ( $item['post_type'] ?? null ) && is_string( $item['post_content'] ?? null ) ) {
			$this->review->pattern( $source, $id, $item['post_content'] );
		}
		$record = $this->records[ $id ] ?? null;
		if ( isset( $this->seen[ $source ] ) || ! $record || $record['source'] !== $source || $record['type'] !== ( $item['post_type'] ?? null ) ) {
			$this->seen[ $source ] = 0;
			unset( $this->targets[ $source ] );
			return;
		}
		$this->seen[ $source ] = $id;
		if ( 'wp_block' === $record['type'] && 'publish' === ( $item['status'] ?? null ) && '' === ( $item['post_password'] ?? '' ) ) {
			$this->targets[ $source ] = $id;
		}
	}

	public function duplicate( $item ) {
		$source = MediaCache::id( $item['post_id'] ?? null );
		if ( $source && $this->context->current() ) {
			$this->seen[ $source ] = 0;
			unset( $this->targets[ $source ] );
		}
	}

	/** A verified URL substitution or widget save can move the reference offsets. */
	public function updated( int $id, string $before, $result ) {
		if ( ! isset( $this->records[ $id ] ) ) {
			return;
		}
		$record = $this->records[ $id ];
		unset( $this->records[ $id ] );
		if ( $id !== $result || hash( 'sha256', $before ) !== $record['digest'] || ! $this->context->current() ) {
			return;
		}
		$body = get_post_field( 'post_content', $id, 'raw' );
		$refs = PatternReferences::scan( $body, $owned );
		if ( $owned === $record['owned'] && array_values( $refs ) === array_values( $record['refs'] ) ) {
			$record['digest']     = hash( 'sha256', $body );
			$record['refs']       = $refs;
			$this->records[ $id ] = $record;
		}
	}

	/** A draft page can be edited. Only a published, shared pattern can be a target. */
	private function current( int $id ) {
		$record = $this->records[ $id ] ?? null;
		if ( ! $record || ( $this->seen[ $record['source'] ] ?? 0 ) !== $id ||
			! $this->context->current() || ! current_user_can( 'import' ) || ! current_user_can( 'edit_post', $id ) ) {
			return null;
		}
		$post = get_post( $id );
		if ( ! $post || $post->post_type !== $record['type'] || (int) $post->post_author !== $record['author'] ||
			in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ||
			hash( 'sha256', $post->post_content ) !== $record['digest'] ||
			metadata_exists( 'post', $id, LayoutImport::BACKUP ) || EditContext::lockError( $id ) ) {
			return null;
		}
		if ( 'wp_block' === $post->post_type &&
			( 'publish' !== $post->post_status || '' !== $post->post_password || 'unsynced' === get_post_meta( $id, 'wp_pattern_sync_status', true ) ||
				! current_user_can( 'read_post', $id ) || ! DocumentAccess::visible( $post, true ) ) ) {
			return null;
		}
		return $this->context->current() ? $post : null;
	}

	/** ImportUpdate repeats this check after content and save filters run. */
	public function valid( string $key, int $id ): bool {
		return ! empty( $this->resolved[ $id ] ) && 'pattern: ' . $this->records[ $id ]['source'] === $key && $this->current( $id );
	}

	public function finish() {
		if ( $this->targets ) {
			foreach ( $this->records as $id => $record ) {
				if ( $record['refs'] && $this->context->current() ) {
					$this->resolve( $id );
				}
			}
		}
		if ( $this->review ) {
			$this->review->display( $this->records, $this->context );
		}
	}

	/** Walk children first. A cycle or excessive nesting disqualifies the chain. */
	private function resolve( int $id ) {
		if ( isset( $this->visiting[ $id ] ) || count( $this->visiting ) >= Layout::MAX_DEPTH ) {
			return null;
		}
		if ( isset( $this->resolved[ $id ] ) ) {
			return $this->resolved[ $id ];
		}
		$this->resolved[ $id ] = false;
		$post                  = $this->current( $id );
		if ( ! $post ) {
			return false;
		}
		$this->visiting[ $id ] = true;
		try {
			$record = $this->records[ $id ];
			$used   = array();
			$mapped = array();
			foreach ( array_unique( $record['refs'] ) as $source ) {
				$target = $this->targets[ $source ] ?? 0;
				if ( ! $target ) {
					continue;
				}
				$child = $this->resolve( $target );
				if ( null === $child ) {
					return null;
				}
				if ( $child ) {
					$used[ 'pattern: ' . $source ] = $target;
					if ( $source !== $target ) {
						$mapped[ $source ] = $target;
					}
				}
			}
			if ( $mapped ) {
				if ( ! $this->context->current() || metadata_exists( 'post', $id, 'panels_data' ) ) {
					return false;
				}
				$next   = PatternReferences::replace( $post->post_content, $record['refs'], $mapped );
				$review = new ImportUpdate( $post, $next, $used, $this );
				if ( ! $review->readable() || Documents::write( $id, null, $review ) !== $id ) {
					return false;
				}
				$this->records[ $id ]['digest'] = hash( 'sha256', $next );
				if ( $this->review && $this->current( $id ) ) {
					$this->review->applied( $id, $mapped );
				}
			}
			$this->resolved[ $id ] = 'wp_block' === $record['type'] && ( $used || $record['owned'] ) && $this->current( $id );
			return $this->resolved[ $id ];
		} finally {
			unset( $this->visiting[ $id ] );
		}
	}
}
