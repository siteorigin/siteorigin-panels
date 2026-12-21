<?php
/**
 * Shared installer entry point. Each host loads this only if no other copy
 * is active. The public class and action names are used by older dashboards.
 */
defined( 'ABSPATH' ) || exit;

defined( 'SITEORIGIN_INSTALLER_VERSION' ) || define( 'SITEORIGIN_INSTALLER_VERSION', '2.0.0' );
defined( 'SITEORIGIN_INSTALLER_DIR' ) || define( 'SITEORIGIN_INSTALLER_DIR', __DIR__ . '/' );
defined( 'SITEORIGIN_INSTALLER_URL' ) || define( 'SITEORIGIN_INSTALLER_URL', plugin_dir_url( __FILE__ ) );

class SiteOrigin_Installer {
	public static function single() {
		static $service;
		if ( ! $service ) {
			$service = new self();
		}
		return $service;
	}

	public function __construct() {
		add_action( 'init', array( $this, 'setup' ) );
		add_action( 'wp_ajax_so_installer_status', array( $this, 'installer_status_ajax' ) );
		add_filter( 'siteorigin_add_installer', array( $this, 'load_status' ) );
		add_filter( 'siteorigin_premium_affiliate_id', array( $this, 'affiliate_id' ) );
	}

	public static function user_has_permission() {
		if ( ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ) ||
			( function_exists( 'wp_is_file_mod_allowed' ) && ! wp_is_file_mod_allowed( 'siteorigin_installer' ) ) ) {
			return false;
		}
		foreach ( array( 'manage_options', 'install_plugins', 'install_themes', 'update_plugins', 'update_themes' ) as $permission ) {
			if ( ! current_user_can( $permission ) ) {
				return false;
			}
		}
		return true;
	}

	public function setup() {
		if ( ! is_admin() || ! apply_filters( 'siteorigin_add_installer', true ) || ! self::user_has_permission() ) {
			return;
		}
		if ( ! class_exists( 'SiteOrigin_Installer_Admin' ) ) {
			require_once __DIR__ . '/Products.php';
			require_once __DIR__ . '/Admin.php';
		}
		SiteOrigin_Installer_Admin::single();
	}

	public function affiliate_id( $id ) {
		$stored = get_option( 'siteorigin_premium_affiliate_id' );
		return is_scalar( $stored ) && $stored ? $stored : $id;
	}

	public function load_status() {
		$enabled = func_get_args()[0] ?? true;
		return $enabled && (bool) get_option( 'siteorigin_installer', true );
	}

	public function installer_status_ajax() {
		check_ajax_referer( 'siteorigin_installer_status', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		$value = isset( $_POST['status'] ) && is_string( $_POST['status'] ) ? strtolower( wp_unslash( $_POST['status'] ) ) : null;
		if ( ! in_array( $value, array( 'true', 'false', '1', '0', 'on', 'off', '' ), true ) ) {
			wp_send_json_error( null, 400 );
		}
		$show = in_array( $value, array( 'true', '1', 'on' ), true );
		update_option( 'siteorigin_installer', $show ? '1' : '' );
		wp_send_json_success( array( 'enabled' => $show ) );
	}
}

SiteOrigin_Installer::single();
