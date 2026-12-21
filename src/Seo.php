<?php
namespace SiteOrigin\Panels;

/** Read saved layouts for indexers. A provider must never create a new layout revision. */
final class Seo {
	private static $reading = array();

	public static function indexing(): bool {
		return ! empty( self::$reading );
	}

	public static function register() {
		$providers = Compatibility::seo();
		if ( ! in_array( true, $providers, true ) && ! function_exists( 'yoast_wpseo_video_seo_init' ) ) {
			return;
		}
		require_once __DIR__ . '/seo-compat.php';
		if ( $providers['yoast'] ) {
			add_filter( 'wpseo_sitemap_urlimages', 'siteorigin_yoast_sitemap_images_compat', 10, 2 );
			if ( is_callable( array( 'WPSEO_Options', 'get' ) ) && \WPSEO_Options::get( 'opengraph' ) ) {
				add_filter( 'the_content', 'siteorigin_yoast_opengraph_panels_disable', 1 );
			}
		}
		if ( $providers['yoast'] || function_exists( 'yoast_wpseo_video_seo_init' ) ) {
			add_filter( 'wpseo_video_index_content', 'siteorigin_yoast_video_render_page_builder', 10, 3 );
		}
		if ( $providers['rankMath'] ) {
			add_filter( 'rank_math/sitemap/content_before_parse_html_images', 'siteorigin_rank_math_sitemap', 10, 2 );
		}
		if ( $providers['seopress'] ) {
			add_filter( 'seopress_dom_analysis_get_post_content', 'siteorigin_panels_seopress_compat', 15, 2 );
			add_filter( 'seopress_content_analysis_word_count_content', 'siteorigin_panels_seopress_compat', 15, 2 );
		}
	}

	/** Only the nested excerpt in the Open Graph pass should bypass the renderer. */
	public static function body( $enabled ) {
		return doing_action( 'wpseo_head' ) ? false : $enabled;
	}

	private static function readable( $post, bool $editor ): bool {
		if ( ! $post instanceof \WP_Post || ! empty( $post->post_password ) || isset( self::$reading[ $post->ID ] ) ) {
			return false;
		}
		return is_post_publicly_viewable( $post ) || ( $editor && current_user_can( 'edit_post', $post->ID ) );
	}

	/** Preserve non-layout siblings without firing unrelated dynamic block callbacks. */
	private static function blocks( array $blocks, bool $static, int $level = 0, bool $conditional = false ): array {
		if ( $level >= Layout::MAX_DEPTH ) {
			return $blocks;
		}
		foreach ( $blocks as $index => $block ) {
			$hidden = $conditional || Audience::conditional( $block['attrs']['siteoriginPremium'] ?? null );
			if ( ( $block['blockName'] ?? '' ) !== Editor::BLOCK ) {
				if ( ! empty( $block['innerBlocks'] ) ) {
					$blocks[ $index ]['innerBlocks'] = self::blocks( $block['innerBlocks'], $static, $level + 1, $hidden );
				}
				continue;
			}
			$data = Layout::validate( Layout::decode( $block['attrs']['panelsData'] ?? null ), true );
			if ( $data || $hidden ) {
				$key              = $block['attrs']['builder_id'] ?? wp_unique_id( 'seo-' );
				$value            = $hidden ? '' : self::layout( $data, $key, $static );
				$blocks[ $index ] = array(
					'blockName'    => null,
					'attrs'        => array(),
					'innerBlocks'  => array(),
					'innerHTML'    => $value,
					'innerContent' => array( $value ),
				);
			}
		}
		return $blocks;
	}

	private static function layout( array $data, $key, bool $static ): string {
		if ( $static ) {
			return Portable::layout( $data );
		}
		$renderer = Plugin::renderer();
		$html     = $renderer->render( $renderer->canonicalize_layout_id( $key ), false, $data, $tree, true );
		return $html !== '' ? $html : Portable::layout( $data );
	}

