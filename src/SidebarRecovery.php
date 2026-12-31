<?php
namespace SiteOrigin\Shared;

defined( 'ABSPATH' ) || exit;

/**
 * Opening Widgets can persist a list with unregistered IDs filtered out.
 * Keep only the order and content digests while a provider is unavailable.
 * The three hosts use the same site-local record so either can return first.
 */
final class SidebarRecovery {
	const OPTION = '_siteorigin_sidebar_recovery_v1';
	const ADDONS = array(
		'plugin/lightbox-builder' => 'so-premium-lightbox-builder',
		'plugin/mirror-widgets'   => 'so-premium-mirror-widget',
		'plugin/carousel'         => 'so-premium-post-carousel-cards',
	);

	/** Outgoing plugin files can already have been replaced during a forced install. */
	public static function register( $file, callable $bases ) {
		register_deactivation_hook(
			$file,
			static function ( $network = false ) use ( $bases ) {
				if ( ! $network ) {
					self::change( $bases( false ), array() );
				}
			}
		);
		register_activation_hook(
			$file,
			static function ( $network = false ) use ( $bases ) {
				if ( ! $network && get_option( self::OPTION, false ) ) {
					self::change( array(), $bases( true ) );
				}
			}
		);
	}

	/** The three Premium sidebar widgets require both Premium and Widgets Bundle. */
	public static function premium( $returning ) {
		if ( ! $returning ) {
			return array_values( self::ADDONS );
		}
		if ( ! defined( 'SOW_BUNDLE_VERSION' ) || ! is_callable( array( 'SiteOrigin_Premium', 'single' ) ) ) {
			return array();
		}
		$plugin = \SiteOrigin_Premium::single();
		$bases  = array();
		foreach ( self::ADDONS as $addon => $base ) {
			if ( is_callable( array( $plugin, 'is_addon_active' ) ) && $plugin->is_addon_active( $addon ) ) {
				$bases[] = $base;
			}
		}
		return $bases;
	}

	private static function fingerprint( $base, $number ) {
		$settings = get_option( 'widget_' . $base );
		if ( ! is_array( $settings ) || ! is_array( $settings[ $number ] ?? null ) ) {
			return false;
		}
		$json = wp_json_encode( $settings[ $number ] );
		return is_string( $json ) ? hash( 'sha256', $json ) : false;
	}

	private static function registered( $id, $base ) {
		$widget = $GLOBALS['wp_registered_widgets'][ $id ]['callback'][0] ?? null;
		return $widget instanceof \WP_Widget && $widget->id_base === $base && $widget->option_name === 'widget_' . $base;
	}

	private static function validOrder( $order ) {
		if ( ! is_array( $order ) ) {
			return false;
		}
		$seen = array();
		foreach ( $order as $key => $id ) {
			if ( ! is_int( $key ) || ! is_string( $id ) || '' === $id || isset( $seen[ $id ] ) ) {
				return false;
			}
			$seen[ $id ] = true;
		}
		return true;
	}

	/** A preload preserves sparse keys. A REST save may renumber the same list. */
	private static function matches( $record, $live ) {
		if ( ! is_array( $record ) || ! self::validOrder( $record['order'] ?? null ) || ! is_array( $record['pending'] ?? null ) ) {
			return false;
		}
		$expected = array();
		$present  = array_fill_keys( $live, true );
		foreach ( $record['order'] as $id ) {
			if ( isset( $present[ $id ] ) || ! isset( $record['pending'][ $id ] ) ) {
				$expected[] = $id;
			}
		}
		return array_values( $live ) === $expected;
	}

	/** Count every area, even orphaned lists. Never return an ID placed elsewhere. */
	private static function occurrences( $sidebars ) {
		$count = array();
		foreach ( $sidebars as $area => $ids ) {
			if ( 'array_version' === $area ) {
				continue;
			}
			if ( ! is_array( $ids ) ) {
				return null;
			}
			foreach ( $ids as $id ) {
				if ( ! is_string( $id ) ) {
					return null;
				}
				$count[ $id ] = ( $count[ $id ] ?? 0 ) + 1;
			}
		}
		return $count;
	}

