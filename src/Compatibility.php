<?php
namespace SiteOrigin\Panels;

/** Load optional integrations after their providers have published their APIs. */
class Compatibility {
	public static function single() {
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
		if ( is_admin() ) {
			add_action( 'siteorigin_widgets_initialize_widget_siteorigin-premium', array( LegacyPremium::class, 'attach' ) );
		}
	}

	public function init() {
		require_once __DIR__ . '/integrations.php';
		Seo::register();
		ThemeGalleries::register();
		ThemeVideo::register();
		Backgrounds::register();
		if ( is_admin() ) {
			AdminAssets::single();
			WidgetControls::register();
		}
		if ( defined( 'DITTY_VERSION' ) ) {
			new Ditty();
		}
		if ( class_exists( 'PUM_Site' ) ) {
			// Render after blocks (9) and before Popup Maker expands shortcodes (11).
			add_filter( 'pum_popup_content', 'siteorigin_popup_maker', 10, 2 );
		}
		if ( class_exists( 'WP_Widget_Options' ) ) {
			add_filter( 'siteorigin_panels_data', 'siteorigin_panels_widget_options_compat_panels_data', 8 );
		}
		if ( class_exists( 'GFCommon' ) ) {
			add_filter( 'siteorigin_panels_widget_instance', 'siteorigin_gravity_forms_override_disable_print_scripts', 10, 3 );
		}
		if ( defined( 'LSOW_VERSION' ) ) {
			add_action( 'update_option_lsow_settings', 'siteorigin_panels_lsow_settings_update', 10, 3 );
		}
		if ( function_exists( 'amp_bootstrap_plugin' ) ) {
			add_filter( 'siteorigin_panels_core_js_widgets', 'siteorigin_panels_add_amp_text' );
		}
		if ( class_exists( 'YIKES_Custom_Product_Tabs' ) ) {
			add_filter( 'yikes_woo_use_the_content_filter', '__return_false', 11 );
		}
		if ( class_exists( 'Jetpack' ) ) {
			add_action( 'jetpack_copy_post', 'siteorigin_panels_jetpack_copy_post', 10, 2 );
		}
		if ( Unwind::theme( true ) ) {
			add_filter( 'content_pagination', array( Unwind::class, 'pages' ), 21, 2 );
			add_filter( 'the_content', array( Unwind::class, 'restore' ), -1 );
		}
		if ( get_template() === 'vantage' ) {
			add_filter( 'siteorigin_panels_row_style_attributes', 'siteorigin_panels_vantage_row_style_attributes', 10, 2 );
			if ( ! is_admin() ) {
				add_filter( 'siteorigin_panels_data', 'siteorigin_panels_vantage_full_width_stretch', 9, 2 );
			}
		}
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

	/** Bundle 1.x migrates the date setting before adding its section defaults.
	 * Give the provider a complete input without changing the saved widget. */
	public static function recentSettings( \WP_Widget $widget, $values ) {
		if ( $values && is_array( $values ) && get_class( $widget ) === 'SiteOrigin_Widget_Recent_Posts_Widget' &&
			defined( 'SOW_BUNDLE_VERSION' ) && version_compare( SOW_BUNDLE_VERSION, '2.0.0-dev', '<' ) ) {
			$values += array( 'recent_settings' => array() );
		}
		return $values;
	}

	/** Only the Gravity Forms widget should suppress the older embedded script printer. */
	public static function display( \WP_Widget $widget, array $args, array $values ) {
		if ( $widget instanceof \WP_Widget_Block ) {
			// Unreadable JSON becomes null. Skip that block before providers run
			// and check again after core's style handlers. WordPress 6.0 can
			// discard the first result and pass null to alignment support.
			$guard = static function ( $html, $block ) {
				return $html === null && ! empty( $block['blockName'] ) && ! is_array( $block['attrs'] ?? null ) ? '' : $html;
			};
			add_filter( 'pre_render_block', $guard, 0, 2 );
			add_filter( 'pre_render_block', $guard, PHP_INT_MAX, 2 );
			// Nested Block widgets can already be inside this filter. Only
			// the outermost caller that attached it may detach it.
			$fallback = array( PortableBlocks::class, 'missing' );
			$bundle   = is_string( $values['content'] ?? null ) && strpos( $values['content'], 'wp:sowb/' ) !== false &&
				has_filter( 'render_block', $fallback ) === false;
			if ( $bundle ) {
				add_filter( 'render_block', $fallback, 0, 2 );
			}
			try {
				$widget->widget( $args, $values );
			} finally {
				if ( $bundle ) {
					remove_filter( 'render_block', $fallback, 0 );
				}
				remove_filter( 'pre_render_block', $guard, PHP_INT_MAX );
				remove_filter( 'pre_render_block', $guard, 0 );
			}
			return;
		}
		if ( $widget->id_base !== 'gform_widget' || empty( $values['disable_scripts'] ) ) {
			$widget->widget( $args, self::recentSettings( $widget, $values ) );
			return;
		}
		$disable = static function () {
			return true;
		};
		add_filter( 'gform_disable_print_form_scripts', $disable );
		try {
			$widget->widget( $args, $values );
		} finally {
			remove_filter( 'gform_disable_print_form_scripts', $disable );
		}
	}

	/** REST validation runs the widget update filters but never commits a page. */
	public static function validation( callable $work ) {
		return self::without( 'widget_update_callback', 'rocket_widget_update_callback', $work );
	}

	public static function optionFields(): bool {
		return class_exists( 'WP_Widget_Options' ) && ( $GLOBALS['widget_options']['siteorigin'] ?? '' ) === 'activate';
	}

	/** Widget Options expects a temporary ID. Other extensions need the normal WordPress ID. */
	public static function extendForm( $widget, $status, &$values ) {
		$provider = 'widgetopts_in_widget_form';
		$active   = has_action( 'in_widget_form', $provider ) !== false;
		self::without(
			'in_widget_form',
			$provider,
			static function () use ( $widget, $status, &$values ) {
				do_action_ref_array( 'in_widget_form', array( &$widget, &$status, &$values ) );
			}
		);
		if ( $active && self::optionFields() && function_exists( $provider ) ) {
			Widgets::isolated(
				$widget,
				static function () use ( $widget, $status, $values ) {
					$widget->id = 'temp';
					widgetopts_in_widget_form( $widget, $status, $values );
				}
			);
		}
	}

	private static function without( string $tag, string $callback, callable $work ) {
		$priority = has_filter( $tag, $callback );
		if ( $priority === false ) {
			return $work();
		}
		// Keep the original callback order and accepted argument counts intact.
		$original                     = $GLOBALS['wp_filter'][ $tag ];
		$GLOBALS['wp_filter'][ $tag ] = clone $original;
		remove_filter( $tag, $callback, $priority );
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
