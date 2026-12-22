<?php
namespace SiteOrigin\Panels;

/**
 * The saved body must match the conversion that the user reviewed. Otherwise
 * the undo record can never match, even with no later edits to the page.
 */
final class ReviewedContent {
	public static function store( int $id, string $body, callable $save, callable $undo ) {
		$original = get_post_field( 'post_content', $id, 'raw' );
		$site     = get_current_blog_id();
		$changed  = false;
		$pending  = true;

		// Core can still decline the update after content_save_pre, including KSES.
		$check = static function ( $empty, $post ) use ( $site, $id, $body, &$changed, &$pending ) {
			if ( $pending && get_current_blog_id() === $site && (int) ( $post['ID'] ?? 0 ) === $id && wp_unslash( $post['post_content'] ?? '' ) !== $body ) {
				$changed = true;
				return true;
			}
			return $empty;
		};

		// Editors and translation filters can also change the text later.
		// At this point we can retain the existing body but cannot cancel
		// wp_update_post. Leave subsequent save_post callbacks independent.
		$guard = static function ( $data, $post ) use ( $site, $id, $body, $original, $undo, &$changed, &$pending ) {
			if ( $pending && get_current_blog_id() === $site && (int) ( $post['ID'] ?? 0 ) === $id ) {
				$pending = false;
				if ( wp_unslash( $data['post_content'] ?? '' ) !== $body ) {
					$changed              = true;
					$data['post_content'] = wp_slash( $original );
					// Avoid a revision containing the old text and new layout.
					$undo();
				}
			}
			return $data;
		};
		add_filter( 'wp_insert_post_empty_content', $check, PHP_INT_MAX, 2 );
		add_filter( 'wp_insert_post_data', $guard, PHP_INT_MAX, 2 );
		try {
			$result = $save();
		} finally {
			remove_filter( 'wp_insert_post_empty_content', $check, PHP_INT_MAX );
			remove_filter( 'wp_insert_post_data', $guard, PHP_INT_MAX );
		}
		if ( $changed ) {
			return new \WP_Error( 'so_refresh_filtered', __( 'A save filter would have changed the reviewed content. Check the page and its save filters before trying again.', 'siteorigin-panels' ) );
		}
		return $result;
	}
}
