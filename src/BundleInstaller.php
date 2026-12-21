<?php
namespace SiteOrigin\Panels;

/** Direct old installation links to WordPress's own plugin screens. */
final class BundleInstaller {
	const PAGE = 'siteorigin_panels_plugin_activation';

	public static function single(): self {
		static $instance;
		if ( ! $instance ) {
			$instance = new self();
		}
		return $instance;
	}

	public function __construct() {
		if ( ( $_GET['page'] ?? '' ) === self::PAGE ) {
			add_action( 'admin_menu', array( $this, 'activation_page' ) );
		}
	}

	public function activation_page() {
		$title = __( 'Install Page Builder Plugin', 'siteorigin-panels' );
		add_plugins_page( $title, $title, 'install_plugins', self::PAGE, array( $this, 'render_page' ) );
	}

	public function render_page() {
		if ( ! current_user_can( 'install_plugins' ) ) {
			return;
		}
		$slug = is_string( $_GET['plugin'] ?? null ) ? sanitize_key( wp_unslash( $_GET['plugin'] ) ) : '';
		$link = self::install_url( $slug, '' );
		echo '<div class="wrap"><h1>', esc_html__( 'Page Builder plugins', 'siteorigin-panels' ), '</h1>';
		if ( $link && $link !== '#' ) {
			echo '<p>', esc_html__( 'Review plugin details and permissions in WordPress before continuing.', 'siteorigin-panels' ), '</p>',
				'<a class="button button-primary" href="', esc_url( $link ), '">', esc_html__( 'Continue in WordPress', 'siteorigin-panels' ), '</a>';
		} else {
			echo '<a href="', esc_url( self_admin_url( 'plugins.php' ) ), '">', esc_html__( 'View installed plugins', 'siteorigin-panels' ), '</a>';
		}
		echo '</div>';
	}

	public static function install_url( $plugin, $plugin_name, $source = false ) {
		if ( ! is_admin() || ! function_exists( 'get_plugins' ) || ! is_string( $plugin ) ||
			! preg_match( '/^([a-z0-9_-]+)(?:\/[a-z0-9_.-]+\.php|\.php)?\z/i', $plugin, $parts ) ) {
			return false;
		}
		$slug = $parts[1];
		foreach ( array_keys( get_plugins() ) as $file ) {
			if ( $file !== $plugin && ( strpos( $plugin, '/' ) !== false || dirname( $file ) !== $slug ) ) {
				continue;
			}
			if ( is_plugin_active( $file ) ) {
				return '#';
			}
			if ( ! current_user_can( 'activate_plugin', $file ) ) {
				return false;
			}
			$action = add_query_arg(
				array(
					'action' => 'activate',
					'plugin' => $file,
				),
				self_admin_url( 'plugins.php' )
			);
			return wp_nonce_url( $action, 'activate-plugin_' . $file );
		}
		if ( ! current_user_can( 'install_plugins' ) ) {
			return false;
		}
		return add_query_arg(
			array(
				'tab'    => 'plugin-information',
				'plugin' => $slug,
			),
			network_admin_url( 'plugin-install.php' )
		);
	}
}
