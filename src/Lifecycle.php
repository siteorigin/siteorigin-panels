<?php
namespace SiteOrigin\Panels;

/** Upgrade only plugin state. Installing a new build never rewrites a document. */
trait Lifecycle {
	private $upgrading = array();

	private function lifecycle() {
		add_action( 'switch_blog', array( CssMode::class, 'discover' ), 5 );
		add_action( 'init', array( CssPreview::class, 'start' ), -10 );
		add_action( 'init', array( $this, 'init' ), 0 );
		add_action( 'plugins_loaded', array( $this, 'version_check' ) );
		add_action( 'activated_plugin', array( $this, 'activated_plugin' ), 10, 2 );
		add_action( 'deactivated_plugin', array( $this, 'deactivated_plugin' ) );
		add_action( 'siteorigin_panels_save_settings', array( $this, 'clear_widget_cache' ) );
		add_action( 'after_switch_theme', array( $this, 'clear_widget_cache' ) );
		add_action( 'admin_notices', array( $this, 'activation_do_redirect' ) );
	}

	public function init() {
		$folder = dirname( plugin_basename( SITEORIGIN_PANELS_BASE_FILE ) );
		load_plugin_textdomain( 'siteorigin-panels', false, $folder . '/lang' );
	}

	public static function activate() {
		CssMode::discover();
		self::rememberVersion( get_option( 'siteorigin_panels_active_version' ) );
		Settings::single()->clear_cache();
	}

	/** A new site under network activation can reach version_check without activate. */
	private static function rememberVersion( $prior ) {
		if ( get_option( 'siteorigin_panels_initial_version', null ) !== null ) {
			return;
		}
		if ( is_string( $prior ) && $prior !== '' && version_compare( $prior, '3.0', '<' ) ) {
			add_option( 'siteorigin_panels_initial_version', $prior, '', false );
		} elseif ( Settings::stored() === null ) {
			add_option( 'siteorigin_panels_initial_version', $prior ?: SITEORIGIN_PANELS_VERSION, '', false );
		}
	}

	public function version_check() {
		CssMode::discover();
		$site  = get_current_blog_id();
		$prior = get_option( 'siteorigin_panels_active_version' );
		if ( $prior === SITEORIGIN_PANELS_VERSION || isset( $this->upgrading[ $site ] ) ) {
			return;
		}
		$this->upgrading[ $site ] = true;
		try {
			self::rememberVersion( $prior );
			$this->clear_widget_cache();
			delete_transient( 'siteorigin_panels_layouts_directory_siteorigin_page_2' );
			// Extensions can inspect the previous version during this notification.
			do_action( 'siteorigin_panels_version_changed', $prior, SITEORIGIN_PANELS_VERSION );
			update_option( 'siteorigin_panels_active_version', SITEORIGIN_PANELS_VERSION );
		} finally {
			unset( $this->upgrading[ $site ] );
		}
	}

	/** Expire the old catalog so earlier releases see current plugins after a rollback. */
	public function clear_widget_cache() {
		delete_transient( 'siteorigin_panels_widgets' );
		delete_transient( 'siteorigin_panels_widget_dialog_tabs' );
	}

	public function activated_plugin( $plugin ) {
		$network = func_get_args()[1] ?? false;
		$this->clear_widget_cache();
		if ( $plugin !== plugin_basename( SITEORIGIN_PANELS_BASE_FILE ) || $network || ! is_admin() ||
			( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_ajax() || is_network_admin() ||
			( $GLOBALS['pagenow'] ?? '' ) !== 'plugins.php' || ( $_GET['action'] ?? '' ) !== 'activate' ||
			! current_user_can( 'manage_options' ) ) {
			return;
		}
		set_transient( 'so_panels_welcome_' . get_current_user_id(), true, MINUTE_IN_SECONDS );
	}

	public function deactivated_plugin( $plugin ) {
		$this->clear_widget_cache();
	}

	/** Keep the public activation callback. Offer a next step without interrupting bulk installs. */
	public function activation_do_redirect() {
		if ( ( $GLOBALS['pagenow'] ?? '' ) !== 'plugins.php' || is_network_admin() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$key = 'so_panels_welcome_' . get_current_user_id();
		if ( ! get_transient( $key ) ) {
			return;
		}
		delete_transient( $key );
		echo '<div class="notice notice-success is-dismissible"><p><strong>',
			esc_html__( 'Page Builder is ready.', 'siteorigin-panels' ), '</strong> ',
			esc_html__( 'Add a SiteOrigin Layout block to a page, or open an existing layout in the classic editor.', 'siteorigin-panels' ),
			' <a href="', esc_url( admin_url( 'options-general.php?page=siteorigin_panels' ) ), '">',
			esc_html__( 'Review settings', 'siteorigin-panels' ), '</a></p></div>';
	}
}
