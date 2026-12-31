<?php
namespace SiteOrigin\Panels;

/**
 * A post may still carry a classic layout after the author switched to blocks.
 * Keep that layout available to revision and recovery tools. Never replace the
 * live block document, including when the last block is deliberately removed.
 */
final class Sources {
	const ARCHIVED = '_so_archived_layout';

	/** A classic layout or a block, including one inside a synced pattern. */
	public static function owns( $post ): bool {
		return $post instanceof \WP_Post && $post->ID > 0 &&
			( IndexPatterns::hasLayout( $post->post_content ) || self::classic( $post->ID ) );
	}

	/**
	 * Core's quick checks look for a single literal space. Its block parser
	 * also reads tabs, newlines and runs of whitespace from older exports.
	 * Use this as a prefilter. Only the parsed blocks can identify a target.
	 */
	public static function hasLayout( $content ): bool {
		if ( ! is_string( $content ) ) {
			$post    = $content ? get_post( $content ) : null;
			$content = $post->post_content ?? '';
		}
		return strpos( $content, 'wp:' . Editor::BLOCK ) !== false &&
			( has_block( Editor::BLOCK, $content ) || preg_match( '~<!--\s+wp:' . preg_quote( Editor::BLOCK, '~' ) . '\s~', $content ) );
	}

	public static function hasBlocks( $content ): bool {
		return is_string( $content ) && ( has_blocks( $content ) ||
			( strpos( $content, 'wp:' ) !== false && preg_match( '~<!--\s+wp:[a-z]~', $content ) ) );
	}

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
		if ( ! is_string( $content ) || ! self::hasBlocks( $content ) ) {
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

	/** A provider can notify us twice. Keep a draft's own edits and the source's original encoding. */
	public static function duplicate( int $from, int $to ) {
		if ( $from <= 0 || $to <= 0 || $from === $to || ! get_post( $to ) || wp_is_post_revision( $to ) ||
			metadata_exists( 'post', $to, 'panels_data' ) ) {
			return;
		}
		$layout = self::classic( $from );
		if ( Layout::validate( Layout::decode( $layout ), true ) ) {
			if ( add_post_meta( $to, 'panels_data', wp_slash( $layout ), true ) ) {
				ClassicMaps::store( $to, $layout, ClassicMaps::read( $from, $layout ) );
			}
		}
	}

	public static function updated( $id, $after, $before ) {
		if ( Admin::writing() || $after->post_type === 'revision' || $after->post_content === $before->post_content ||
			! self::hasBlocks( $before->post_content ) || ! get_post_meta( $id, 'panels_data', true ) ) {
			return;
		}
		if ( self::blocks( $before->post_content ) && ! self::blocks( $after->post_content ) ) {
			update_post_meta( $id, self::ARCHIVED, 1 );
		}
	}

	public static function removed( $meta_ids, $id, $key ) {
		if ( $key === 'panels_data' && ! metadata_exists( 'post', $id, $key ) ) {
			if ( get_post_meta( $id, self::ARCHIVED, true ) ) {
				delete_metadata( 'post', $id, self::ARCHIVED );
			}
			ClassicMaps::store( $id, null, array() );
		}
	}
}
