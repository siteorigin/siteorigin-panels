<?php
namespace SiteOrigin\Panels;

/**
 * A post may still carry a classic layout after the author switched to blocks.
 * Keep that layout available to revision and recovery tools. Never replace the
 * live block document, including when the last block is deliberately removed.
 */
final class Sources {
	const ARCHIVED = '_so_archived_layout';

	/** Bundle 1 clears classic data when it sees a widget block. This renderer
	 * gives blocks priority while keeping the separate layout recoverable. */
	public static function preserveBundleLayouts() {
		if ( ! defined( 'SOW_BUNDLE_VERSION' ) || version_compare( SOW_BUNDLE_VERSION, '2.0.0-dev', '>=' ) ||
			! class_exists( 'SiteOrigin_Widgets_Bundle_Widget_Block', false ) ||
			! is_callable( array( 'SiteOrigin_Widgets_Bundle_Widget_Block', 'single' ) ) ||
			! method_exists( 'SiteOrigin_Widgets_Bundle_Widget_Block', 'clear_panels_data_for_widget_blocks' ) ) {
			return;
		}
		$cleanup = array( \SiteOrigin_Widgets_Bundle_Widget_Block::single(), 'clear_panels_data_for_widget_blocks' );
		foreach ( get_post_types( array( 'public' => true ) ) as $type ) {
			remove_action( 'rest_after_insert_' . $type, $cleanup, 10 );
		}
	}

	public static function blocks( $content ): bool {
		if ( ! is_string( $content ) || ! has_blocks( $content ) ) {
			return false;
		}
		// Old HTML mirrors can contain a widget with block comments. The root
		// Page Builder wrapper identifies a rendered copy, not a block document.
		if ( preg_match( '/^\s*<div\b[^>]*\bclass\s*=\s*["\'][^"\']*\b(?:panel-layout|so-content)\b/i', $content ) ) {
			return false;
		}
		foreach ( parse_blocks( $content ) as $item ) {
			if ( ! empty( $item['blockName'] ) ) {
				return true;
			}
		}
		return false;
	}

	public static function secondary( $page, $data = null ): bool {
		$id = $page instanceof \WP_Post ? $page->ID : (int) $page;
		if ( $id <= 0 || ! ( $data ?? get_post_meta( $id, 'panels_data', true ) ) ) {
			return false;
		}
		$post = $page instanceof \WP_Post ? $page : get_post( $id );
		return $post && ( get_post_meta( $id, self::ARCHIVED, true ) || self::blocks( $post->post_content ) );
	}

	public static function classic( $id ) {
		$data = get_post_meta( $id, 'panels_data', true );
		return self::secondary( $id, $data ) ? '' : $data;
	}

	public static function updated( $id, $after, $before ) {
		if ( Admin::writing() || $after->post_type === 'revision' || $after->post_content === $before->post_content ||
			! has_blocks( $before->post_content ) || ! get_post_meta( $id, 'panels_data', true ) ) {
			return;
		}
		if ( self::blocks( $before->post_content ) && ! self::blocks( $after->post_content ) ) {
			update_post_meta( $id, self::ARCHIVED, 1 );
		}
	}

	public static function removed( $meta_ids, $id, $key ) {
		if ( $key === 'panels_data' && get_post_meta( $id, self::ARCHIVED, true ) && ! metadata_exists( 'post', $id, $key ) ) {
			delete_metadata( 'post', $id, self::ARCHIVED );
		}
	}
}
