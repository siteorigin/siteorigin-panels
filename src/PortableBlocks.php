<?php
namespace SiteOrigin\Panels;

/** Core Block widgets can mix saved HTML with results that exist only at render time. */
final class PortableBlocks {
	const MIRROR  = 'siteorigin-premium/mirror';
	const PRODUCT = 'siteorigin-premium/product';

	/** Core adds rendering callbacks to some ordinary saved blocks to refine
	 * their markup. The text, links and media are still in the document. */
	const SAVED_MARKUP = array(
		'core/button',
		'core/cover',
		'core/file',
		'core/gallery',
		'core/heading',
		'core/image',
		'core/list',
		'core/media-text',
		'core/video',
	);

	public static function notice(): string {
		return __( 'Some blocks, article lists or widget shortcodes need their original settings. Keep the layout or use a Layout block to preserve the live content.', 'siteorigin-panels' );
	}

	/** A list may still have a static heading when its live query is unavailable. */
	public static function liveWidget( string $class, array $widget ): bool {
		$name = Widgets::displayClass( $class );
		return isset( MissingWidget::LISTINGS[ $name ] ) ||
			in_array( $name, array( 'SiteOrigin_Panels_Widgets_PostLoop', 'WP_Widget_Recent_Posts' ), true ) ||
			( $name === 'WP_Widget_Block' && self::live( $widget['content'] ?? null ) );
	}

