<?php
namespace SiteOrigin\Panels;

/** Support theme previews opened by existing extensions. Never persist the posted document. */
class LiveEditor {
	const ISOLATION_ARG    = 'siteorigin_panels_live_editor_isolated';
	const ISOLATION_POLICY = 'isolate-and-credentialless';
	private $id            = 0;
	private $layout;

	public static function single() {
		static $editor;
		if ( ! $editor ) {
			$editor = new self();
		}
		return $editor;
	}

	public function __construct() {
		add_action( 'template_redirect', array( $this, 'xss_headers' ), 0 );
	}

	/** Identify the post's own content block without rendering the surrounding theme. */
	public static function postLayout( int $id ): string {
		if ( ! $id || ! function_exists( 'wp_is_block_theme' ) || ! wp_is_block_theme() || ! function_exists( 'resolve_block_template' ) ) {
			return '';
		}
		$post = get_post( $id );
		if ( ! $post || ! is_post_type_viewable( $post->post_type ) ) {
			return '';
		}

		$page  = 'page' === $post->post_type;
		$slugs = array();
		if ( $page && 'page' === get_option( 'show_on_front' ) && $id === (int) get_option( 'page_on_front' ) ) {
			$slugs[] = 'front-page';
		}
		$custom = get_page_template_slug( $post );
		if ( $custom && ! validate_file( $custom ) ) {
			$slugs[] = $custom;
		}
		$base = $page ? 'page' : 'single-' . $post->post_type;
		if ( $post->post_name ) {
			$slugs[] = $base . '-' . $post->post_name;
		}
		$slugs[]  = $page ? 'page-' . $id : $base;
		$slugs[]  = $page ? 'page' : 'single';
		$slugs[]  = 'singular';
		$slugs[]  = 'index';
		$template = resolve_block_template( $page ? 'page' : 'single', array_unique( $slugs ), '' );
		if ( empty( $template->content ) ) {
			return '';
		}
		$blocks = parse_blocks( $template->content );
		if ( function_exists( 'resolve_pattern_blocks' ) ) {
			$blocks = resolve_pattern_blocks( $blocks );
		}
		while ( $blocks ) {
			$block = array_pop( $blocks );
			$name  = $block['blockName'] ?? '';
			if ( 'core/post-content' === $name ) {
				$layout = $block['attrs']['layout'] ?? array();
				// Only reproduce the global constraint. Flow layouts and custom
				// widths must not be clamped to the theme's default column.
				if ( 'constrained' === ( $layout['type'] ?? '' ) && empty( $layout['contentSize'] ) ) {
					return 'full' === ( $block['attrs']['align'] ?? '' ) ? 'padded' : 'constrained';
				}
				return '';
			}
			if ( ! in_array( $name, array( 'core/query', 'core/post-template' ), true ) && ! empty( $block['innerBlocks'] ) ) {
				array_push( $blocks, ...$block['innerBlocks'] );
			}
		}
		return '';
	}

	public static function url( $post ): string {
		$preview = $post instanceof \WP_Post && is_post_type_viewable( $post->post_type ) && current_user_can( 'edit_post', $post->ID )
			? get_preview_post_link( $post ) : '';
		$base    = $preview ?: admin_url( 'admin-ajax.php?action=so_panels_live_editor_preview' );
		return add_query_arg(
			array(
				'siteorigin_panels_live_editor' => '1',
				'_panelsnonce'                  => wp_create_nonce( 'live-editor-preview' ),
			),
			$base
		);
	}

	public static function maybe_send_isolation_header() {
		if ( ! headers_sent() && ! empty( $_GET[ self::ISOLATION_ARG ] ) ) {
			header( 'Document-Isolation-Policy: ' . self::ISOLATION_POLICY );
		}
	}

	public function xss_headers() {
		$id    = (int) get_queried_object_id();
		$nonce = $_GET['_panelsnonce'] ?? '';
		if ( ! $id || ! is_singular() || ! is_string( $nonce ) || ! wp_verify_nonce( $nonce, 'live-editor-preview' ) || ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'Open the preview again from the editor.', 'siteorigin-panels' ), '', array( 'response' => 403 ) );
		}
		nocache_headers();
		self::maybe_send_isolation_header();
		add_filter( 'show_admin_bar', '__return_false' );
		add_action( 'wp_enqueue_scripts', array( $this, 'frontend_scripts' ) );
		if ( ! isset( $_POST['live_editor_panels_data'] ) ) {
			return;
		}
		$target = $_POST['live_editor_post_ID'] ?? '';
		$body   = $_POST['live_editor_panels_data'];
		if ( ! is_string( $body ) || ! is_string( $target ) || (string) $id !== $target ) {
			wp_die( esc_html__( 'The preview and the requested page do not match.', 'siteorigin-panels' ), '', array( 'response' => 400 ) );
		}
		$doc = Layout::validate( Layout::decode( wp_unslash( $body ) ), true );
		if ( ! $doc || Sources::secondary( $id ) ) {
			wp_die( esc_html__( 'Open the current layout in its editor to preview it.', 'siteorigin-panels' ), '', array( 'response' => 400 ) );
		}
		$this->id                                    = $id;
		$this->layout                                = Widgets::clean( $doc );
		$GLOBALS['SITEORIGIN_PANELS_PREVIEW_RENDER'] = true;
		add_filter( 'get_post_metadata', array( $this, 'post_metadata' ), 10, 3 );
	}

	public function post_metadata( $value, $post_id, $meta_key ) {
		return $this->layout && $meta_key === 'panels_data' && $this->id === (int) $post_id ? array( $this->layout ) : $value;
	}

	public function frontend_scripts() {
		Plugin::renderer()->enqueueAssets();
		// This frame can acquire stretched rows or moving backgrounds after load.
		wp_enqueue_script( 'siteorigin-panels-front' );
	}
}
