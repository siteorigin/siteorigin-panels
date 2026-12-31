<?php
namespace SiteOrigin\Shared;

defined( 'ABSPATH' ) || exit;

/**
 * An admin Widgets preload can drop unregistered IDs from sidebars_widgets
 * even if nobody saves the screen. Core preserves the surviving array keys.
 *
 * Each host carries this protocol so either plugin can come back first.
 * Only explicit local plugin lifecycle events need to read the option.
 */
final class SidebarRecovery {
	const OPTION = '_siteorigin_sidebar_recovery_v1';

	/** The outgoing files might have been replaced by the time deactivation runs. */
	public static function register( $file, $host ) {
		register_deactivation_hook(
			$file,
			static function ( $network = false ) use ( $host ) {
				if ( ! $network ) {
					self::sync( $host, false );
				}
			}
		);
		register_activation_hook(
			$file,
			static function ( $network = false ) use ( $host ) {
				if ( ! $network ) {
					self::sync( $host, true );
				}
			}
		);
	}

	/** Never infer ownership of a site-specific widget from a prefix alone. */
	private static function owner( $base ) {
		switch ( $base ) {
			case 'siteorigin-panels-builder':
			case 'siteorigin-panels-post-content':
			case 'siteorigin-panels-postloop':
			case 'siteorigin-panels-gallery':
			case 'siteorigin-panels-image':
			case 'siteorigin-panels-embedded-video':
			case 'siteorigin-panels-video':
			case 'origin_animated-image':
			case 'origin_button':
			case 'origin_call-to-action':
			case 'origin_list':
			case 'origin_price-box':
			case 'origin_testimonial':
				return 'panels';
			case 'so-premium-lightbox-builder':
			case 'so-premium-mirror-widget':
			case 'so-premium-post-carousel-cards':
				return 'premium';
			case 'sow-accordion':
			case 'sow-anything-carousel':
			case 'sow-author-box':
			case 'sow-blog':
			case 'sow-button':
			case 'sow-button-grid':
			case 'sow-contact-form':
			case 'sow-cta':
			case 'sow-editor':
			case 'sow-features':
			case 'sow-google-map':
			case 'sow-headline':
			case 'sow-hero':
			case 'sow-icon':
			case 'sow-image':
			case 'sow-image-grid':
			case 'sow-layout-slider':
			case 'sow-lottie-player':
			case 'sow-post-carousel':
			case 'sow-price-table':
			case 'sow-recent-posts':
			case 'sow-simple-masonry':
			case 'sow-slider':
			case 'sow-social-media-buttons':
			case 'sow-tabs':
			case 'sow-taxonomy':
			case 'sow-testimonials':
			case 'sow-video':
				return 'widgets';
		}
		return '';
	}

	/** A snapshot holds a digest of the instance, never a second copy of its content. */
	private static function fingerprint( $host, $id, $activating ) {
		if ( ! preg_match( '/^([a-z0-9_-]+)-([1-9][0-9]*)$/D', $id, $parts ) ) {
			return null;
		}
		list( , $base, $number ) = $parts;
		$owner                   = self::owner( $base );
		if ( 'premium' === $owner ) {
			if ( ( 'widgets' !== $host && 'premium' !== $host ) ||
				( $activating && ( ! defined( 'SOW_BUNDLE_VERSION' ) || ! defined( 'SITEORIGIN_PREMIUM_VERSION' ) ) ) ) {
				return null;
			}
		} elseif ( $owner !== $host ) {
			return null;
		}
		if ( ! $activating ) {
			$widget = $GLOBALS['wp_registered_widgets'][ $id ]['callback'][0] ?? null;
			if ( ! $widget instanceof \WP_Widget || $widget->id_base !== $base || $widget->option_name !== 'widget_' . $base ) {
				return null;
			}
		}
		$settings = get_option( 'widget_' . $base );
		if ( ! is_array( $settings ) || ! is_array( $settings[ $number ] ?? null ) ) {
			return false;
		}
		$json = wp_json_encode( $settings[ $number ] );
		return is_string( $json ) ? hash( 'sha256', $json ) : false;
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

	/** Dropping recorded IDs must reproduce the live list exactly, including its keys. */
	private static function matches( $record, $live ) {
		if ( ! is_array( $record ) || ! self::validOrder( $record['order'] ?? null ) || ! is_array( $record['pending'] ?? null ) ) {
			return false;
		}
		$expected = $record['order'];
		foreach ( $expected as $key => $id ) {
			if ( ! isset( $live[ $key ] ) && isset( $record['pending'][ $id ] ) ) {
				unset( $expected[ $key ] );
			}
		}
		return $live === $expected;
	}

	/** A deliberate move, including to Inactive Widgets, always wins. */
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

	private static function sync( $host, $activating ) {
		$site  = get_current_blog_id();
		$theme = array( $site, get_option( 'template' ), get_option( 'stylesheet' ) );
		$prior = get_option( self::OPTION, false );
		if ( $activating && false === $prior ) {
			return;
		}
		$records = is_array( $prior ) && $theme === ( $prior['theme'] ?? null ) && is_array( $prior['areas'] ?? null ) ? $prior['areas'] : array();
		// Do not materialize virtual sidebars supplied by compatibility filters.
		$original = get_option( 'sidebars_widgets', array() );
		if ( ! is_array( $original ) ) {
			return;
		}
		$areas = $original;
		$count = self::occurrences( $areas );
		$keep  = array();
		if ( null !== $count ) {
			foreach ( $areas as $name => $live ) {
				if ( 'wp_inactive_widgets' === $name || 0 === strpos( (string) $name, 'orphaned_widgets' ) ||
					! isset( $GLOBALS['wp_registered_sidebars'][ $name ] ) || ! self::validOrder( $live ) ) {
					continue;
				}
				$record = $records[ $name ] ?? null;
				if ( ! self::matches( $record, $live ) ) {
					if ( $activating ) {
						continue;
					}
					$record = array(
						'order'   => $live,
						'pending' => array(),
					);
				}
				$result = array();
				foreach ( $record['order'] as $key => $id ) {
					$present = isset( $live[ $key ] );
					if ( $present ) {
						$result[ $key ] = $id;
					}
					if ( ! $activating ) {
						if ( $present && 1 === $count[ $id ] ) {
							$hash = self::fingerprint( $host, $id, false );
							if ( is_string( $hash ) ) {
								$record['pending'][ $id ] = $hash;
							}
						}
						continue;
					}
					if ( ! isset( $record['pending'][ $id ] ) ) {
						continue;
					}
					$hash = self::fingerprint( $host, $id, true );
					if ( null === $hash ) {
						continue;
					}
					if ( ! isset( $count[ $id ] ) && is_string( $hash ) && $hash === $record['pending'][ $id ] ) {
						$result[ $key ] = $id;
						$count[ $id ]   = 1;
					}
					unset( $record['pending'][ $id ] );
				}
				$areas[ $name ] = $result;
				if ( $record['pending'] ) {
					$keep[ $name ] = $record;
				}
			}
		}
		if ( $site !== get_current_blog_id() || $original !== get_option( 'sidebars_widgets', array() ) ||
			$prior !== get_option( self::OPTION, false ) || $site !== get_current_blog_id() ) {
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
		if ( $activating && $areas !== $original && $site === get_current_blog_id() && $original === get_option( 'sidebars_widgets', array() ) && $site === get_current_blog_id() ) {
			wp_set_sidebars_widgets( $areas );
		}
	}
}
