<?php
namespace SiteOrigin\Panels;

/**
 * A content-only fallback for the classic editor. Only HTML computed here can
 * take the provider-specific path that avoids a second execution of save_post.
 */
final class Mirror {
	private $layout;
	private $html;

	public function __construct( array $layout ) {
		$this->layout = $layout;
	}

	public function html( int $id = 0 ): string {
		if ( $id && Audience::document( $id ) ) {
			return '';
		}
		if ( ! isset( $this->html ) ) {
			$this->html = Portable::layout( $this->layout );
		}
		return $id && Unwind::imagePost( $id ) ? Unwind::label( $this->html ) : $this->html;
	}

	public function store( int $id, $review = null ) {
		$context = new EditContext();
		$post    = get_post( $id );
		if ( ! $post || ! current_user_can( 'edit_post', $id ) || ! Layout::validate( $this->layout, true ) ) {
			return new \WP_Error( 'so_mirror_denied', __( 'Could not update the readable copy of this layout.', 'siteorigin-panels' ) );
		}
		// An extension receives the proposed body. Keep the original fields
		// separately so even a mutating callback cannot change the comparison.
		$prior              = clone $post;
		$version            = $review instanceof ReviewedContent ? null : Documents::reviewVersion( $id );
		$html               = $this->html( $id );
		$post->post_content = $html;
		$method             = apply_filters( 'siteorigin_panels_copy_content_update_method', 'wp_update_post', $post, $id, $this->layout );
		if ( ! $context->current() || ! current_user_can( 'edit_post', $id ) ) {
			return ReviewedContent::conflict();
		}
		if ( $method === 'direct_db' ) {
			$ready = $review instanceof ReviewedContent ? $review->current( $id, $html ) : $version === Documents::reviewVersion( $id );
			if ( ! $ready || ! $context->current() ) {
				return ReviewedContent::conflict();
			}
			return self::replace( $context, $prior, $html );
		}

		return ReviewedContent::update( $id, $html, $review );
	}

	/**
	 * Events Manager must not run its publishing logic twice. Check the
	 * original fields in the same statement that changes the readable copy.
	 * HEX preserves case and trailing spaces on MySQL and SQLite alike.
	 */
	private static function replace( EditContext $context, \WP_Post $prior, string $html ) {
		global $wpdb;
		$id = $prior->ID;
		if ( $prior->post_content === $html ) {
			return $id;
		}
		$written = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->posts} SET post_content = %s
				WHERE ID = %d AND post_author = %d AND post_parent = %d AND menu_order = %d
				AND HEX(post_content) = HEX(%s) AND HEX(post_title) = HEX(%s)
				AND HEX(post_excerpt) = HEX(%s) AND HEX(post_name) = HEX(%s)
				AND HEX(post_status) = HEX(%s) AND HEX(post_type) = HEX(%s)
				AND HEX(post_password) = HEX(%s) AND post_modified_gmt = %s",
				$html,
				$id,
				$prior->post_author,
				$prior->post_parent,
				$prior->menu_order,
				$prior->post_content,
				$prior->post_title,
				$prior->post_excerpt,
				$prior->post_name,
				$prior->post_status,
				$prior->post_type,
				$prior->post_password,
				$prior->post_modified_gmt
			)
		);
		if ( ! $context->onSite() ) {
			return ReviewedContent::conflict();
		}
		if ( false === $written ) {
			return new \WP_Error( 'so_mirror_failed', __( 'WordPress could not update the readable copy.', 'siteorigin-panels' ) );
		}
		if ( 1 !== $written ) {
			wp_cache_delete( $id, 'posts' );
			return ReviewedContent::conflict();
		}
		$context->clearPost( $id );
		if ( $context->current() ) {
			$context->revision( $id );
		}
		return $id;
	}
}
