<?php
namespace SiteOrigin\Shared;

defined( 'ABSPATH' ) || exit;

/** WordPress can switch to an existing site record before creating its tables. */
final class NetworkSites {
	private static $ready = array();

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

	/** Check the current site only. Asking about a different ID would trigger another switch. */
	public static function ready() {
		$site = get_current_blog_id();
		if ( isset( self::$ready[ $site ] ) ) {
			return true;
		}
		if ( ! function_exists( 'wp_is_site_initialized' ) ) {
			// WordPress before 5.1 uses the installation flag during site creation.
			return ! wp_installing();
		}
		if ( ! wp_is_site_initialized( $site ) || $site !== get_current_blog_id() ) {
			// A second switch in this request may come after the tables are ready.
			return false;
		}
		if ( ! doing_action( 'wp_uninitialize_site' ) ) {
			self::$ready[ $site ] = true;
		}
		return true;
	}
}
