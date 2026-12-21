<?php
namespace SiteOrigin\Panels;

/**
 * The native Preview button on published posts can create a WordPress autosave
 * with no Page Builder fields, or delete it if only the layout changed. Use an
 * independent, short-lived copy. Keep the real post and its revisions intact.
 */
final class PostPreview {
	private static function key( int $id, string $ticket ): string {
		return 'so_preview_' . get_current_user_id() . '_' . $id . '_' . $ticket;
	}

	public static function requested( int $id ): bool {
		return ( $_POST['wp-preview'] ?? '' ) === 'dopreview' && (string) ( $_POST['post_ID'] ?? '' ) === (string) $id;
	}

	public static function link( $link, $post ) {
		if ( ! $post || ! self::requested( $post->ID ) || ! Admin::submitted( $post->ID ) || ! is_string( $_POST['panels_data'] ) ) {
			return $link;
		}
		$doc = Layout::forWrite( Layout::decode( wp_unslash( $_POST['panels_data'] ) ), get_post_meta( $post->ID, 'panels_data', true ) );
		if ( ! $doc || wp_json_encode( $doc, 0, 96 ) === false ) {
			return $link;
		}
		$ticket = wp_generate_uuid4();
		$key    = self::key( $post->ID, $ticket );
		if ( ! set_transient( $key, Widgets::clean( $doc ), 15 * MINUTE_IN_SECONDS ) ) {
			Admin::notice( __( 'Preview could not store the unsaved layout. The saved page is unchanged.', 'siteorigin-panels' ) );
			return $link;
		}
		return add_query_arg(
			array(
				'so_layout_preview' => $ticket,
				'so_preview_nonce'  => wp_create_nonce( $key ),
			),
			$link
		);
	}

	private static function viewing( int $id ): bool {
		return $id > 0 && ! empty( $GLOBALS['wp_query']->is_preview ) && (int) get_queried_object_id() === $id &&
			get_current_user_id() > 0 && current_user_can( 'edit_post', $id );
	}

	/** Older themes can ask for the current user's native WordPress autosave ID. */
	public static function postId( $id ) {
		if ( self::viewing( (int) $id ) ) {
			$autosave = wp_get_post_autosave( $id, get_current_user_id() );
			if ( $autosave ) {
				return $autosave->ID;
			}
		}
		return $id;
	}

	public static function layout( int $id ) {
		if ( Sources::secondary( $id ) ) {
			return '';
		}
		if ( self::viewing( $id ) ) {
			$ticket = $_GET['so_layout_preview'] ?? '';
			$nonce  = $_GET['so_preview_nonce'] ?? '';
			if ( is_string( $ticket ) && is_string( $nonce ) && wp_is_uuid( $ticket, 4 ) ) {
				$key = self::key( $id, $ticket );
				if ( wp_verify_nonce( $nonce, $key ) ) {
					$layout = Layout::validate( get_transient( $key ), true );
					if ( $layout ) {
						return $layout;
					}
				}
			}
			$revision = self::postId( $id );
			if ( $revision !== $id ) {
				$layout = Layout::decode( get_post_meta( $revision, 'panels_data', true ) );
				if ( Layout::validate( $layout, true ) ) {
					return $layout;
				}
			}
		}
		return get_post_meta( $id, 'panels_data', true );
	}
}
