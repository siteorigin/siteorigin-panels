<?php
namespace SiteOrigin\Panels;

/**
 * Match header selectors to the later HTML without rendering a widget in the
 * header. Each application of the_content gets a fresh set of identifiers.
 * A plugin can inspect content before the theme prints that same document.
 */
final class BlockStyles {
	private static $context;
	private static $stack = array();
	private static $sites = array();
	private $used         = array();

	public static function register() {
		add_filter( 'the_content', array( self::class, 'open' ), 8 );
		add_filter( 'the_content', array( self::class, 'close' ), 10 );
		add_action( 'switch_blog', array( self::class, 'switchSite' ), 10, 3 );
	}

	public static function switchSite( $next, $previous, $context ) {
		if ( (int) $next === (int) $previous ) {
			return;
		}
		if ( $context === 'restore' && self::$sites ) {
			list( self::$context, self::$stack ) = array_pop( self::$sites );
		} else {
			if ( $context === 'switch' ) {
				self::$sites[] = array( self::$context, self::$stack );
			}
			self::$context = null;
			self::$stack   = array();
		}
	}

	public static function open( $content ) {
		self::$stack[] = self::$context;
		self::$context = new self();
		return $content;
	}

	public static function close( $content ) {
		self::$context = array_pop( self::$stack );
		return $content;
	}

	/** Classic and direct renders also need an independent set of nested IDs. */
	public static function beginLayout( $id ): bool {
		if ( self::$context ) {
			return false;
		}
		self::open( null );
		self::$context->used[ $id ] = 1;
		return true;
	}

	public static function forWidget( string $key ) {
		return self::forRender( array( 'builder_id' => 'w' . $key ), array(), null );
	}

	public static function forRender( array $attributes, array $data, $block ) {
		if ( ! self::$context ) {
			self::$context = new self();
		}
		$post = $block->context['postId'] ?? get_the_ID();
		return self::$context->nextId( $attributes, $data, (int) $post );
	}

	private function nextId( array $attributes, array $data, int $post ) {
		$key = $attributes['builder_id'] ?? null;
		if ( $key === null || $key === '' ) {
			$key = 'gb' . $post . '-' . substr( hash( 'sha256', (string) wp_json_encode( $data, 0, 256 ) ), 0, 20 );
		}
		$id = Renderer::single()->canonicalize_layout_id( $key );
		if ( ! isset( $this->used[ $id ] ) ) {
			$this->used[ $id ] = 1;
			return $id;
		}
		// A Gutenberg duplicate keeps its original attributes. Change only the
		// render ID so the second block's CSS cannot overwrite the first.
		do {
			$suffix = '-so-' . ++$this->used[ $id ];
			$copy   = substr( (string) $id, 0, 200 - strlen( $suffix ) ) . $suffix;
		} while ( isset( $this->used[ $copy ] ) );
		$this->used[ $copy ] = 1;
		return $copy;
	}

	public static function preload( \WP_Post $post, bool $assetsOnly = false ) {
		if ( is_admin() || ! Sources::hasLayout( $post->post_content ) || Shop::skipsDescription( (int) $post->ID ) || ! DocumentAccess::visible( $post ) ) {
			return;
		}
		$renderer = Plugin::renderer();
		$renderer->enqueueAssets();
		if ( $assetsOnly || in_array( siteorigin_panels_setting( 'output-css-header' ), array( 'never', 'footer' ), true ) ) {
			return;
		}
		$document = new self();
		$document->collect( parse_blocks( $post->post_content ), (int) $post->ID, $renderer );
	}

	private function collect( array $blocks, int $post, Renderer $renderer ) {
		foreach ( $blocks as $block ) {
			// Only visible Layouts consume render IDs in the body. Count the
			// same occurrences here so duplicate IDs retain the correct styles.
			if ( '' === Audience::beforeBlock( null, $block ) ) {
				continue;
			}
			if ( ( $block['blockName'] ?? '' ) !== Editor::BLOCK ) {
				if ( ! empty( $block['innerBlocks'] ) ) {
					$this->collect( $block['innerBlocks'], $post, $renderer );
				}
				continue;
			}
			$attributes = $block['attrs'] ?? array();
			$doc        = Layout::forDisplay( $attributes['panelsData'] ?? null );
			if ( ! $doc || ! $doc['grids'] ) {
				continue;
			}
			$id = $this->nextId( $attributes, $doc, $post );
			$renderer->queueStyles( $id, $doc );
		}
	}
}
