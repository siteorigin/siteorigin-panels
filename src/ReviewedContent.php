<?php
namespace SiteOrigin\Panels;

/**
 * Keep one reviewed change independent of other saves run by WordPress hooks.
 * A marker travels through core's input array and is never a post column.
 */
final class ReviewedContent {
	private $site;
	private $user;
	private $id;
	private $body;
	private $original;
	private $post;
	private $version;
	private $undo;

	public function __construct( int $id, string $original, string $body, callable $undo ) {
		$this->site     = get_current_blog_id();
		$this->user     = get_current_user_id();
		$this->id       = $id;
		$this->original = $original;
		$this->post     = self::fields( $id );
		$this->body     = $body;
		$this->version  = Documents::reviewVersion( $id );
		$this->undo     = $undo;
	}

	public static function conflict() {
		return new \WP_Error( 'so_conversion_stale', __( 'The page changed during conversion. Review the latest version first.', 'siteorigin-panels' ) );
	}

	/** Avoid looking up ancestors and taxonomy terms when comparing post fields. */
	private static function fields( int $id ): array {
		$post = get_post( $id );
		return $post ? get_object_vars( $post ) : array();
	}

	public function current( int $id, string $body ): bool {
		return $id === $this->id && $body === $this->body &&
			get_current_blog_id() === $this->site && get_current_user_id() === $this->user &&
			current_user_can( 'edit_post', $id ) &&
			( $this->post['post_content'] ?? null ) === $this->original &&
			self::fields( $id ) === $this->post &&
			Documents::reviewVersion( $id ) === $this->version;
	}

	/** Normal editor saves still use the site's usual content filters. */
	public static function update( int $id, string $body, $review = null ) {
		if ( ! $id || ! current_user_can( 'edit_post', $id ) ) {
			return new \WP_Error( 'so_write_denied', __( 'You cannot change this document.', 'siteorigin-panels' ) );
		}
		$post = array(
			'ID'           => $id,
			'post_content' => $body,
		);
		if ( $review instanceof self ) {
			if ( ! $review->current( $id, $body ) ) {
				return self::conflict();
			}
			return $review->commit( $post );
		}
		return wp_update_post( wp_slash( $post ), true );
	}

	private function commit( array $fields ) {
		$marker                      = wp_unique_id( 'so-reviewed-' );
		$fields['_so_panels_review'] = $marker;
		$changed                     = false;
		$conflict                    = false;

		// Core can still decline the update after content_save_pre, including KSES.
		$check = function ( $empty, $post ) use ( $marker, &$changed, &$conflict ) {
			if ( ( $post['_so_panels_review'] ?? null ) === $marker ) {
				$conflict = ! $this->current( (int) ( $post['ID'] ?? 0 ), $this->body );
				$changed  = wp_unslash( $post['post_content'] ?? '' ) !== $this->body;
				return $empty || $conflict || $changed;
			}
			return $empty;
		};

		// A later filter cannot cancel wp_update_post. Use current values if
		// another save completed during the filter, and undo our staged metadata
		// before core can create a revision that mixes the two documents.
		$guard = function ( $data, $post ) use ( $marker, &$changed, &$conflict ) {
			if ( ( $post['_so_panels_review'] ?? null ) !== $marker ) {
				return $data;
			}
			$id       = (int) ( $post['ID'] ?? 0 );
			$conflict = ! $this->current( $id, $this->body );
			$changed  = wp_unslash( $data['post_content'] ?? '' ) !== $this->body;
			if ( $conflict ) {
				$live = self::fields( $id );
				if ( $live ) {
					$data = wp_slash( array_intersect_key( $live, $data ) );
				}
			} elseif ( $changed ) {
				$data['post_content'] = wp_slash( $this->original );
			}
			if ( ( $changed || $conflict ) && $this->site === get_current_blog_id() ) {
				call_user_func( $this->undo );
			}
			return $data;
		};
		add_filter( 'wp_insert_post_empty_content', $check, PHP_INT_MAX, 2 );
		add_filter( 'wp_insert_post_data', $guard, PHP_INT_MAX, 2 );
		try {
			$result = wp_update_post( wp_slash( $fields ), true );
		} finally {
			remove_filter( 'wp_insert_post_empty_content', $check, PHP_INT_MAX );
			remove_filter( 'wp_insert_post_data', $guard, PHP_INT_MAX );
		}
		if ( $conflict ) {
			return self::conflict();
		}
		if ( $changed ) {
			return new \WP_Error( 'so_refresh_filtered', __( 'A save filter would have changed the reviewed content. Check the page and its save filters before trying again.', 'siteorigin-panels' ) );
		}
		return $result;
	}
}
