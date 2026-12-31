<?php
/** A network removal and a site's real widget registration are separate requests. */
use SiteOrigin\Shared\NetworkSites;
use SiteOrigin\Shared\SidebarNetwork;
use SiteOrigin\Shared\SidebarRecovery;

return static function ( int $first, int $second, callable $visit, callable $expect ) {
	$base     = 'siteorigin-panels-builder';
	$id       = $base . '-64529';
	$key      = 'widget_' . $base;
	$area     = 'so-test-network-' . $first;
	$keys     = array( $key, 'sidebars_widgets', SidebarRecovery::OPTION, SidebarNetwork::MARKER );
	$original = array();
	$globals  = array();
	foreach ( array( 'wp_registered_widgets', 'wp_registered_sidebars', 'sidebars_widgets', '_wp_sidebars_widgets' ) as $name ) {
		if ( array_key_exists( $name, $GLOBALS ) ) {
			$globals[ $name ] = $GLOBALS[ $name ];
		}
	}
	$placement = static function ( $blog ) use ( $id ) {
		return array(
			'so-test-network-' . $blog => array( 'text-9', $id, 'text-7' ),
			'wp_inactive_widgets'      => array(),
			'array_version'            => 3,
		);
	};
	$without   = $placement( $first );
	unset( $without[ $area ][1] );
	$without[ $area ] = array_values( $without[ $area ] );
	$file             = SITEORIGIN_PANELS_BASE_FILE;
	$host             = plugin_basename( $file );
	$network          = get_current_network_id();
	$visits           = 0;
	$sites            = array( $first, $second );
	sort( $sites );
	// Keep the simulated network hook confined to our two fixtures.
	$only    = static function () use ( &$visits, $sites ) {
		++$visits;
		return array_map( 'get_site', $sites );
	};
	$local   = true;
	$plugins = static function () use ( &$local, $host, $second ) {
		return $local && get_current_blog_id() === $second ? array( $host ) : array();
	};
	$remove  = static function () use ( $file, $host, $base, $network, $only, $plugins ) {
		add_filter( 'sites_pre_query', $only );
		add_filter( 'pre_option_active_plugins', $plugins );
		try {
			SidebarNetwork::queue( $file, array( $base ) );
			SidebarNetwork::disabled( 'active_sitewide_plugins', array(), array( $host => 1 ), $network );
		} finally {
			remove_filter( 'pre_option_active_plugins', $plugins );
			remove_filter( 'sites_pre_query', $only );
		}
	};
	$clean   = static function () {
		return false === get_option( SidebarRecovery::OPTION, false ) && false === get_option( SidebarNetwork::MARKER, false );
	};
	try {
		foreach ( $sites as $site ) {
			$visit(
				$site,
				static function () use ( $keys, $site, &$original, $placement, $key ) {
					foreach ( $keys as $option ) {
						$original[ $site ][ $option ] = get_option( $option, null );
					}
					delete_option( SidebarRecovery::OPTION );
					delete_option( SidebarNetwork::MARKER );
					update_option(
						$key,
						array(
							64529          => array( 'builder_id' => 'site-' . $site ),
							'_multiwidget' => 1,
						)
					);
					wp_set_sidebars_widgets( $placement( $site ) );
				}
			);
		}
		register_sidebar(
			array(
				'id'   => $area,
				'name' => $area,
			)
		);
		$widget                                  = new SiteOrigin_Panels_Widgets_Layout();
		$GLOBALS['wp_registered_widgets'][ $id ] = array( 'callback' => array( $widget, 'display_callback' ) );
		SidebarNetwork::disabled( 'active_sitewide_plugins', array(), array( $host => 1 ), $network );
		$expect( $clean(), 'A silent update has no pending deactivation.' );
		$remove();
		$expect( 1 === $visits && get_current_blog_id() === $first && ! ms_is_switched(), 'One network pass returns to the caller.' );
		$expect( $visit( $second, $clean ), 'A separate site activation keeps its own provider.' );
		$pending = get_option( SidebarRecovery::OPTION );
		$expect( isset( $pending['areas'][ $area ]['pending'][ $id ] ), 'Remember the layout on the originating site.' );
		$expect( ! isset( wp_load_alloptions()[ SidebarRecovery::OPTION ] ) && array( $base => true ) === get_option( SidebarNetwork::MARKER ), 'Only the widget type name loads on every request.' );
		$expect( $placement( $first ) === get_option( 'sidebars_widgets' ), 'Capturing a sidebar leaves the live option unchanged.' );
		$local = false;
		// New sites can have a network row but no tables. A normal switch
		// would already try to load the roles option before our callback.
		NetworkSites::forget( $second );
		$probes      = 0;
		$switches    = 0;
		$unavailable = static function ( $result, $target ) use ( $second, &$probes ) {
			if ( $target === $second ) {
				++$probes;
				return false;
			}
			return $result;
		};
		$track       = static function ( $target ) use ( $second, &$switches ) {
			if ( $target === $second ) {
				++$switches;
			}
		};
		add_filter( 'pre_wp_is_site_initialized', $unavailable, 10, 2 );
		add_action( 'switch_blog', $track );
		try {
			$remove();
			$expect( 1 === $probes && ! $switches, 'Skip an uninitialized site before WordPress loads its roles.' );
		} finally {
			remove_filter( 'pre_wp_is_site_initialized', $unavailable );
			remove_action( 'switch_blog', $track );
		}
		$remove();
		$visit(
			$second,
			static function () use ( $base, $expect, $second, $id, $pending ) {
				$area  = 'so-test-network-' . $second;
				$other = get_option( SidebarRecovery::OPTION );
				$expect( ! isset( $GLOBALS['wp_registered_sidebars'][ $area ] ) && isset( $other['areas'][ $area ]['pending'][ $id ] ), 'A switched site has its own registrations on the next real visit.' );
				$expect( $other['theme'][0] === $second && reset( $pending['areas'] )['pending'][ $id ] !== $other['areas'][ $area ]['pending'][ $id ], 'An identical widget number has separate settings on each site.' );
				SidebarRecovery::change( array(), array( $base ) );
				SidebarNetwork::ready();
				$expect( $other === get_option( SidebarRecovery::OPTION ), 'The wrong theme cannot consume a pending placement during a site switch.' );
				delete_option( SidebarRecovery::OPTION );
				delete_option( SidebarNetwork::MARKER );
				SidebarRecovery::change( array( $base ), array() );
				$expect( $other === get_option( SidebarRecovery::OPTION ), 'A switched widget setting also captures site-local slots.' );
			}
		);
		wp_set_sidebars_widgets( $without );
		wp_get_sidebars_widgets();
		unset( $GLOBALS['wp_registered_widgets'][ $id ] );
		SidebarNetwork::ready();
		$expect( $without === get_option( 'sidebars_widgets' ) && ! $clean(), 'Do not place an instance without its own registered widget callback.' );
		$GLOBALS['wp_registered_widgets'][ $id ] = array( 'callback' => array( $widget, 'display_callback' ) );
		$veto                                    = static function ( $new, $old ) {
			return $old;
		};
		add_filter( 'pre_update_option_sidebars_widgets', $veto, 10, 2 );
		try {
			SidebarNetwork::ready();
			$expect( $without === get_option( 'sidebars_widgets' ) && $pending === get_option( SidebarRecovery::OPTION ), 'A refused option write leaves the pending order intact.' );
		} finally {
			remove_filter( 'pre_update_option_sidebars_widgets', $veto );
		}
		SidebarNetwork::ready();
		$expect( $placement( $first ) === get_option( 'sidebars_widgets' ) && $clean(), 'The first real visit restores the position and clears both records.' );
		$expect( $GLOBALS['sidebars_widgets'][ $area ] === $placement( $first )[ $area ], 'The first REST sidebar preload sees restored globals before retrieve_widgets runs.' );
		$remove();
		wp_set_sidebars_widgets( $without );
		update_option(
			$key,
			array(
				64529          => array( 'builder_id' => 'replace' ),
				'_multiwidget' => 1,
			)
		);
		SidebarNetwork::ready();
		$expect( $without === get_option( 'sidebars_widgets' ) && $clean(), 'Respect a replacement instance even if its number matches.' );
		update_option( SidebarNetwork::MARKER, array( $base => true ), true );
		SidebarNetwork::ready();
		$expect( $clean() && $without === get_option( 'sidebars_widgets' ), 'Finish interrupted marker cleanup without rewriting an area.' );
	} finally {
		foreach ( $original as $blog => $options ) {
			$visit(
				$blog,
				static function () use ( $options ) {
					foreach ( $options as $name => $value ) {
						if ( null === $value ) {
							delete_option( $name );
						} else {
							update_option( $name, $value );
						}
					}
				}
			);
		}
		foreach ( array( 'wp_registered_widgets', 'wp_registered_sidebars', 'sidebars_widgets', '_wp_sidebars_widgets' ) as $name ) {
			if ( array_key_exists( $name, $globals ) ) {
				$GLOBALS[ $name ] = $globals[ $name ];
			} else {
				unset( $GLOBALS[ $name ] );
			}
		}
	}
};
