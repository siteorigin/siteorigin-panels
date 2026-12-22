<?php
namespace SiteOrigin\Panels;

/**
 * Sharing a document through a theme, loop or block bypasses the normal
 * template redirect. Resolve the source document before running its widgets.
 */
final class DocumentAccess {
	/** Password cookies can authorize an ordinary request, never a shared index. */
	public static function visible( \WP_Post $post, bool $shared = false ): bool {
		$shared = $shared || Seo::indexing() || doing_action( 'wpseo_head' );
		$status = get_post_status_object( get_post_status( $post ) );
		if ( ( ! $status || ! $status->public ) && ( $shared || ! current_user_can( 'read_post', $post->ID ) ) ) {
			return false;
		}
		if ( $post->post_password === '0' || ( $shared && $post->post_password !== '' ) || post_password_required( $post ) ) {
			return false;
		}
		if ( ! Audience::document( (int) $post->ID ) ) {
			return true;
		}
		if ( $shared ) {
			return false;
		}
		// A block grant is specific to a block. Only the document provider
		// knows whether this visitor may see the page that contains it.
		if ( false !== has_filter( 'siteorigin_premium_document_visible' ) ) {
			return (bool) apply_filters( 'siteorigin_premium_document_visible', true, $post );
		}
		return self::legacy( $post );
	}

	/** A numeric layout ID may also be a temporary ID supplied by a theme. */
	public static function layout( int $id, bool $shared = false ): bool {
		$post = $id > 0 ? get_post( $id ) : null;
		return ! $post || self::visible( $post, $shared );
	}

	/**
	 * The original Premium provider reads the active loop post. Isolate its
	 * per-post state from a surrounding loop and leave the live instance alone.
	 */
	private static function legacy( \WP_Post $post ): bool {
		$class = 'SiteOrigin_Premium_Plugin_Toggle_Visibility_Metabox';
		if ( function_exists( 'siteorigin_premium_document_restricted' ) || ! class_exists( $class, false ) || ! is_callable( array( $class, 'single' ) ) ) {
			return false;
		}
		$active = $class::single();
		if ( false === has_filter( 'the_content', array( $active, 'content_visibility' ) ) ||
			! is_callable( array( $active, 'load_meta' ) ) || ! is_callable( array( $active, 'maybe_hide_context' ) ) ) {
			return false;
		}
		$previous = $GLOBALS['post'] ?? null;
		try {
			$GLOBALS['post'] = $post;
			$provider        = clone $active;
			$provider->load_meta();
			$rule = $provider->premiumMeta ?? null;
			if ( ! is_array( $rule ) || ! in_array( $rule['target'] ?? null, array( 'page', 'content' ), true ) ||
				! in_array( $rule['action'] ?? null, array( 'show', 'disabled', 'disable_logged_in', 'disable_logged_out' ), true ) ) {
				return false;
			}
			$advanced = $rule['advanced'] ?? array();
			if ( ! is_array( $advanced ) || ! is_array( $advanced['scheduling'] ?? array() ) || ! is_array( $advanced['user_roles'] ?? array() ) ) {
				return false;
			}
			return false === $provider->maybe_hide_context( $rule['target'] );
		} finally {
			$GLOBALS['post'] = $previous;
		}
	}
}
