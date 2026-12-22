<?php
namespace SiteOrigin\Panels;

/** Keep the existing option names, including read-through for pre-2.0 sites. */
class Settings {
	const OPTION     = 'siteorigin_panels_settings';
	const BUNDLED    = 'siteorigin_panels_is_using_bundled';
	const TITLE_HTML = '<h3 class="widget-title">{{title}}</h3>';
	private $values;
	public $fields         = array();
	public $settings_saved = false;

	public function __construct() {
		// Both companion plugins look for shared upgrade history at priority -100.
		add_action( 'plugins_loaded', array( self::class, 'prime' ), -101 );
		add_filter( 'siteorigin_panels_settings_defaults', array( $this, 'settings_defaults' ) );
		add_filter( 'siteorigin_panels_default_add_widget_class', array( $this, 'add_widget_class' ) );
		add_filter( 'siteorigin_panels_settings_fields', array( $this, 'settings_fields' ) );
		add_action( 'admin_menu', array( $this, 'add_settings_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'admin_scripts' ) );
		foreach ( array( self::OPTION, self::BUNDLED, 'siteorigin_panels_display', 'siteorigin_panels_post_types', 'siteorigin_panels_initial_version' ) as $key ) {
			foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $hook ) {
				add_action( $hook . $key, array( $this, 'clear_cache' ) );
			}
		}
		add_action( 'switch_blog', array( $this, 'clear_cache' ) );
		add_action( 'registered_post_type', array( $this, 'clear_cache' ) );
		add_action( 'unregistered_post_type', array( $this, 'clear_cache' ) );
	}

	public static function single() {
		static $instance;
		if ( ! isset( $instance ) ) {
			$instance = new self();
		}
		return $instance;
	}

	public static function defaults(): array {
		return array(
			'post-types'                         => array( 'page', 'post' ),
			'use-classic'                        => true,
			'load-on-attach'                     => false,
			'layout-block-default-mode'          => 'preview',
			'layout-block-quick-add'             => true,
			'live-editor-quick-link'             => true,
			'live-editor-quick-link-close-after' => true,
			'admin-post-state'                   => true,
			'admin-widget-count'                 => false,
			'instant-open-widgets'               => true,
			'copy-content'                       => true,
			'copy-styles'                        => false,
			'home-page'                          => false,
			'home-page-default'                  => false,
			'home-template'                      => 'home-panels.php',
			'title-html'                         => self::TITLE_HTML,
			'add-widget-class'                   => true,
			'bundled-widgets'                    => false,
			'recommended-widgets'                => true,
			'responsive'                         => true,
			'legacy-layout'                      => 'auto',
			'tablet-layout'                      => false,
			'tablet-width'                       => 1024,
			'mobile-width'                       => 780,
			'margin-bottom'                      => 30,
			'margin-bottom-last-row'             => false,
			'margin-sides'                       => 30,
			'mobile-cell-margin'                 => 30,
			'widget-mobile-margin-bottom'        => '',
			'row-mobile-margin-bottom'           => '',
			'display-empty-rows-with-background' => false,
			'full-width-container'               => 'body',
			'inline-styles'                      => false,
			'output-css-header'                  => 'auto',
			'parallax-type'                      => 'modern',
			'parallax-mobile'                    => false,
			'parallax-motion'                    => '',
			'parallax-delay'                     => 0.4,
			'parallax-scale'                     => 1.2,
			'sidebars-emulator'                  => true,
			'affiliate-id'                       => false,
			'display-teaser'                     => true,
			'display-learn'                      => true,
		);
	}

	public function get( $key = '' ) {
		if ( $this->values === null ) {
			// Option and theme filters may themselves ask for a Page Builder setting.
			$this->values = self::defaults();
			try {
				$this->values = $this->collect();
			} catch ( \Throwable $error ) {
				$this->clear_cache();
				throw $error;
			}
		}
		return $key === '' ? $this->values : ( $this->values[ $key ] ?? null );
	}

	/**
	 * Read the user's settings before theme defaults and runtime filters.
	 * Null indicates a fresh site. Even an explicitly empty modern option
	 * takes precedence over old options left behind by an earlier upgrade.
	 */
	public static function stored() {
		$options = get_option( self::OPTION, null );
		if ( is_array( $options ) ) {
			return $options;
		}
		$display = get_option( 'siteorigin_panels_display', null );
		$types   = get_option( 'siteorigin_panels_post_types', null );
		if ( $options === null && $display === null && $types === null ) {
			return null;
		}
		$values = is_array( $display ) ? $display : array();
		if ( is_array( $types ) && $types ) {
			$values['post-types'] = $types;
		}
		return $values;
	}

	/** Read the raw options together. Apply filters only when each value is used. */
	public static function prime() {
		if ( function_exists( 'wp_prime_option_caches' ) && ! wp_installing() && ! wp_suspend_cache_addition() ) {
			$keys = array(
				CssMode::MARKER,
				CssMode::OPTION,
				self::OPTION,
				self::BUNDLED,
				'siteorigin_panels_initial_version',
				'siteorigin_panels_active_version',
			);
			// Premium checks its add-ons later on plugins_loaded, including
			// sites that never saved a selection. Cache that lookup in this batch.
			if ( defined( 'SITEORIGIN_PREMIUM_VERSION' ) ) {
				$keys[] = 'siteorigin_premium_active';
			}
			wp_prime_option_caches( $keys );
		}
	}

	private function collect(): array {
		// A network loop can switch through sites without rendering any layouts.
		// Wait until settings are requested before loading a switched site's options.
		if ( ! did_action( 'plugins_loaded' ) || did_action( 'switch_blog' ) ) {
			self::prime();
		}
		$options = self::stored() ?? array();
		// A declaration without arguments is true. Older themes also supply
		// argument objects or strings accepted by the WordPress options parser.
		$support      = get_theme_support( 'siteorigin-panels' );
		$theme        = wp_parse_args( is_array( $support ) && array_key_exists( 0, $support ) ? $support[0] : array() );
		$base         = (array) apply_filters( 'siteorigin_panels_settings_defaults', array() );
		$this->values = array_merge( $base, $theme, $options );
		return (array) apply_filters( 'siteorigin_panels_settings', $this->values );
	}

	public function clear_cache() {
		$this->values = null;
	}

	/** Twenty Sixteen applies sidebar separators to every element matching .widget. */
	public function add_widget_class( $add_class ) {
		return get_option( 'stylesheet' ) === 'twentysixteen' ? false : $add_class;
	}

	public function set( $key, $value ) {
		$stored         = self::stored() ?? array();
		$stored[ $key ] = $value;
		update_option( self::OPTION, $stored );
		$this->clear_cache();
	}

	public function types(): array {
		return array_values(
			array_filter(
				(array) $this->get( 'post-types' ),
				static function ( $type ) {
					return is_string( $type ) && post_type_exists( $type );
				}
			)
		);
	}

	public function settings_defaults( $defaults ) {
		$values = self::defaults();
		$saved  = self::stored();
		$first  = get_option( 'siteorigin_panels_initial_version' );
		// Start new sites in Gutenberg. Honor the previous default on upgrades.
		$values['use-classic']      = is_string( $first ) && $first !== '' ? version_compare( $first, '3.0', '<' ) : $saved !== null;
		$values['add-widget-class'] = apply_filters( 'siteorigin_panels_default_add_widget_class', true );
		$values['affiliate-id']     = apply_filters( 'siteorigin_panels_affiliate_id', false );
		$values['bundled-widgets']  = (bool) get_option( self::BUNDLED, false );
		if ( $saved ) {
			$values['mobile-cell-margin']                 = $saved['margin-bottom'] ?? 30;
			$values['live-editor-quick-link-close-after'] = false;
			if ( isset( $saved['parallax-type'] ) ) {
				$values['parallax-type'] = $saved['parallax-type'];
			} elseif ( isset( $saved['parallax-delay'] ) ) {
				$values['parallax-type'] = 'legacy';
			}
		}
		return (array) $defaults + $values;
	}

	public function get_post_types() {
		$choices = array();
		foreach ( get_post_types( array( 'show_ui' => true ), 'objects' ) as $key => $type ) {
			if ( ( $type->_builtin && ! in_array( $key, array( 'page', 'post' ), true ) ) ||
				in_array( $key, array( 'ml-slider', 'shop_coupon', 'shop_order' ), true ) ) {
				continue;
			}
			$choices[ $key ] = $type->label;
		}
		return apply_filters( 'siteorigin_panels_settings_enabled_post_types', $choices );
	}

	public function settings_fields( $fields ) {
		return (array) $fields + Preferences::schema( $this->get_post_types() );
	}

	public function add_settings_page() {
		$hook = add_options_page(
			__( 'Page Builder', 'siteorigin-panels' ),
			__( 'Page Builder', 'siteorigin-panels' ),
			'manage_options',
			'siteorigin_panels',
			array( $this, 'display_settings_page' )
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, array( $this, 'save_settings' ) );
			add_action( 'load-' . $hook, array( $this, 'add_help_tab' ) );
		}
	}

