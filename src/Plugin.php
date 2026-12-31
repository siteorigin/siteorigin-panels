<?php
namespace SiteOrigin\Panels;

class Plugin {
	use Lifecycle;

	public $container  = array();
	private $inContent = array();

	/** Support themes that instantiate built-in widgets before widgets_init. */
	public static function autoloader( $class ) {
		if ( ! is_string( $class ) ) {
			return;
		}
		if ( strpos( $class, 'SiteOrigin\\Panels\\' ) === 0 ) {
			$name = substr( $class, strlen( 'SiteOrigin\\Panels\\' ) );
			if ( preg_match( '/^[a-zA-Z][a-zA-Z0-9]*\z/', $name ) && is_file( __DIR__ . '/' . $name . '.php' ) ) {
				require_once __DIR__ . '/' . $name . '.php';
			}
		} elseif ( in_array( $class, array( 'SiteOrigin_Panels_Widgets_PostContent', 'SiteOrigin_Panels_Widgets_PostLoop', 'SiteOrigin_Panels_Widgets_Layout' ), true ) && class_exists( 'WP_Widget' ) ) {
			require_once __DIR__ . '/builtins.php';
		} elseif ( $class === 'SiteOrigin_Panels_Widgets_PostLoop_Helper' && class_exists( 'SiteOrigin_Widget' ) ) {
			require_once __DIR__ . '/loop-helper.php';
		}
	}

	public static function single() {
		static $plugin;
		if ( ! isset( $plugin ) ) {
			$plugin = new self();
		}
		return $plugin;
	}

	public function __construct() {
		$this->lifecycle();
		Styles::single();
		StyleFields::single();
		Library::single();
		Shop::single();
		Compatibility::single();
		add_action( 'init', array( $this, 'init_compat' ), 100 );
		Editor::register();
		Home::single();
		Tools::register();
		WidgetShortcode::init();
		Blocks::single();
		Admin::single();
		if ( ! is_admin() && ! empty( $_GET['siteorigin_panels_live_editor'] ) ) {
			LiveEditor::single();
		}
		Sidebars::single();
		Abilities::single();
		Layouts::single();
		add_action( 'widgets_init', array( $this, 'widgets_init' ) );
		add_action( 'after_setup_theme', array( Settings::single(), 'clear_cache' ), 100 );
		add_action( 'wp_enqueue_scripts', array( $this, 'generate_post_css' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'register_general_scripts' ) );
		add_action( 'admin_bar_menu', array( $this, 'admin_bar_menu' ), 100 );
		add_action( 'wp_enqueue_scripts', array( $this, 'live_edit_link_style' ), 30 );
		add_action( 'admin_enqueue_scripts', array( $this, 'register_general_scripts' ) );
		// Bind once, before theme support or multisite settings choose the rendering mode.
		$output = Renderer::single();
		add_action( 'wp_head', array( $output, 'print_inline_css' ), 99 );
		add_action( 'switch_blog', array( $output, 'switchSite' ), 10, 3 );
		add_action( 'wp_footer', array( $output, 'print_inline_css' ), 19 );
		add_action( 'before_delete_post', array( DocumentAccess::class, 'deleting' ), 10, 2 );
		add_filter( 'the_content', array( DocumentAccess::class, 'beforeBlocks' ), 0 );
		// Replace the stored copy before core expands shortcodes at 11. Themes
		// also append to the rendered layout at the default priority.
		add_filter( 'the_content', array( $this, 'generate_post_content' ) );
		add_filter( 'get_the_excerpt', array( DocumentAccess::class, 'beforeExcerpt' ), 8, 2 );
		add_filter( 'get_the_excerpt', array( $this, 'generate_post_excerpt' ), 9, 2 );
		add_filter( 'get_the_excerpt', array( DocumentAccess::class, 'fallbackExcerpt' ), 9, 2 );
		add_filter( 'get_the_excerpt', array( DocumentAccess::class, 'afterExcerpt' ), 11, 2 );
		add_filter( 'content_pagination', array( DocumentAccess::class, 'excerptPages' ), 10, 2 );
		add_filter( 'shortcode_atts_toggle_visibility', array( VisibilityShortcodes::class, 'legacyAttributes' ), 8, 3 );
		add_filter( 'body_class', array( $this, 'body_class' ) );
		add_filter( 'siteorigin_panels_data', array( $this, 'process_panels_data' ), 5 );
		add_filter( 'siteorigin_panels_widget_class', array( $this, 'fix_namespace_escaping' ), 5 );
		add_filter( 'map_meta_cap', array( $this, 'restrict_panels_data_meta_caps' ), 10, 4 );
	}

