<?php
namespace SiteOrigin\Shared;

defined( 'ABSPATH' ) || exit;

/** WordPress can switch to an existing site record before creating its tables. */
final class NetworkSites {
	private static $ready    = array();
	private static $checking = array();

	public static function listen() {
		if ( ! ms_is_switched() ) {
			self::$ready[ get_current_blog_id() ] = true;
		}
		add_action( 'wp_initialize_site', array( self::class, 'forget' ), 1 );
		add_action( 'wp_uninitialize_site', array( self::class, 'forget' ), 1 );
		add_action( 'wp_delete_site', array( self::class, 'forget' ), 1 );
	}

	public static function forget( $site ) {
		unset( self::$ready[ (int) ( $site->blog_id ?? $site ) ] );
	}

	/**
	 * A network operation checks the target before switching. WordPress can
	 * inspect a new site's tables without loading its non-existent roles.
	 * Its temporary switch must not re-enter the same probe in another host.
	 */
	public static function ready( $target = null ) {
		$origin = get_current_blog_id();
		$site   = null === $target ? $origin : (int) $target;
		if ( $site < 1 || isset( self::$checking[ $site ] ) ) {
			return false;
		}
		if ( isset( self::$ready[ $site ] ) ) {
			return true;
		}
		self::$checking[ $site ] = true;
		try {
			$installed = function_exists( 'wp_is_site_initialized' ) ? wp_is_site_initialized( $site ) : self::legacy( $site );
			if ( ! $installed || $origin !== get_current_blog_id() ) {
				// A second switch in this request may come after the tables are ready.
				return false;
			}
			if ( ! doing_action( 'wp_uninitialize_site' ) ) {
				self::$ready[ $site ] = true;
			}
			return true;
		} finally {
			unset( self::$checking[ $site ] );
		}
	}

	/** Before WordPress 5.1, an interrupted install can leave a site row on the next request. */
	private static function legacy( $site ) {
		global $wpdb;
		if ( wp_installing() ) {
			return false;
		}
		$table = $wpdb->get_blog_prefix( $site ) . 'options';
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}
}
