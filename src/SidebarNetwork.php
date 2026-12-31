<?php
namespace SiteOrigin\Shared;

defined( 'ABSPATH' ) || exit;

/**
 * A network plugin can disappear everywhere in one request. Each site still
 * owns its widget placements, enabled types, theme and activation overrides.
 */
final class SidebarNetwork {
	const MARKER = '_siteorigin_sidebar_providers_v1';

	private static $hosts = array();
	private static $queue = array();

	public static function register( $file, callable $bases ) {
		if ( ! self::$hosts ) {
			add_action( 'wp_loaded', array( self::class, 'ready' ), -100 );
			add_action( 'update_site_option_active_sitewide_plugins', array( self::class, 'disabled' ), 10, 4 );
		}
		self::$hosts[ plugin_basename( $file ) ] = $bases;
	}

	/** Only type names are autoloaded, and only on sites with pending placements. */
	public static function mark( $records ) {
		$types = array();
		foreach ( $records as $record ) {
			foreach ( $record['pending'] as $id => $digest ) {
				if ( is_string( $digest ) && preg_match( '/^([a-z0-9_-]+)-[1-9][0-9]*$/D', $id, $match ) ) {
					$types[ $match[1] ] = true;
				}
			}
		}
		if ( $types ) {
			update_option( self::MARKER, $types, true );
		} elseif ( isset( wp_load_alloptions()[ self::MARKER ] ) ) {
			delete_option( self::MARKER );
		}
	}

	/** A network activation may also bring back a site-only provider. */
	public static function ready() {
		if ( ms_is_switched() || ! did_action( 'widgets_init' ) || wp_installing() || ! isset( wp_load_alloptions()[ self::MARKER ] ) ||
			is_customize_preview() || empty( $GLOBALS['wp_registered_sidebars'] ) ) {
			return;
		}
		$context = SidebarRecovery::context();
		$pending = get_option( self::MARKER );
		if ( ! is_array( $pending ) || ! $pending ) {
			return;
		}
		$returning = array();
		foreach ( self::$hosts as $bases ) {
			foreach ( $bases( true ) as $base ) {
				if ( isset( $pending[ $base ] ) ) {
					$returning[ $base ] = true;
				}
			}
		}
		if ( $returning && $context === SidebarRecovery::context() ) {
			SidebarRecovery::resume( array_keys( $returning ) );
		}
	}

	/** A bulk deactivation fires individual hooks before one network option write. */
	public static function queue( $file, array $bases ) {
		self::$queue[ get_current_network_id() ][ plugin_basename( $file ) ] = $bases;
	}

	/** Ignore silent upgrades and hosts which are still active on this network. */
	public static function disabled( $option, $current, $previous, $network ) {
		$network = (int) $network;
		if ( empty( self::$queue[ $network ] ) || get_current_network_id() !== $network || ! is_array( $previous ) || ! is_array( $current ) ) {
			return;
		}
		$removed = array_intersect_key( self::$queue[ $network ], array_diff_key( $previous, $current ) );
		if ( ! $removed ) {
			return;
		}
		self::$queue[ $network ] = array_diff_key( self::$queue[ $network ], $removed );
		$origin                  = SidebarRecovery::context();
		$offset                  = 0;
		$last                    = 0;
		do {
			$sites = get_sites(
				array(
					'network_id'             => $network,
					'archived'               => 0,
					'deleted'                => 0,
					'spam'                   => 0,
					'number'                 => 100,
					'offset'                 => $offset,
					'orderby'                => 'id',
					'order'                  => 'ASC',
					'update_site_meta_cache' => false,
				)
			);
			if ( ! is_array( $sites ) || $origin !== SidebarRecovery::context() ) {
				return;
			}
			$before = $last;
			foreach ( $sites as $site ) {
				if ( ! $site instanceof \WP_Site || $network !== (int) $site->network_id || $site->archived || $site->deleted || $site->spam ||
					(int) $site->blog_id <= $last ) {
					continue;
				}
				$last = (int) $site->blog_id;
				if ( ! self::visit( $last, $removed, $origin ) || $origin !== SidebarRecovery::context() ) {
					return;
				}
			}
			$offset += count( $sites );
		} while ( count( $sites ) === 100 && $last > $before );
	}

	private static function visit( $site, $removed, $origin ) {
		$expected = $origin;
		$switch   = $origin[0] !== $site;
		if ( $switch ) {
			$expected[0]   = $site;
			$expected[2][] = $origin[0];
		}
		try {
			if ( ( $switch && ! switch_to_blog( $site ) ) || $expected !== SidebarRecovery::context() ) {
				return false;
			}
			if ( ! NetworkSites::ready() ) {
				return $expected === SidebarRecovery::context();
			}
			if ( $expected !== SidebarRecovery::context() ) {
				return false;
			}
			$local = get_option( 'active_plugins', array() );
			if ( $expected !== SidebarRecovery::context() ) {
				return false;
			}
			if ( is_array( $local ) ) {
				$leaving = array();
				foreach ( $removed as $file => $bases ) {
					if ( ! in_array( $file, $local, true ) ) {
						$leaving = array_merge( $leaving, $bases );
					}
				}
				SidebarRecovery::capture( $leaving );
			}
			return $expected === SidebarRecovery::context();
		} finally {
			if ( $switch && $expected[2] === ( $GLOBALS['_wp_switched_stack'] ?? array() ) ) {
				restore_current_blog();
			}
		}
	}
}