	public function init_compat() {
		if ( defined( 'PAGELAYER_VERSION' ) ) {
			PageLayer::single();
		}
	}

	public function fix_namespace_escaping( $class ) {
		return Layout::widgetClass( $class );
	}

	public function restrict_panels_data_meta_caps( $caps, $cap, $user_id, $args ) {
		return Admin::protect( $caps, $cap, $user_id, $args );
	}

	public function admin_bar_menu( $admin_bar ) {
		Tools::toolbar( $admin_bar );
		return $admin_bar;
	}

	public function live_edit_link_style() {
		if ( is_admin_bar_showing() && Tools::livePost() ) {
			wp_add_inline_style( 'admin-bar', '#wpadminbar .live-edit-page>.ab-item:before{content:"\f177";top:2px}' );
		}
	}

	public static function renderer() {
		$mode = siteorigin_panels_setting( 'legacy-layout' );
		return $mode === 'always' || ( $mode !== 'never' && self::is_legacy_browser() )
			? LegacyRenderer::single() : Renderer::single();
	}

	public function register_general_scripts() {
		if ( ! wp_script_is( 'fitvids', 'registered' ) ) {
			wp_register_script( 'fitvids', siteorigin_panels_url( 'assets/fitvids.js' ), array( 'jquery' ), Editor::version( 'fitvids.js' ) );
		}
	}

	public static function is_legacy_browser() {
		$ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
		if ( ! is_string( $ua ) || $ua === '' ) {
			return false;
		}
		$bounds = array(
			'trident' => 7,
			'chrome'  => 25,
			'firefox' => 21,
		);
		if ( stripos( $ua, 'Safari/' ) !== false ) {
			$bounds['version'] = 6;
		}
		preg_match_all( '~\b(trident|chrome|firefox|version)/([0-9]+)~i', $ua, $tokens, PREG_SET_ORDER );
		foreach ( $tokens as $token ) {
			$engine = strtolower( $token[1] );
			if ( isset( $bounds[ $engine ] ) && (int) $token[2] <= $bounds[ $engine ] ) {
				return true;
			}
		}
		return false;
	}

	public static function is_home() {
		$id = get_the_ID();
		return (bool) apply_filters(
			'siteorigin_panels_is_home',
			is_front_page() && is_page() &&
			get_option( 'show_on_front' ) === 'page' && (int) get_option( 'page_on_front' ) === $id &&
			( PostPreview::layout( $id ) || Sources::hasLayout( $id ) )
		);
	}

	public static function is_panel( $can_edit = false ) {
		$id = get_the_ID();
		return $id && ( ! $can_edit || current_user_can( 'edit_post', $id ) ) && ( PostPreview::layout( $id ) || Sources::hasLayout( $id ) );
	}

	public static function is_live_editor() {
		return ! empty( $_GET['siteorigin_panels_live_editor'] ) && current_user_can( 'edit_post', get_the_ID() );
	}

	public static function preview_url() {
		return LiveEditor::url( get_post() );
	}

	public static function container_settings() {
		$selector = apply_filters( 'siteorigin_panels_theme_container_selector', '' );
		$width    = apply_filters( 'siteorigin_panels_theme_container_width', '' );
		return (array) apply_filters(
			'siteorigin_panels_container_settings',
			array(
				'selector'     => $selector,
				'width'        => $width,
				'full_width'   => false,
				'css_override' => ! empty( $selector ) && ! empty( $width ),
				'container'    => apply_filters( 'siteorigin_panels_full_width_container', siteorigin_panels_setting( 'full-width-container' ) ),
			)
		);
	}

	public function get_home_page_data() {
		$id   = get_option( 'page_on_front' ) ?: get_option( 'siteorigin_panels_home_page_id' );
		$data = $id ? Layout::decode( Sources::classic( $id ) ) : false;
		if ( ! $data && siteorigin_panels_setting( 'home-page-default' ) ) {
			$available = Library::catalog( siteorigin_panels_setting( 'home-page-default' ), (int) $id );
			$data      = $available[ siteorigin_panels_setting( 'home-page-default' ) ] ?? array();
		}
		return $data ?: array();
	}

	public function generate_post_excerpt( $text ) {
		$post = func_get_args()[1] ?? null;
		return Excerpts::forPost( $text, get_post( $post ) );
	}

