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
		return $this->html;
	}

	public function store( int $id, $review = null ) {
		$context = new EditContext();
		$post    = get_post( $id );
		if ( ! $post || ! current_user_can( 'edit_post', $id ) || ! Layout::validate( $this->layout, true ) ) {
			return new \WP_Error( 'so_mirror_denied', __( 'Could not update the readable copy of this layout.', 'siteorigin-panels' ) );
		}
		$html               = $this->html( $id );
		$post->post_content = $html;
		$method             = apply_filters( 'siteorigin_panels_copy_content_update_method', 'wp_update_post', $post, $id, $this->layout );
		if ( ! $context->current() || ! current_user_can( 'edit_post', $id ) ) {
			return ReviewedContent::conflict();
		}
		if ( $method === 'direct_db' ) {
			if ( $review instanceof ReviewedContent && ! $review->current( $id, $html ) ) {
				return ReviewedContent::conflict();
			}
			global $wpdb;
			$written = $wpdb->update( $wpdb->posts, array( 'post_content' => $html ), array( 'ID' => $id ), array( '%s' ), array( '%d' ) );
			if ( $written === false ) {
				return new \WP_Error( 'so_mirror_failed', __( 'WordPress could not update the readable copy.', 'siteorigin-panels' ) );
			}
			clean_post_cache( $id );
			wp_save_post_revision( $id );
			return $id;
		}

		// Multilingual plugins may recompute a translated slug on a second save.
		// Restrict the override to this post, including when a save hook edits a neighbour.
		$name     = $post->post_name;
		$preserve = static function ( $value, $proposed, $target ) use ( $name, $id ) {
			return (int) $target === $id && $name !== '' ? $name : $value;
		};
		add_filter( 'pre_wp_unique_post_slug', $preserve, PHP_INT_MAX, 3 );
		try {
			return ReviewedContent::update( $id, $html, $review );
		} finally {
			remove_filter( 'pre_wp_unique_post_slug', $preserve, PHP_INT_MAX );
		}
	}
}
