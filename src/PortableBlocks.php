<?php
namespace SiteOrigin\Panels;

/** Core Block widgets can mix saved HTML with results that exist only at render time. */
final class PortableBlocks {
	public static function notice(): string {
		return __( 'This layout includes blocks that load content when the page opens. The HTML copy cannot keep their live results. Keep the layout or use the block editor.', 'siteorigin-panels' );
	}

	public static function contains( array $doc, int $depth = 0 ): bool {
		foreach ( $doc['widgets'] ?? array() as $widget ) {
			$class = Layout::widgetClass( Layout::info( $widget )['class'] ?? '' );
			if ( Widgets::displayClass( $class ) === 'WP_Widget_Block' && self::live( $widget['content'] ?? null ) ) {
				return true;
			}
			if ( Layout::isBuilderWidget( $class ) && $depth < Layout::MAX_DEPTH ) {
				$child = Layout::nested( $widget['panels_data'] ?? null );
				if ( $child && self::contains( $child, $depth + 1 ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Never invoke a renderer or resolve a synced pattern as the editor. */
	public static function live( $content ): bool {
		if ( ! Sources::hasBlocks( $content ) ) {
			return false;
		}
		$pending = parse_blocks( $content );
		while ( $pending ) {
			$block = array_pop( $pending );
			$name  = $block['blockName'] ?? '';
			if ( ! $name ) {
				continue;
			}
			if ( ! is_array( $block['attrs'] ?? null ) || ! empty( $block['attrs']['metadata']['bindings'] ) || in_array( $name, array( 'core/shortcode', 'core/block', 'core/post-template', 'core/query', 'core/template-part' ), true ) ) {
				return true;
			}
			if ( empty( $block['innerBlocks'] ) && trim( (string) ( $block['innerHTML'] ?? '' ) ) === '' ) {
				$type = \WP_Block_Type_Registry::get_instance()->get_registered( $name );
				if ( ! $type || $type->is_dynamic() ) {
					return true;
				}
			}
			foreach ( $block['innerBlocks'] ?? array() as $child ) {
				$pending[] = $child;
			}
		}
		return false;
	}

	/** A link remains current when articles are edited, hidden or removed.
	 * Never point a filtered list at a different collection of posts. */
	private static function posts( array $attrs ): string {
		if ( ! empty( $attrs['categories'] ) || ! empty( $attrs['selectedAuthor'] ) || ! empty( $attrs['metadata']['bindings'] ) ) {
			return '';
		}
		if ( get_option( 'show_on_front' ) === 'page' ) {
			$id   = (int) get_option( 'page_for_posts' );
			$page = $id > 0 ? get_post( $id ) : null;
			if ( ! $page || $page->post_type !== 'page' || $page->post_status !== 'publish' || $page->post_password !== '' || Audience::document( $id ) ) {
				return '';
			}
		}
		$url = esc_url( get_post_type_archive_link( 'post' ) );
		return $url ? '<p><a href="' . $url . '">' . esc_html__( 'View all posts', 'siteorigin-panels' ) . '</a></p>' : '';
	}

	private static function fragment( array $block, int $depth ): string {
		if ( $depth > 96 || ( ! empty( $block['blockName'] ) && ! is_array( $block['attrs'] ?? null ) ) ) {
			return '';
		}
		if ( ( $block['blockName'] ?? '' ) === 'core/latest-posts' && empty( $block['innerBlocks'] ) && trim( $block['innerHTML'] ) === '' ) {
			return self::posts( (array) $block['attrs'] );
		}
		$next = 0;
		$html = '';
		foreach ( $block['innerContent'] as $part ) {
			$html .= is_string( $part ) ? $part : self::fragment( $block['innerBlocks'][ $next++ ], $depth + 1 );
		}
		return $html;
	}

	/** Called after visibility filtering and before the final static HTML cleanup. */
	public static function content( string $content ): string {
		if ( strpos( $content, 'latest-posts' ) === false || ! Sources::hasBlocks( $content ) ) {
			return $content;
		}
		$html = '';
		foreach ( parse_blocks( $content ) as $block ) {
			$html .= self::fragment( $block, 0 );
		}
		return $html;
	}
}
