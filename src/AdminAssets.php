<?php
namespace SiteOrigin\Panels;

/** Let a provider withdraw its own conflicting bundles on editor screens only. */
class AdminAssets {
	public $removed = array(
		'styles'  => array(),
		'scripts' => array(),
	);

	public static function single() {
		static $assets;
		if ( ! $assets ) {
			$assets = new self();
		}
		return $assets;
	}

	public function __construct() {
		add_action( 'admin_enqueue_scripts', array( $this, 'dequeue_conflicting_assets' ), 1000 );
	}

	public function dequeue_conflicting_assets( $hook_suffix ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! is_admin() || ! Admin::is_admin() ) {
			return;
		}
		$excluded = apply_filters( 'siteorigin_panels_admin_conflict_excluded_screen_matchers', array(), $hook_suffix, $screen );
		foreach ( (array) $excluded as $part ) {
			if ( ! is_string( $part ) || $part === '' ) {
				continue;
			}
			foreach ( array( $screen->id, $screen->post_type, $hook_suffix ) as $context ) {
				if ( strpos( (string) $context, $part ) !== false ) {
					return;
				}
			}
		}
		if ( ! apply_filters( 'siteorigin_panels_admin_conflict_should_dequeue', true, $hook_suffix, $screen ) ) {
			return;
		}
		foreach ( array( 'style', 'script' ) as $type ) {
			$items                        = apply_filters( "siteorigin_panels_admin_conflict_{$type}_handles", array(), $hook_suffix, $screen );
			$this->removed[ $type . 's' ] = array();
			if ( ! is_array( $items ) ) {
				continue;
			}
			$queue   = $type === 'style' ? wp_styles() : wp_scripts();
			$handles = array_filter( $items, 'is_string' );
			foreach ( array_intersect( $queue->queue, array_unique( $handles ) ) as $handle ) {
				if ( $handle !== '' ) {
					$this->removed[ $type . 's' ][] = $handle;
					$queue->dequeue( $handle );
				}
			}
		}
	}
}
