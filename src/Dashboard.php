<?php
namespace SiteOrigin\Panels;

/** Keep the 2.x dashboard box ID so WordPress retains each user's screen preferences. */
class Dashboard {
	const NEWS = 'so_panels_show_news';

	public static function single() {
		static $dashboard;
		if ( ! $dashboard ) {
			$dashboard = new self();
		}
		return $dashboard;
	}

	public function __construct() {
		add_action( 'wp_dashboard_setup', array( $this, 'register_dashboard_widgets' ), 15 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_styles' ) );
		add_action( 'admin_print_styles', array( $this, 'enqueue_admin_styles' ) );
		add_action( 'admin_post_so_panels_news', array( self::class, 'preference' ) );
	}

	private static function visible(): bool {
		return ! is_network_admin() && ( current_user_can( 'edit_posts' ) || current_user_can( 'edit_pages' ) || current_user_can( 'edit_theme_options' ) );
	}

	public function register_dashboard_widgets() {
		if ( self::visible() && function_exists( 'wp_add_dashboard_widget' ) ) {
			wp_add_dashboard_widget( 'so-dashboard-news', __( 'Page Builder by SiteOrigin', 'siteorigin-panels' ), array( $this, 'dashboard_overview_widget' ) );
		}
	}

	public function enqueue_admin_styles( $page ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( doing_action( 'admin_enqueue_scripts' ) && has_action( 'admin_print_styles', array( $this, 'enqueue_admin_styles' ) ) === false ) {
			return;
		}
		if ( ( $page === 'index.php' || ( $screen && $screen->id === 'dashboard' ) ) && self::visible() && ! wp_style_is( 'so-panels-dashboard' ) ) {
			wp_enqueue_style( 'so-panels-dashboard', siteorigin_panels_url( 'assets/dashboard.css' ), array(), SITEORIGIN_PANELS_VERSION );
		}
	}

	public static function preference() {
		check_admin_referer( 'so-panels-news' );
		if ( ! self::visible() || ! in_array( $_POST['enabled'] ?? null, array( '1', '0' ), true ) ) {
			wp_die( esc_html__( 'You cannot change this dashboard preference.', 'siteorigin-panels' ), '', array( 'response' => 403 ) );
		}
		update_user_option( get_current_user_id(), self::NEWS, (int) $_POST['enabled'] );
		wp_safe_redirect( admin_url( 'index.php#so-dashboard-news' ), 303 );
		exit;
	}

	public function dashboard_overview_widget() {
		if ( ! self::visible() ) {
			return;
		}
		$news  = (bool) get_user_option( self::NEWS );
		$links = array();
		if ( current_user_can( 'edit_pages' ) || current_user_can( 'edit_posts' ) ) {
			$links[ __( 'Convert layouts', 'siteorigin-panels' ) ] = Tools::link( 0 );
		}
		if ( current_user_can( 'manage_options' ) ) {
			$links[ __( 'Settings', 'siteorigin-panels' ) ] = admin_url( 'options-general.php?page=siteorigin_panels' );
			if ( class_exists( 'SiteOrigin_Widgets_Bundle' ) ) {
				if ( current_user_can( apply_filters( 'siteorigin_widgets_admin_menu_capability', 'manage_options' ) ) ) {
					$links[ __( 'Manage widgets', 'siteorigin-panels' ) ] = admin_url( 'plugins.php?page=so-widgets-plugins' );
				}
			} elseif ( siteorigin_panels_setting( 'recommended-widgets' ) ) {
				$bundle = BundleInstaller::install_url( 'so-widgets-bundle', 'SiteOrigin Widgets Bundle' );
				if ( $bundle && $bundle !== '#' ) {
					$links[ __( 'Get Widgets Bundle', 'siteorigin-panels' ) ] = $bundle;
				}
			}
		}
		$links[ __( 'Blog', 'siteorigin-panels' ) ] = 'https://siteorigin.com/blog/';
		if ( defined( 'SITEORIGIN_PREMIUM_VERSION' ) ) {
			$links[ __( 'Email support', 'siteorigin-panels' ) ] = 'mailto:support@siteorigin.com';
		} else {
			$links[ __( 'Support forum', 'siteorigin-panels' ) ] = 'https://siteorigin.com/thread/';
		}
		if ( Plugin::display_premium_teaser() ) {
			$links[ __( 'Premium add-ons', 'siteorigin-panels' ) ] = Plugin::premium_url();
		}
		echo '<ul class="so-dashboard-links">';
		foreach ( $links as $label => $url ) {
			echo '<li><a href="', esc_url( $url ), '">', esc_html( $label ), '</a></li>';
		}
		echo '</ul>';
		if ( $news && function_exists( 'wp_dashboard_primary_output' ) ) {
			$feed = array(
				'url'          => 'https://siteorigin.com/feed/',
				'items'        => 4,
				'show_date'    => 1,
				'show_author'  => 0,
				'show_summary' => 0,
			);
			wp_dashboard_primary_output( 'so_dashboard_widget_news', array( $feed ) );
		}
		echo '<form method="post" action="', esc_url( admin_url( 'admin-post.php' ) ), '">';
		wp_nonce_field( 'so-panels-news' );
		echo '<input type="hidden" name="action" value="so_panels_news"><input type="hidden" name="enabled" value="', $news ? '0' : '1', '">';
		echo '<button type="submit" class="button-link">', esc_html( $news ? __( 'Hide SiteOrigin news', 'siteorigin-panels' ) : __( 'Load news from siteorigin.com', 'siteorigin-panels' ) ), '</button></form>';
	}
}
