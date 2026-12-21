<?php
use SiteOrigin\Installer\Products;

defined( 'ABSPATH' ) || exit;

/** WordPress dashboard and legacy installer actions. */
class SiteOrigin_Installer_Admin {
	const SLUG       = 'siteorigin-installer';
	private $screens = array();

	public static function single() {
		static $screen;
		if ( ! $screen ) {
			$screen = new self();
		}
		return $screen;
	}

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'admin_menu' ), 11 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ), 15 );
		add_action( 'admin_notices', array( $this, 'display_admin_notices' ) );
		add_action( 'admin_post_so_installer_dismiss', array( $this, 'dismiss_notice' ) );
		add_action( 'wp_ajax_so_installer_dismiss', array( $this, 'dismiss_notice' ) );
		add_action( 'wp_ajax_siteorigin_installer_manage', array( $this, 'manage_product' ) );
		add_action( 'admin_post_siteorigin_installer_manage', array( $this, 'submit' ) );
		foreach ( array( 'activated_plugin', 'deactivated_plugin', 'switch_theme', 'upgrader_process_complete' ) as $event ) {
			add_action( $event, array( $this, 'maybe_clear_cache' ) );
		}
	}

	public function maybe_clear_cache( $plugin ) {
		delete_transient( 'siteorigin_installer_product_data' );
	}

	private static function visible(): bool {
		return SiteOrigin_Installer::user_has_permission() && apply_filters( 'siteorigin_add_installer', true );
	}

	private static function url(): string {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	public function admin_menu() {
		if ( $this->screens || ! self::visible() ) {
			return;
		}
		$root = ! defined( 'SITEORIGIN_INSTALLER_THEME_MODE' ) && empty( $GLOBALS['admin_page_hooks']['siteorigin'] );
		$show = array( $this, 'display_admin_page' );
		if ( $root ) {
			$this->screens[] = add_menu_page( 'SiteOrigin', 'SiteOrigin', 'manage_options', 'siteorigin', $show, 'dashicons-layout', 66 );
		}
		$title           = __( 'Installer', 'siteorigin-panels' );
		$this->screens[] = add_submenu_page( 'siteorigin', $title, $title, 'manage_options', self::SLUG, $show );
		if ( $root ) {
			remove_submenu_page( 'siteorigin', 'siteorigin' );
		}
	}

	public function enqueue_scripts( $prefix ) {
		if ( ! in_array( $prefix, $this->screens, true ) || ! self::visible() ) {
			return;
		}
		wp_register_style( 'siteorigin-installer', false, array( 'common' ), SITEORIGIN_INSTALLER_VERSION );
		wp_enqueue_style( 'siteorigin-installer' );
		wp_add_inline_style( 'siteorigin-installer', '.so-installer-list :is(td,th){vertical-align:middle;padding:14px 12px}.so-installer-list th{font-weight:600}.so-installer-list form{display:inline-block;margin:3px}.so-installer-list .so-highlight{box-shadow:inset 0 0 0 2px var(--wp-admin-theme-color,#2271b1)}.so-installer-list p{margin:4px 0}' );
	}

	public function display_admin_notices() {
		if ( ! in_array( $GLOBALS['pagenow'] ?? '', array( 'index.php', 'plugins.php' ), true ) || get_option( 'siteorigin_installer_admin_dismissed' ) || ! self::visible() ) {
			return;
		}
		echo '<div id="siteorigin-installer-notice" class="notice notice-info"><p><a href="', esc_url( self::url() ), '">',
			esc_html__( 'Browse SiteOrigin plugins and themes', 'siteorigin-panels' ), '</a></p>';
		echo '<form method="post" action="', esc_url( admin_url( 'admin-post.php' ) ), '"><input type="hidden" name="action" value="so_installer_dismiss">';
		wp_nonce_field( 'so_installer_dismiss' );
		echo '<p><button class="button-link siteorigin-notice-dismiss" type="submit">', esc_html__( 'Dismiss this notice', 'siteorigin-panels' ), '</button></p></form></div>';
	}

	public function dismiss_notice() {
		$ajax = wp_doing_ajax();
		if ( $ajax ) {
			check_ajax_referer( 'so_installer_dismiss' );
		} else {
			check_admin_referer( 'so_installer_dismiss' );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You cannot change these settings.', 'siteorigin-panels' ), '', array( 'response' => 403 ) );
		}
		update_option( 'siteorigin_installer_admin_dismissed', true );
		if ( $ajax ) {
			wp_send_json_success();
		}
		wp_safe_redirect( wp_get_referer() ?: admin_url() );
		exit;
	}

	private static function field( string $key ): string {
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : '';
	}

	public function manage_product() {
		check_ajax_referer( 'siteorigin-installer-manage' );
		$result = Products::change( self::field( 'slug' ), self::field( 'type' ), self::field( 'task' ) );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result, $result->get_error_code() === 'so_installer_permission' ? 403 : 400 );
		}
		wp_send_json_success();
	}

	public function submit() {
		$slug = self::field( 'slug' );
		$type = self::field( 'type' );
		$task = self::field( 'task' );
		check_admin_referer( 'so-install/' . $type . '/' . $slug . '/' . $task );
		$result = Products::change( $slug, $type, $task );
		if ( is_wp_error( $result ) ) {
			wp_die(
				esc_html( $result->get_error_message() ),
				'',
				array(
					'back_link' => true,
					'response'  => 400,
				)
			);
		}
		wp_safe_redirect( add_query_arg( 'highlight', $slug, self::url() ) );
		exit;
	}

	public function sort_compare( $a, $b ) {
		return (int) ( $b['weight'] ?? 0 ) <=> (int) ( $a['weight'] ?? 0 );
	}

	private function buttons( string $slug, array $product ) {
		$labels = array(
			'activate' => __( 'Activate', 'siteorigin-panels' ),
			'install'  => __( 'Install', 'siteorigin-panels' ),
			'update'   => __( 'Update', 'siteorigin-panels' ),
		);
		if ( $slug === 'siteorigin-premium' && $product['status'] === 'install' ) {
			$ref  = apply_filters( 'siteorigin_premium_affiliate_id', '' );
			$link = 'https://siteorigin.com/premium/';
			if ( is_scalar( $ref ) && $ref ) {
				$link = add_query_arg( 'ref', rawurlencode( (string) $ref ), $link );
			}
			echo '<a class="button" href="', esc_url( $link ), '">', esc_html__( 'View SiteOrigin Premium', 'siteorigin-panels' ), '</a>';
			return;
		}
		foreach ( Products::tasks( $slug, $product ) as $task ) {
			echo '<form action="', esc_url( admin_url( 'admin-post.php' ) ), '" method="post">';
			echo '<input type="hidden" name="action" value="siteorigin_installer_manage">';
			echo '<input type="hidden" name="type" value="', esc_attr( $product['type'] ), '"><input type="hidden" name="slug" value="', esc_attr( $slug ), '">';
			echo '<input type="hidden" name="task" value="', esc_attr( $task ), '">';
			$nonce = wp_create_nonce( 'so-install/' . $product['type'] . '/' . $slug . '/' . $task );
			echo '<input type="hidden" name="_wpnonce" value="', esc_attr( $nonce ), '">';
			echo '<button type="submit" class="button">', esc_html( $labels[ $task ] ), '<span class="screen-reader-text"> ', esc_html( $product['name'] ), '</span></button></form>';
		}
	}

	public function display_admin_page() {
		if ( ! self::visible() ) {
			wp_die( esc_html__( 'The Installer is unavailable.', 'siteorigin-panels' ), '', array( 'response' => 403 ) );
		}
		$list      = Products::all();
		$highlight = isset( $_GET['highlight'] ) && is_string( $_GET['highlight'] ) ? sanitize_key( wp_unslash( $_GET['highlight'] ) ) : '';
		// Permit presentation changes from host plugins. Actions always resolve the live catalog.
		$ordered = (array) apply_filters( 'siteorigin_installer_products_transient', $list );
		uasort( $ordered, array( $this, 'sort_compare' ) );
		echo '<div class="wrap"><h1>', esc_html__( 'SiteOrigin Installer', 'siteorigin-panels' ), '</h1>';
		echo '<p>', esc_html__( 'Install a plugin or theme, then activate it when you are ready to use it.', 'siteorigin-panels' ), '</p>';
		foreach ( array(
			'plugins' => __( 'Plugins', 'siteorigin-panels' ),
			'themes'  => __( 'Themes', 'siteorigin-panels' ),
		) as $type => $heading ) {
			$items = array();
			foreach ( $ordered as $slug => $row ) {
				if ( ( $list[ $slug ]['type'] ?? '' ) === $type && is_array( $row ) ) {
					$display        = array_intersect_key( $row, array_flip( array( 'name', 'demo', 'documentation', 'description' ) ) );
					$items[ $slug ] = array_filter( $display, 'is_string' ) + $list[ $slug ];
				}
			}
			if ( ! $items ) {
				continue;
			}
			if ( isset( $items[ $highlight ] ) ) {
				$items = array( $highlight => $items[ $highlight ] ) + $items;
			}
			echo '<h2 id="so-', esc_attr( $type ), '">', esc_html( $heading ), '</h2>';
			echo '<table class="widefat striped so-installer-list" aria-labelledby="so-', esc_attr( $type ), '"><thead><tr>';
			foreach ( array( __( 'Name', 'siteorigin-panels' ), __( 'Status', 'siteorigin-panels' ), __( 'Actions', 'siteorigin-panels' ) ) as $label ) {
				echo '<th scope="col">', esc_html( $label ), '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $items as $slug => $item ) {
				$active = $item['status'] === false;
				$status = $active ? __( 'Active', 'siteorigin-panels' ) : ( $item['installed'] !== '' ? __( 'Installed', 'siteorigin-panels' ) : __( 'Available', 'siteorigin-panels' ) );
				echo '<tr data-slug="', esc_attr( $slug ), '" class="', $slug === $highlight ? 'so-highlight' : '', '"><th scope="row">', esc_html( $item['name'] );
				if ( is_string( $item['description'] ?? null ) ) {
					echo '<p>', esc_html( $item['description'] ), '</p>';
				}
				if ( is_string( $item['demo'] ?? null ) && esc_url( $item['demo'] ) ) {
					echo '<p><a href="', esc_url( $item['demo'] ), '">', esc_html__( 'View demo', 'siteorigin-panels' ), '</a></p>';
				}
				if ( is_string( $item['documentation'] ?? null ) && esc_url( $item['documentation'] ) ) {
					echo '<p><a href="', esc_url( $item['documentation'] ), '">', esc_html__( 'Documentation', 'siteorigin-panels' ), '</a></p>';
				}
				echo '</th><td>', esc_html( trim( $status . ' ' . $item['installed'] ) ), '</td><td>';
				$this->buttons( $slug, $item );
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div>';
	}
}