	/** Each provider may only capture and consume its own instance IDs. */
	private static function reconcile( &$record, $live, &$count, $leaving, $returning ) {
		$present = array_fill_keys( $live, true );
		$result  = array();
		foreach ( $record['order'] as $key => $id ) {
			if ( isset( $present[ $id ] ) ) {
				$result[ $key ] = $id;
			}
			if ( ! preg_match( '/^([a-z0-9_-]+)-([1-9][0-9]*)$/D', $id, $parts ) ) {
				continue;
			}
			list( , $base, $number ) = $parts;
			if ( isset( $leaving[ $base ], $present[ $id ] ) && 1 === $count[ $id ] && self::registered( $id, $base ) ) {
				$hash = self::fingerprint( $base, $number );
				if ( is_string( $hash ) ) {
					$record['pending'][ $id ] = $hash;
				}
			}
			if ( ! isset( $returning[ $base ], $record['pending'][ $id ] ) ) {
				continue;
			}
			$hash = $record['pending'][ $id ];
			unset( $record['pending'][ $id ] );
			if ( isset( $present[ $id ] ) ) {
				continue;
			}
			if ( ! isset( $count[ $id ] ) && is_string( $hash ) && $hash === self::fingerprint( $base, $number ) ) {
				$result[ $key ] = $id;
				$count[ $id ]   = 1;
			} else {
				// The instance changed or moved. Other providers can still return later.
				unset( $record['order'][ $key ] );
			}
		}
		return count( $result ) === count( $live ) ? $live : $result;
	}

	/** A single form submission can disable one type and enable another. */
	public static function change( array $leaving, array $returning ) {
		if ( ! $leaving && ! $returning ) {
			return;
		}
		$site  = get_current_blog_id();
		$actor = get_current_user_id();
		$prior = get_option( self::OPTION, false );
		if ( ! $leaving && false === $prior ) {
			return;
		}
		$theme   = array( $site, get_option( 'template' ), get_option( 'stylesheet' ) );
		$records = is_array( $prior ) && $theme === ( $prior['theme'] ?? null ) && is_array( $prior['areas'] ?? null ) ? $prior['areas'] : array();
		// Avoid materializing virtual sidebars supplied by compatibility filters.
		$original = get_option( 'sidebars_widgets', array() );
		if ( ! is_array( $original ) ) {
			return;
		}
		$areas     = $original;
		$count     = self::occurrences( $areas );
		$keep      = array();
		$leaving   = array_fill_keys( $leaving, true );
		$returning = array_fill_keys( $returning, true );
		if ( null !== $count ) {
			foreach ( $areas as $name => $live ) {
				if ( 0 === strpos( (string) $name, 'orphaned_widgets' ) ||
					( 'wp_inactive_widgets' !== $name && ! isset( $GLOBALS['wp_registered_sidebars'][ $name ] ) ) || ! self::validOrder( $live ) ) {
					continue;
				}
				$record = $records[ $name ] ?? null;
				if ( ! self::matches( $record, $live ) ) {
					if ( ! $leaving ) {
						continue;
					}
					$record = array(
						'order'   => $live,
						'pending' => array(),
					);
				}
				$areas[ $name ] = self::reconcile( $record, $live, $count, $leaving, $returning );
				if ( $record['pending'] ) {
					$keep[ $name ] = $record;
				}
			}
		}
		if ( ! self::unchanged( $site, $actor, $theme, $original ) || $prior !== get_option( self::OPTION, false ) ||
			$site !== get_current_blog_id() || $actor !== get_current_user_id() ) {
			return;
		}
		if ( $keep ) {
			update_option(
				self::OPTION,
				array(
					'theme' => $theme,
					'areas' => $keep,
				),
				false
			);
		} elseif ( false !== $prior ) {
			delete_option( self::OPTION );
		}
		if ( $areas !== $original && self::unchanged( $site, $actor, $theme, $original ) ) {
			wp_set_sidebars_widgets( $areas );
		}
	}

	private static function unchanged( $site, $actor, $theme, $original ) {
		return $site === get_current_blog_id() && $actor === get_current_user_id() &&
			$theme === array( $site, get_option( 'template' ), get_option( 'stylesheet' ) ) &&
			$original === get_option( 'sidebars_widgets', array() ) &&
			$site === get_current_blog_id() && $actor === get_current_user_id();
	}
}
