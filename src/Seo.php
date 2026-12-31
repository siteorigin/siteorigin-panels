<?php
namespace SiteOrigin\Panels;

/** Read saved layouts for indexers. A provider must never create a new layout revision. */
final class Seo {
	private static $reading = array();

	public static function indexing(): bool {
		return ! empty( self::$reading );
	}

	public static function register() {
		add_filter( 'siteorigin_premium_shared_source_restricted', array( SharedDescriptions::class, 'restricted' ), 10, 3 );
		$providers = Compatibility::seo();
		if ( ! in_array( true, $providers, true ) && ! function_exists( 'yoast_wpseo_video_seo_init' ) ) {
			return;
		}
		require_once __DIR__ . '/seo-compat.php';
		add_action( 'template_redirect', array( SharedDescriptions::class, 'singular' ), 3 );
		if ( $providers['yoast'] ) {
			add_filter( 'wpseo_pre_analysis_post_content', array( self::class, 'yoastContent' ), 15, 2 );
			add_filter( 'wpseo_sitemap_content_before_parse_html_images', array( ImageSitemaps::class, 'withoutMirrors' ) );
			add_filter( 'wpseo_sitemap_urlimages', 'siteorigin_yoast_sitemap_images_compat', 10, 2 );
			if ( is_callable( array( 'WPSEO_Options', 'get' ) ) && \WPSEO_Options::get( 'opengraph' ) ) {
				add_filter( 'the_content', 'siteorigin_yoast_opengraph_panels_disable', 1 );
			}
		}
		if ( $providers['yoast'] || function_exists( 'yoast_wpseo_video_seo_init' ) ) {
			add_filter( 'wpseo_video_index_content', 'siteorigin_yoast_video_render_page_builder', 10, 3 );
		}
		if ( $providers['rankMath'] ) {
			add_filter( 'rank_math/sitemap/urlimages', array( ImageSitemaps::class, 'rankImages' ), 10, 2 );
			add_filter( 'rank_math/sitemap/content_before_parse_html_images', 'siteorigin_rank_math_sitemap', 10, 2 );
		}
		if ( $providers['seopress'] ) {
			add_filter( 'seopress_dom_analysis_get_post_content', 'siteorigin_panels_seopress_compat', 15, 2 );
			add_filter( 'seopress_content_analysis_word_count_content', 'siteorigin_panels_seopress_compat', 15, 2 );
			add_filter( 'seopress_sitemaps_single_img', array( ImageSitemaps::class, 'xmlImages' ), 10, 2 );
		}
		if ( $providers['aioseo'] ) {
			add_filter( 'aioseo_sitemap_images', array( ImageSitemaps::class, 'classicImages' ), 10, 2 );
			add_filter( 'aioseo_sitemap_post', array( AioseoImages::class, 'observe' ), 0, 4 );
			add_filter( 'aioseo_sitemap_post', array( AioseoImages::class, 'confirm' ), PHP_INT_MAX, 4 );
			add_filter( 'aioseo_sitemap_posts', array( AioseoImages::class, 'complete' ), 2, 2 );
		}
	}

	/** Only the nested excerpt in the Open Graph pass should bypass the renderer. */
	public static function body( $enabled ) {
		return doing_action( 'wpseo_head' ) ? false : $enabled;
	}

	private static function readable( $post, bool $editor ): bool {
		if ( ! $post instanceof \WP_Post || $post->post_password !== '' || isset( self::$reading[ $post->ID ] ) ) {
			return false;
		}
		return is_post_publicly_viewable( $post ) || ( $editor && current_user_can( 'edit_post', $post->ID ) );
	}