	public static function contains( array $doc, int $depth = 0 ): bool {
		foreach ( $doc['widgets'] ?? array() as $widget ) {
			$class = Layout::widgetClass( Layout::info( $widget )['class'] ?? '' );
			if ( WidgetShortcode::embedded( $widget ) || self::liveWidget( $class, $widget ) ) {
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
		$pending  = parse_blocks( $content );
		$registry = \WP_Block_Type_Registry::get_instance();
		while ( $pending ) {
			$block = array_pop( $pending );
			$name  = $block['blockName'] ?? '';
			if ( ! $name ) {
				continue;
			}
			$attrs = $block['attrs'] ?? null;
			if ( ! is_string( $name ) || ! is_array( $attrs ) || ! empty( $attrs['metadata']['bindings'] ) ) {
				return true;
			}
			if ( in_array( $name, array( 'core/shortcode', 'core/block', 'core/post-template', 'core/query', 'core/template-part', self::MIRROR, self::PRODUCT ), true ) ) {
				return true;
			}
			if ( ! empty( $attrs['useFeaturedImage'] ) && in_array( $name, array( 'core/cover', 'core/media-text' ), true ) ) {
				return true;
			}
			// A dynamic provider can save a placeholder, including editable
			// child blocks. Losing the enclosing comment loses the provider.
			$type = $registry->get_registered( $name );
			if ( ! $type ) {
				return true;
			}
			if ( $type->is_dynamic() ) {
				$empty = empty( $block['innerBlocks'] ) && trim( (string) ( $block['innerHTML'] ?? '' ) ) === '';
				if ( $empty || ! in_array( $name, self::SAVED_MARKUP, true ) ) {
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
	public static function posts( array $attrs = array() ): string {
		if ( ! empty( $attrs['categories'] ) || ! empty( $attrs['selectedAuthor'] ) || ! empty( $attrs['metadata']['bindings'] ) ) {
			return '';
		}
		if ( get_option( 'show_on_front' ) === 'page' ) {
			$id   = Layout::positiveInt( get_option( 'page_for_posts' ) );
			$page = $id > 0 ? get_post( $id ) : null;
			if ( ! $page || $page->post_type !== 'page' || $page->post_status !== 'publish' || $page->post_password !== '' || Audience::document( $id ) ) {
				return '';
			}
		}
		$url = esc_url( get_post_type_archive_link( 'post' ) );
		return $url ? '<p><a href="' . $url . '">' . esc_html__( 'View all posts', 'siteorigin-panels' ) . '</a></p>' : '';
	}

	/** Only inside the Block widget. An active provider owns its output,
	 * including any intentional decision to return an empty string. */
	public static function missing( $html, $block ) {
		$name = $block['blockName'] ?? '';
		if ( ! is_string( $name ) || strpos( $name, 'sowb/' ) !== 0 || \WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) {
			return $html;
		}
		if ( ! is_array( $block['attrs'] ?? null ) || ! empty( $block['_so_panels_conditional'] ) || Audience::contains( $block['attrs'] ) ) {
			return '';
		}
		if ( $html !== '' || ! empty( $block['innerBlocks'] ) || ! empty( $block['innerHTML'] ) ) {
			return $html;
		}
		return self::bundle( $name, $block['attrs'], 0 );
	}

	/** A preview can contain temporary results. Only use public widget data. */
	private static function bundle( string $name, array $attrs, int $level ): string {
		if ( $level >= Layout::MAX_DEPTH || ! is_array( $attrs['widgetData'] ?? null ) ) {
			return '';
		}
		$class = MissingWidget::bundleClass( $name, $attrs );
		return $class === '' ? '' : Portable::widget( $class, $attrs['widgetData'], $level + 1 );
	}

	/** The provider must resolve a current, public record. Stored previews can go stale. */
	private static function premium( string $name, array $attrs, int $level ): string {
		if ( $level >= Layout::MAX_DEPTH || ! empty( $attrs['metadata']['bindings'] ) || Audience::contains( $attrs ) ) {
			return '';
		}
		unset( $attrs['fallback'] );
		if ( $name === self::MIRROR ) {
			if ( ! is_string( $attrs['mirror'] ?? null ) || trim( $attrs['mirror'] ) === '' ) {
				return '';
			}
			$copy = apply_filters( 'siteorigin_panels_portable_mirror', '', $attrs, $level + 1 );
		} else {
			if ( ! Layout::positiveInt( $attrs['product'] ?? null ) ) {
				return '';
			}
			unset( $attrs['title'], $attrs['url'] );
			$copy = apply_filters( 'siteorigin_panels_portable_product', '', $attrs, $level + 1 );
		}
		return is_string( $copy ) ? $copy : '';
	}

	private static function fragment( array $block, int $depth, int $level ): string {
		$name = $block['blockName'] ?? '';
		if ( $depth > 96 || ! is_string( $name ) || ( $name !== '' && ! is_array( $block['attrs'] ?? null ) ) ) {
			return '';
		}
		if ( $name === self::MIRROR || $name === self::PRODUCT ) {
			return self::premium( $name, $block['attrs'], $level );
		}
		if ( $name === 'core/gallery' && empty( $block['innerBlocks'] ) ) {
			return MediaReview::gallery( $block['innerHTML'] ?? '', $block['attrs'] );
		}
		$id = $name === '' ? 0 : MediaCache::blockId( $name, $block['attrs'] );
		if ( $id && get_post_type( $id ) === 'attachment' && PortableMedia::restricted( $id ) ) {
			// A Cover or Media & Text block can own independent paragraphs,
			// headings and buttons. Keep these without the media wrapper.
			$children = '';
			if ( $name === 'core/cover' || $name === 'core/media-text' ) {
				foreach ( $block['innerBlocks'] ?? array() as $child ) {
					$children .= self::fragment( $child, $depth + 1, $level );
				}
			}
			return $children;
		}
		if ( strpos( $name, 'sowb/' ) === 0 && Audience::contains( $block['attrs'] ) ) {
			return '';
		}
		if ( empty( $block['innerBlocks'] ) && trim( $block['innerHTML'] ?? '' ) === '' ) {
			if ( $name === 'core/latest-posts' ) {
				return self::posts( $block['attrs'] );
			}
			if ( strpos( $name, 'sowb/' ) === 0 ) {
				return self::bundle( $name, $block['attrs'], $level );
			}
		}
		$next = 0;
		$html = '';
		foreach ( $block['innerContent'] ?? array() as $part ) {
			if ( is_string( $part ) ) {
				$html .= $part;
			} else {
				$child = $block['innerBlocks'][ $next++ ] ?? null;
				if ( is_array( $child ) ) {
					$html .= self::fragment( $child, $depth + 1, $level );
				}
			}
		}
		return $html;
	}

	/** Called after visibility filtering and before the final static HTML cleanup. */
	public static function content( string $content, int $level = 0 ): string {
		if ( ! Sources::hasBlocks( $content ) ) {
			return $content;
		}
		$media = preg_match( '~wp:(?:core/)?(?:image|cover|video|audio|media-text|file|gallery)(?=\s|/|-->)~', $content );
		if ( ! $media && strpos( $content, 'latest-posts' ) === false && strpos( $content, 'wp:sowb/' ) === false && strpos( $content, 'wp:siteorigin-premium/' ) === false ) {
			return $content;
		}
		$blocks = parse_blocks( $content );
		if ( $media ) {
			MediaCache::primeBlocks( $blocks );
		}
		$html = '';
		foreach ( $blocks as $block ) {
			$html .= self::fragment( $block, 0, $level );
		}
		return $html;
	}
}
