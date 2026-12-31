<?php
namespace SiteOrigin\Panels;

/**
 * Gutenberg restores a revision by sending its entire raw body as a normal
 * post edit. A previous layout may have named rows no longer in the post.
 * Recognize that order only. Never authorize widget values from a revision.
 */
final class RevisionOrder {
	private $site;
	private $post;
	private $body;
	private $matched;

	public function __construct( int $post, string $body ) {
		$this->site = get_current_blog_id();
		$this->post = $post;
		$this->body = $body;
	}

	public function supplies( $candidate, $prior ): bool {
		if ( false === $this->matched || ! $candidate || $this->site !== get_current_blog_id() ) {
			return false;
		}
		$order = Layout::order( $candidate );
		if ( ! $order || ( $prior && wp_json_encode( $order ) === wp_json_encode( Layout::order( $prior ) ) ) ) {
			return false;
		}
		if ( null === $this->matched ) {
			$this->matched = $this->exists();
		}
		return $this->matched && $this->site === get_current_blog_id() && Layout::complete( $candidate );
	}

	/** Match one non-autosave revision without loading this post's entire history. */
	private function exists(): bool {
		global $wpdb;
		if ( ! current_user_can( 'edit_post', $this->post ) || $this->site !== get_current_blog_id() ) {
			return false;
		}
		// Cross-database byte equality, including case and trailing whitespace.
		$id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				WHERE post_parent = %d AND post_type = 'revision' AND post_status = 'inherit'
				AND post_name LIKE %s AND HEX(post_content) = HEX(%s) LIMIT 1",
				$this->post,
				$wpdb->esc_like( $this->post . '-revision' ) . '%',
				$this->body
			)
		);
		return $id && $this->site === get_current_blog_id() && (int) wp_is_post_revision( $id ) === $this->post &&
			! wp_is_post_autosave( $id ) && get_post_field( 'post_content', $id, 'raw' ) === $this->body;
	}
}