	/** Preserve non-layout siblings without firing unrelated dynamic block callbacks. */
	private static function blocks( array $blocks, bool $static, array &$excluded, array $overrides = array() ): array {
		foreach ( $blocks as $index => $block ) {
			if ( ( $block['blockName'] ?? '' ) !== Editor::BLOCK ) {
				if ( ! empty( $block['innerBlocks'] ) ) {
					$blocks[ $index ]['innerBlocks'] = self::blocks( $block['innerBlocks'], $static, $excluded, $block['soOverrides'] ?? $overrides );
				} elseif ( $overrides ) {
					$blocks[ $index ] = IndexPatterns::bind( $block, $overrides );
				}
				continue;
			}
			$data = Layout::validate( Layout::decode( $block['attrs']['panelsData'] ?? null ), true );
			if ( $data ) {
				$key              = $block['attrs']['builder_id'] ?? wp_unique_id( 'seo-' );
				$value            = self::layout( $data, $key, $static, $excluded );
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

	private static function layout( array $data, $key, bool $static, array &$excluded ): string {
		if ( $static ) {
			return Portable::layout( $data );
		}
		$renderer = Plugin::renderer();
		$html     = $renderer->render( $renderer->canonicalize_layout_id( $key ), false, $data, $tree, true );
		return MediaReview::indexImages( $data, $html !== '' ? $html : Portable::layout( $data ), $excluded );
	}

	/** Limit public feeds to published content, even when an editor is logged in. */
	public static function published( \WP_Post $post, callable $reader ) {
		return self::read( $post, false, $reader );
	}

	/** Prepare a view of the saved source and isolate the reader from the main loop. */
	private static function read( $post, bool $editor, callable $reader ) {
		if ( ! self::readable( $post, $editor ) ) {
			return null;
		}
		$classic = Layout::validate( Layout::decode( Sources::classic( $post->ID ) ), true );
		$blocks  = $classic ? null : IndexPatterns::layouts( $post->post_content );
		if ( ! $classic && $blocks === null ) {
			return null;
		}
		if ( Audience::document( $post->ID ) ) {
			return '';
		}
		$bindings = array( 'post', 'SITEORIGIN_PANELS_PREVIEW_RENDER', 'siteorigin_widgets_inline_styles' );
		// A plugin using global $post holds a reference. Copy each value
		// separately so assigning the scan target cannot rewrite the snapshot.
		$state = array();
		foreach ( $bindings as $name ) {
			if ( array_key_exists( $name, $GLOBALS ) ) {
				$state[ $name ] = $GLOBALS[ $name ];
			}
		}
		$styles                     = Plugin::renderer()->inline_css;
		$styleQueue                 = wp_styles()->queue;
		$scriptQueue                = wp_scripts()->queue;
		self::$reading[ $post->ID ] = true;
		try {
			$GLOBALS['post']                             = $post;
			$GLOBALS['SITEORIGIN_PANELS_PREVIEW_RENDER'] = true;
			return $reader( $classic, $blocks );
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

	/** Live widget HTML is only used for a provider's explicit scan of a public page. */
	private static function document( $post, bool $static, array &$excluded = array() ) {
		return self::read(
			$post,
			$static,
			static function ( $classic, $blocks ) use ( $post, $static, &$excluded ) {
				if ( $classic ) {
					return self::layout( $classic, $post->ID, $static, $excluded );
				}
				return serialize_blocks( self::blocks( $blocks, $static, $excluded ) );
			}
		);
	}

	/** Providers send full posts, partial database rows and decimal IDs.
	 * Never let a missing or invalid selection resolve to the current loop. */
	public static function post( $context ) {
		$id = Layout::positiveInt( $context->ID ?? $context, true );
		if ( ! $id ) {
			return null;
		}
		return $context instanceof \WP_Post ? $context : get_post( $id );
	}

	public static function media( $content, $post, array &$excluded = array() ) {
		$excluded = array();
		return self::document( self::post( $post ), false, $excluded ) ?? $content;
	}

	/**
	 * Yoast reads images from raw HTML before it chooses a default photo.
	 * Use the saved public layout without running live widgets. Leave sibling
	 * block comments in place for Widgets Bundle's own pass at priority 20.
	 */
	public static function yoastContent( $content, $context = null ) {
		$post = self::post( $context->ID ?? $context );
		if ( ! is_string( $content ) || ! self::readable( $post, false ) || $post->post_content !== $content ) {
			return $content;
		}
		return self::document( $post, true ) ?? $content;
	}

	public static function analysis( $content, $context = null ) {
		// The older SEOPress hook supplied only content. Newer calls
		// include the post and should never fall back to another page.
		$post = self::post( $context->ID ?? $context ?? $_GET['post'] ?? $_GET['post_id'] ?? null );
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

	public static function images( $list, $id ) {
		return ImageSitemaps::yoast( $list, $id );
	}
}
