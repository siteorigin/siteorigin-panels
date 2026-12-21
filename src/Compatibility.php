<?php
namespace SiteOrigin\Panels;

/** Load optional integrations after their providers have published their APIs. */
final class Compatibility {
	public static function single(): self {
		static $instance;
		if ( ! $instance ) {
			$instance = new self();
		}
		return $instance;
	}

	public function __construct() {
		add_action( 'init', array( $this, 'init' ), 100 );
		add_action( 'admin_init', array( $this, 'admin_init' ) );
		add_action( 'widgets_init', array( $this, 'widgets_init' ), 1 );
	}

	public function init() {
		Seo::register();
		Backgrounds::register();
		if ( function_exists( 'rocket_widget_update_callback' ) ) {
			require_once __DIR__ . '/rocket.php';
			siteorigin_panels_wp_rocket_skip_preview_purge();
		}
		if ( AdvancedFields::available() ) {
			AdvancedFields::single();
		}
		if ( class_exists( 'Polylang' ) ) {
			Translations::single();
		}
		if ( defined( 'EM_VERSION' ) && function_exists( 'em_content' ) && apply_filters( 'siteorigin_panels_compat_events_manager', true ) ) {
			Events::single();
		}
		if ( class_exists( 'WP_Event_Manager' ) ) {
			add_filter( 'display_event_description', array( Plugin::single(), 'generate_post_content' ), 11 );
			add_filter( 'wpem_display_event_description', array( Plugin::single(), 'generate_post_content' ), 11 );
		}
	}

	public function admin_init() {
		if ( in_array( true, self::seo(), true ) ) {
			add_action( 'siteorigin_panel_enqueue_admin_styles', 'siteorigin_enqueue_seo_compat', 100 );
		}
	}

	public static function seo(): array {
		return array(
			'yoast'    => defined( 'WPSEO_FILE' ),
			'rankMath' => defined( 'RANK_MATH_VERSION' ),
			'aioseo'   => function_exists( 'aioseo' ),
			'seopress' => defined( 'SEOPRESS_VERSION' ),
		);
	}

	public static function analysis() {
		wp_enqueue_script( 'so-panels-seo-compat' );
	}

	/** REST validation runs the widget update filters but never commits a page. */
	public static function validation( callable $work ) {
		$tag      = 'widget_update_callback';
		$purge    = 'rocket_widget_update_callback';
		$priority = has_filter( $tag, $purge );
		if ( $priority === false ) {
			return $work();
		}
		// Keep the original callback order and accepted argument counts intact.
		$original                     = $GLOBALS['wp_filter'][ $tag ];
		$GLOBALS['wp_filter'][ $tag ] = clone $original;
		remove_filter( $tag, $purge, $priority );
		try {
			return $work();
		} finally {
			$GLOBALS['wp_filter'][ $tag ] = $original;
		}
	}

	public function widgets_init() {
		if ( function_exists( 'aioseo' ) ) {
			require_once __DIR__ . '/seo-compat.php';
			add_filter( 'sidebars_widgets', 'siteorigin_panels_load_aioseo_widgets' );
		}
	}
}