	/** Use live widget HTML only when requested for media discovery in a saved public layout. */
	private static function document( $post, bool $static ) {
		if ( ! self::readable( $post, $static ) ) {
			return null;
		}
		$classic = Layout::validate( Layout::decode( Sources::classic( $post->ID ) ), true );
		if ( ! $classic && ! has_block( Editor::BLOCK, $post->post_content ) ) {
			return null;
		}
		if ( Audience::document( $post->ID ) ) {
			return '';
		}
		$bindings                   = array( 'post', 'SITEORIGIN_PANELS_PREVIEW_RENDER', 'siteorigin_widgets_inline_styles' );
		$state                      = array_intersect_key( $GLOBALS, array_flip( $bindings ) );
		$styles                     = Plugin::renderer()->inline_css;
		$styleQueue                 = wp_styles()->queue;
		$scriptQueue                = wp_scripts()->queue;
		self::$reading[ $post->ID ] = true;
		try {
			$GLOBALS['post']                             = $post;
			$GLOBALS['SITEORIGIN_PANELS_PREVIEW_RENDER'] = true;
			if ( $classic ) {
				return self::layout( $classic, $post->ID, $static );
			}
			return serialize_blocks( self::blocks( parse_blocks( $post->post_content ), $static ) );
		} finally {
			unset( self::$reading[ $post->ID ] );
			foreach ( $bindings as $name ) {
				if ( array_key_exists( $name, $state ) ) {
					$GLOBALS[ $name ] = $state[ $name ];
				} else {
					unset( $GLOBALS[ $name ] );
				}
			}
			Plugin::renderer()->inline_css = $styles;
			wp_styles()->queue             = $styleQueue;
			wp_scripts()->queue            = $scriptQueue;
		}
	}

	public static function media( $content, $post ) {
		$post = $post ? get_post( $post ) : null;
		return self::document( $post, false ) ?? $content;
	}

	public static function analysis( $content, $context = null ) {
		$id = $context instanceof \WP_Post ? $context->ID : $context;
		if ( ! is_numeric( $id ) ) {
			$id = $_GET['post'] ?? $_GET['post_id'] ?? 0;
		}
		$post = is_numeric( $id ) && $id > 0 ? get_post( (int) $id ) : null;
		$html = self::document( $post, true );
		if ( $html === null ) {
			return $content;
		}
		$tags        = array_fill_keys( explode( ' ', 'p br strong b i em q blockquote cite caption table thead tbody tr td th h1 h2 h3 h4 h5 h6 ul ol li figure figcaption' ), array() );
		$tags['a']   = array(
			'href'  => true,
			'title' => true,
		);
		$tags['img'] = array(
			'src'   => true,
			'alt'   => true,
			'title' => true,
		);
		return wp_kses( $html, $tags );
	}

	private static function sources( string $html ): \Generator {
		if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
			$tags = new \WP_HTML_Tag_Processor( $html );
			while ( $tags->next_tag( 'IMG' ) ) {
				yield $tags->get_attribute( 'data-src' ) ?: $tags->get_attribute( 'src' );
			}
		} elseif ( $html !== '' && class_exists( 'DOMDocument' ) ) {
			$doc = new \DOMDocument();
			$doc->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
			foreach ( $doc->getElementsByTagName( 'img' ) as $tag ) {
				yield $tag->getAttribute( 'data-src' ) ?: $tag->getAttribute( 'src' );
			}
		}
	}

	private static function url( $candidate ): string {
		if ( ! is_string( $candidate ) || $candidate === '' ) {
			return '';
		}
		if ( strpos( $candidate, '//' ) === 0 ) {
			$candidate = set_url_scheme( $candidate );
		} elseif ( strpos( $candidate, '/' ) === 0 ) {
			$candidate = home_url( $candidate );
		}
		$url = esc_url_raw( $candidate, array( 'http', 'https' ) );
		return wp_parse_url( $url, PHP_URL_HOST ) ? $url : '';
	}

	public static function images( $list, $id ) {
		$post = $id ? get_post( $id ) : null;
		$html = self::document( $post, false );
		if ( ! $html || ! is_array( $list ) ) {
			return $list;
		}
		// Widgets Bundle 2 resolves native widget blocks at a later priority
		// with their parent visibility and current settings. The serialized
		// fallback beside a Layout may still describe an older image.
		if ( is_callable( array( \SiteOrigin\Widgets\Indexing::class, 'withoutWidgets' ) ) ) {
			$html = \SiteOrigin\Widgets\Indexing::withoutWidgets( $html );
		}
		$seen = array();
		foreach ( $list as $item ) {
			$seen[ self::url( $item['src'] ?? null ) ] = true;
		}
		foreach ( self::sources( $html ) as $raw ) {
			$url = self::url( $raw );
			if ( ! $url || isset( $seen[ $url ] ) ) {
				continue;
			}
			$seen[ $url ] = true;
			$source       = apply_filters( 'wpseo_xml_sitemap_img_src', $url, $post );
			$item         = apply_filters( 'wpseo_xml_sitemap_img', array( 'src' => $source ), $post );
			$final        = is_array( $item ) ? self::url( $item['src'] ?? null ) : '';
			if ( is_array( $item ) && $final && ( $final === $url || ! isset( $seen[ $final ] ) ) ) {
				$item['src']    = $final;
				$list[]         = $item;
				$seen[ $final ] = true;
			}
		}
		return $list;
	}
}