	public function generate_post_content( $content ) {
		$post = $GLOBALS['post'] ?? null;
		if ( ! doing_filter( 'the_content' ) ) {
			$content = DocumentAccess::beforeBlocks( $content );
		}
		if ( ! $post instanceof \WP_Post || post_password_required( $post ) || doing_filter( 'get_the_excerpt' ) ||
			( defined( 'REST_REQUEST' ) && REST_REQUEST && ( $_GET['context'] ?? '' ) === 'edit' ) ) {
			return $content;
		}
		// Blog widgets and loops can call the_content for a different post.
		// Block cycles through any ancestor while allowing sibling renders.
		$key = get_current_blog_id() . ':' . $post->ID;
		if ( isset( $this->inContent[ $key ] ) || count( $this->inContent ) >= Layout::MAX_DEPTH ) {
			return $content;
		}
		$this->inContent[ $key ] = true;
		try {
			if ( ! apply_filters( 'siteorigin_panels_filter_content_enabled', true, $post ) ) {
				return $content;
			}
			$source = PostPreview::layout( $post->ID );
			if ( ! $source ) {
				return $content;
			}
			if ( ! DocumentAccess::visible( $post ) ) {
				return '';
			}
			$html = self::renderer()->render( $post->ID, true, $source );
			if ( $html === '' && Audience::contains( $source ) ) {
				return '';
			}
			return $html !== '' ? Excerpts::more( $html, $post ) : $content;
		} finally {
			$GLOBALS['post'] = $post;
			unset( $this->inContent[ $key ] );
		}
	}