	public function admin_scripts( $prefix ) {
		if ( $prefix === 'settings_page_siteorigin_panels' ) {
			Preferences::assets();
		}
	}

	public function add_help_tab() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && $screen->id === 'settings_page_siteorigin_panels' ) {
			$screen->add_help_tab(
				array(
					'id'      => 'panels-help-tab',
					'title'   => __( 'Page Builder Settings', 'siteorigin-panels' ),
					'content' => '<p>' . esc_html__( 'Choose the post types that offer Page Builder and the preferred editor for new pages. These settings leave saved layouts in their current format.', 'siteorigin-panels' ) . '</p><p>' .
						esc_html__( 'To convert a specific page, open Tools → Page Builder. Preview the result in a draft before publishing it.', 'siteorigin-panels' ) . '</p>',
				)
			);
		}
	}

	public function save_settings() {
		if ( ! isset( $_POST['panels_setting'] ) || ! is_array( $_POST['panels_setting'] ) ||
			! current_user_can( 'manage_options' ) || ! is_string( $_POST['_wpnonce'] ?? null ) ||
			! wp_verify_nonce( wp_unslash( $_POST['_wpnonce'] ), 'panels-settings' ) ) {
			return;
		}
		$this->fields = (array) apply_filters( 'siteorigin_panels_settings_fields', array() );
		$values       = Preferences::clean( wp_unslash( $_POST['panels_setting'] ), $this->fields, self::stored() ?? array() );
		if ( isset( $values['installer'] ) ) {
			update_option( 'siteorigin_installer', (string) rest_sanitize_boolean( $values['installer'] ) );
			unset( $values['installer'] );
		}
		CssMode::save( $_POST[ CssMode::OPTION ] ?? null );
		update_option( self::OPTION, $values );
		$this->clear_cache();
		$this->settings_saved = true;
		do_action( 'siteorigin_panels_save_settings', $values );
	}

	public function display_settings_page() {
		$this->fields = (array) apply_filters( 'siteorigin_panels_settings_fields', array() );
		Preferences::render( $this );
	}

	public function display_field( $field_id, $field ) {
		Preferences::field( $field_id, $field, $this->get( $field_id ) );
	}

	public static function width( string $device ): int {
		$raw = siteorigin_panels_setting( $device . '-width' );
		return is_numeric( $raw ) && $raw > 0 ? min( 10000, (int) $raw ) : self::defaults()[ $device . '-width' ];
	}
}