	public function generate_post_css() {
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post || Shop::skipsDescription( (int) $post->ID ) || ! DocumentAccess::visible( $post ) ) {
			return;
		}
		$layout = PostPreview::layout( $post->ID );
		if ( ! $layout ) {
			// Register the stylesheet before core prints styles. Explicit header
			// output uses the independently removable wp_head callback exactly once.
			$header = doing_action( 'wp_enqueue_scripts' ) && siteorigin_panels_setting( 'output-css-header' ) === 'header';
			BlockStyles::preload( $post, $header );
			return;
		}
		$renderer = self::renderer();
		$renderer->enqueueAssets();
		if ( $layout && ! in_array( siteorigin_panels_setting( 'output-css-header' ), array( 'never', 'footer' ), true ) ) {
			$renderer->queueStyles( $post->ID, $layout );
		}
	}

	public function get_post_id() {
		return Shop::archiveId() ?: PostPreview::postId( get_the_ID() ?: get_queried_object_id() );
	}

	public function body_class( $classes ) {
		$this->container = self::container_settings();
		if ( ! empty( $this->container['css_override'] ) ) {
			$classes[] = 'siteorigin-panels-css-container';
		}
		$layout = self::is_panel();
		if ( $layout ) {
			$classes[] = 'siteorigin-panels';
		}
		if ( $layout || self::hasSidebarLayout() ) {
			if ( ! in_array( 'siteorigin-panels-before-js', $classes, true ) ) {
				$classes[] = 'siteorigin-panels-before-js';
			}
			add_action( 'wp_footer', array( $this, 'strip_before_js_without_front_styles' ), 99 );
		}
		if ( self::is_home() ) {
			$classes[] = 'siteorigin-panels-home';
		}
		return $classes;
	}

	/**
	 * The body opens before widget rendering. Inspect only active positions
	 * and defer reading block contents until one of those positions needs it.
	 */
	private static function hasSidebarLayout(): bool {
		$blocks = null;
		foreach ( (array) wp_get_sidebars_widgets() as $area => $slots ) {
			if ( ! is_array( $slots ) || 'wp_inactive_widgets' === $area || 0 === strpos( (string) $area, 'orphaned_widgets' ) ) {
				continue;
			}
			foreach ( $slots as $slot ) {
				if ( ! is_string( $slot ) ) {
					continue;
				}
				$widget = wp_parse_widget_id( $slot );
				if ( 'siteorigin-panels-builder' === $widget['id_base'] ) {
					return true;
				}
				if ( 'block' !== $widget['id_base'] || ! isset( $widget['number'] ) ) {
					continue;
				}
				if ( null === $blocks ) {
					$blocks = (array) get_option( 'widget_block', array() );
				}
				$value = $blocks[ $widget['number'] ]['content'] ?? null;
				if ( is_string( $value ) && self::hasLayoutControl( $value ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** A Group can hold a Layout or WordPress's Legacy Widget wrapper. */
	private static function hasLayoutControl( string $value ): bool {
		if ( ! Sources::hasLayout( $value ) && false === strpos( $value, 'legacy-widget' ) ) {
			return false;
		}
		$pending = parse_blocks( $value );
		while ( $pending ) {
			$item = array_pop( $pending );
			if ( ! is_array( $item ) ) {
				continue;
			}
			$type = $item['blockName'] ?? '';
			if ( Editor::BLOCK === $type ) {
				return true;
			}
			if ( 'core/legacy-widget' === $type ) {
				$props = $item['attrs'] ?? array();
				$id    = $props['id'] ?? '';
				if ( 'siteorigin-panels-builder' === ( $props['idBase'] ?? '' ) ||
					( is_string( $id ) && 'siteorigin-panels-builder' === wp_parse_widget_id( $id )['id_base'] ) ) {
					return true;
				}
			}
			foreach ( (array) ( $item['innerBlocks'] ?? array() ) as $nested ) {
				$pending[] = $nested;
			}
		}
		return false;
	}

	/** Let WordPress attach inline script attributes supplied by the host. */
	public function strip_before_js() {
		wp_print_inline_script_tag( 'document.body.classList.remove("siteorigin-panels-before-js");' );
	}

	public function strip_before_js_without_front_styles() {
		foreach ( array( 'siteorigin-panels-front', 'siteorigin-panels-front-styles' ) as $handle ) {
			if ( wp_script_is( $handle, 'enqueued' ) || wp_script_is( $handle, 'done' ) ) {
				return;
			}
		}
		$this->strip_before_js();
	}

	public function widgets_init() {
		require_once __DIR__ . '/builtins.php';
		if ( class_exists( 'SiteOrigin_Widget' ) && ! class_exists( 'SiteOrigin_Panels_Widgets_PostLoop_Helper', false ) ) {
			require_once __DIR__ . '/loop-helper.php';
		}
		if ( ! shortcode_exists( 'self_video' ) ) {
			add_shortcode( 'self_video', 'siteorigin_panels_video_shortcode' );
		}
		if ( siteorigin_panels_setting( 'bundled-widgets' ) ) {
			origin_widgets_init();
			siteorigin_panels_widgets_init();
		}
		foreach ( array( 'Layout', 'PostContent', 'PostLoop' ) as $widget ) {
			register_widget( 'SiteOrigin_Panels_Widgets_' . $widget );
		}
	}

	public function process_panels_data( $panels_data ) {
		if ( ! is_array( $panels_data ) || ! is_array( $panels_data['widgets'] ?? null ) ) {
			return $panels_data;
		}
		$counter = array();
		foreach ( $panels_data['widgets'] as $index => $widget ) {
			if ( ! is_array( $widget ) ) {
				continue;
			}
			$meta = Layout::info( $widget );
			if ( ! is_scalar( $meta['grid'] ?? null ) || ! is_scalar( $meta['cell'] ?? null ) ) {
				continue;
			}
			$key                = $meta['grid'] . ':' . $meta['cell'];
			$meta['cell_index'] = $counter[ $key ] ?? 0;
			$counter[ $key ]    = $meta['cell_index'] + 1;
			if ( ! isset( $widget['panels_info'] ) ) {
				unset( $panels_data['widgets'][ $index ]['info'] );
			}
			$panels_data['widgets'][ $index ]['panels_info'] = $meta;
		}
		return $panels_data;
	}

	public static function front_css_url() {
		return self::renderer()->front_css_url();
	}

	public static function get_widget_instance( $class_or_hash ) {
		return Widgets::registered( $class_or_hash );
	}

	public static function display_premium_teaser() {
		return ! defined( 'SITEORIGIN_PREMIUM_VERSION' ) && siteorigin_panels_setting( 'display-teaser' ) &&
			(bool) apply_filters( 'siteorigin_premium_upgrade_teaser', true );
	}

	public static function premium_url( $featured_addon = false ) {
		$params = array( 'featured_plugin' => 'siteorigin-panels' );
		$ref    = apply_filters( 'siteorigin_premium_affiliate_id', '' );
		foreach ( array(
			'featured_addon' => $featured_addon,
			'ref'            => $ref,
		) as $key => $value ) {
			if ( is_scalar( $value ) && (string) $value !== '' ) {
				$params[ $key ] = rawurlencode( (string) $value );
			}
		}
		return add_query_arg( $params, 'https://siteorigin.com/downloads/premium/' );
	}
}
