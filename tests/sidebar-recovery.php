<?php
/** Replay the sidebars_widgets writes made by the WP Widgets screen. */
use SiteOrigin\Panels\Historic;
use SiteOrigin\Panels\Settings;
use SiteOrigin\Panels\SidebarProviders;
use SiteOrigin\Shared\SidebarRecovery;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ||
	! current_user_can( 'edit_theme_options' ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Run with a local administrator on a disposable WordPress installation.' );
}

$checks = 0;
$expect = static function ( $pass, $reason ) use ( &$checks ) {
	if ( ! $pass ) {
		throw new RuntimeException( $reason );
	}
	++$checks;
};

$area       = 'siteorigin-recovery-footer';
$second     = 'siteorigin-recovery-header';
$inactive   = 'wp_inactive_widgets';
$layout     = 'siteorigin-panels-builder';
$button     = 'origin_button';
$slot       = $layout . '-54001';
$parked     = $layout . '-54002';
$other      = $button . '-54003';
$widget_key = 'widget_' . $layout;
$button_key = 'widget_' . $button;
$record     = SidebarRecovery::OPTION;
$keys       = array( 'sidebars_widgets', $widget_key, $button_key, $record, Settings::OPTION );
$original   = array();
foreach ( $keys as $key ) {
	$original[ $key ] = get_option( $key, null );
}
$expect( null === $original[ $record ], 'Use a site without pending sidebar recovery.' );
$expect( ! is_registered_sidebar( $area ) && ! is_registered_sidebar( $second ), 'Use a clean theme.' );
$expect(
	! isset( $GLOBALS['wp_registered_widgets'][ $slot ] ) && ! isset( $GLOBALS['wp_registered_widgets'][ $other ] ) &&
	! isset( $GLOBALS['wp_registered_widgets'][ $parked ] ),
	'Fixture IDs are reserved.'
);
$globals   = array( $GLOBALS['sidebars_widgets'] ?? null, $GLOBALS['_wp_sidebars_widgets'] ?? null );
$read      = static function () {
	return get_option( 'sidebars_widgets' );
};
$capture   = static function () use ( $layout ) {
	SidebarRecovery::change( array( $layout ), array() );
};
$return    = static function () use ( $layout ) {
	SidebarRecovery::change( array(), array( $layout ) );
};
$instances = array(
	54001          => array( 'builder_id' => 'remember-settings-without-copying' ),
	54002          => array( 'builder_id' => 'only-in-inactive-widgets' ),
	'_multiwidget' => 1,
);
$baseline  = array(
	$area           => array( 'block-55', $slot, 'text-83', $other, 'block-62' ),
	$second         => array( 'search-2' ),
	$inactive       => array( $parked, 'block-41' ),
	'array_version' => 3,
);
$drop      = static function ( $ids, $compact = true ) use ( $read ) {
	$values = $read();
	foreach ( $values as $name => $widgets ) {
		if ( is_array( $widgets ) ) {
			$keep            = array_diff( $widgets, $ids );
			$values[ $name ] = $compact ? array_values( $keep ) : $keep;
		}
	}
	wp_set_sidebars_widgets( $values );
};
$fake      = static function ( $sidebars ) {
	$sidebars['sidebar-siteorigin_panels-post-888'] = array( 'siteorigin-panels-builder-54001' );
	return $sidebars;
};
$changed   = 0;
$observe   = static function () use ( &$changed ) {
	++$changed;
};
try {
	foreach ( array( $area, $second ) as $name ) {
		register_sidebar(
			array(
				'id'   => $name,
				'name' => $name,
			)
		);
	}
	$ids = array(
		$slot   => new SiteOrigin_Panels_Widgets_Layout(),
		$parked => new SiteOrigin_Panels_Widgets_Layout(),
		$other  => new SiteOrigin_Panels_Widget_Button(),
	);
	foreach ( $ids as $id => $widget ) {
		$GLOBALS['wp_registered_widgets'][ $id ] = array( 'callback' => array( $widget, 'display_callback' ) );
	}
	// A Legacy Widget block can refer to a parked instance by its exact ID.
	$html = SiteOrigin\Panels\Html::capture(
		static function () use ( $ids, $parked ) {
			$ids[ $parked ]->widget(
				array( 'widget_id' => $parked ),
				array(
					'panels_data' => array(
						'grids'      => array( array( 'cells' => 1 ) ),
						'grid_cells' => array(
							array(
								'grid'   => 0,
								'weight' => 1,
							),
						),
						'widgets'    => array(
							array(
								'text'        => 'Old harbour',
								'panels_info' => array(
									'class' => 'WP_Widget_Text',
									'grid'  => 0,
									'cell'  => 0,
									'id'    => 0,
								),
							),
						),
					),
				)
			);
		}
	);
	$expect( false !== strpos( $html, 'Old harbour' ), 'Render nested content without assuming a theme supplied wrappers.' );
	$classic = array();
	foreach ( array_keys( Historic::WIDGETS ) as $class ) {
		$classic[] = ( new $class() )->id_base;
	}
	$expect( ! array_diff( $classic, SidebarProviders::CLASSIC ) && ! array_diff( SidebarProviders::CLASSIC, $classic ), 'Recognize all original widget families by exact id_base.' );
	update_option( $widget_key, $instances );
	update_option(
		$button_key,
		array(
			54003          => array( 'text' => 'Saved action' ),
			'_multiwidget' => 1,
		)
	);
	wp_set_sidebars_widgets( $baseline );
	add_filter( 'sidebars_widgets', $fake, 90 );
	add_action( 'update_option_sidebars_widgets', $observe );
	$capture();
	$pending = get_option( $record );
	$expect( 0 === $changed && $baseline === $read(), 'Capturing a deactivation must not rewrite the live layout.' );
	$expect( isset( $pending['areas'][ $area ]['pending'][ $slot ], $pending['areas'][ $inactive ]['pending'][ $parked ] ), 'Retain the target area and original dormant positions separately.' );
	$expect( false === strpos( wp_json_encode( $pending ), 'remember-settings-without-copying' ), 'Never duplicate widget content into a recovery option.' );
	$expect( ! isset( wp_load_alloptions()[ $record ] ), 'A pending record should not load on every page.' );
	$return();
	$expect( 0 === $changed && false === get_option( $record ), 'A plain toggle is a no-op and consumes its record.' );
	foreach ( array( false, true ) as $compact ) {
		foreach ( array( true, false ) as $first ) {
			$capture();
			$drop( array( $slot, $parked ), $compact );
			SidebarRecovery::change( array( $button ), array() );
			$drop( array( $other ), $compact );
			$changed = 0;
			SidebarRecovery::change( array(), array( $first ? $layout : $button ) );
			$expect( 1 === $changed, 'Each activation performs at most one sidebar write.' );
			$expect( in_array( $slot, $read()[ $area ], true ) === $first && in_array( $other, $read()[ $area ], true ) !== $first, 'The first provider can only return its own instances.' );
			$expect( in_array( $parked, $read()[ $inactive ], true ) === $first && ! in_array( $parked, $read()[ $area ], true ), 'An inactive widget must stay inactive.' );
			$drop( array(), true );
			SidebarRecovery::change( array(), array( $first ? $button : $layout ) );
			$expect( $baseline === $read(), 'Sparse preloads, compacted saves and activation order preserve exact placements.' );
			$expect( false === get_option( $record ) && get_option( $widget_key ) === $instances, 'Both providers consumed their own records without touching settings.' );
			$expect( ! isset( $read()['sidebar-siteorigin_panels-post-888'] ), 'Filtered virtual areas must never enter the option.' );
		}
	}

	$capture();
	$drop( array( $slot, $parked ) );
	$trimmed = $read();
	$pending = get_option( $record );
	$veto    = static function ( $new, $old ) {
		return $old;
	};
	add_filter( 'pre_update_option_sidebars_widgets', $veto, 10, 2 );
	try {
		$return();
		$expect( $trimmed === $read() && $pending === get_option( $record ), 'A refused sidebar update cannot consume recovery information.' );
	} finally {
		remove_filter( 'pre_update_option_sidebars_widgets', $veto );
	}
	$return();
	$expect( $baseline === $read() && false === get_option( $record ), 'A later successful restore clears the record.' );

	// Deliberate changes to an area always win, even when a different area is recoverable.
	foreach ( array( 'remove', 'add', 'reorder', 'clear', 'header', 'inactive', 'changed', 'deleted', 'theme', 'shape', 'unregistered' ) as $case ) {
		wp_set_sidebars_widgets( $baseline );
		update_option( $widget_key, $instances );
		$capture();
		$drop( array( $slot, $parked ) );
		$values = $read();
		switch ( $case ) {
			case 'remove':
				array_pop( $values[ $area ] );
				break;
			case 'add':
				$values[ $area ][] = 'block-101';
				break;
			case 'reorder':
				$values[ $area ] = array_reverse( $values[ $area ] );
				break;
			case 'clear':
				$values[ $area ] = array();
				break;
			case 'header':
				$values[ $second ][] = $slot;
				break;
			case 'inactive':
				$values[ $inactive ][] = $slot;
				break;
			case 'changed':
				$edited                      = $instances;
				$edited[54001]['builder_id'] = 'different';
				update_option( $widget_key, $edited );
				break;
			case 'deleted':
				$edited = $instances;
				unset( $edited[54001] );
				update_option( $widget_key, $edited );
				break;
			case 'theme':
				$stale             = get_option( $record );
				$stale['theme'][2] = 'previous-theme';
				update_option( $record, $stale );
				break;
			case 'shape':
				$stale                            = get_option( $record );
				$stale['areas'][ $area ]['order'] = array( $slot, $slot );
				update_option( $record, $stale );
				break;
			case 'unregistered':
				unregister_sidebar( $area );
				break;
		}
		wp_set_sidebars_widgets( $values );
		$return();
		if ( ! in_array( $case, array( 'theme', 'inactive' ), true ) ) {
			$values[ $inactive ] = $baseline[ $inactive ];
		}
		$expect( $values === $read(), 'Retain the user decision or invalid state for ' . $case );
		$expect( false === get_option( $record ), 'A skipped recovery is never retried on an unrelated toggle.' );
	}

	register_sidebar(
		array(
			'id'   => $area,
			'name' => $area,
		)
	);
	update_option( $widget_key, $instances );
	wp_set_sidebars_widgets( $baseline );
	$settings                    = (array) $original[ Settings::OPTION ];
	$settings['bundled-widgets'] = true;
	update_option( Settings::OPTION, $settings );
	$settings['bundled-widgets'] = false;
	update_option( Settings::OPTION, $settings );
	$expect( array( $other ) === array_keys( get_option( $record )['areas'][ $area ]['pending'] ), 'The original widget checkbox does not claim the always-available Layout widget.' );
	$drop( array( $other ) );
	$settings['responsive'] = empty( $settings['responsive'] );
	update_option( Settings::OPTION, $settings );
	$expect( ! in_array( $other, $read()[ $area ], true ), 'Unrelated settings cannot re-enable an old widget.' );
	$settings['bundled-widgets'] = true;
	update_option( Settings::OPTION, $settings );
	$expect( $baseline === $read() && false === get_option( $record ), 'Re-enabling the original widget family restores its existing positions.' );

	$wrong                       = $baseline;
	$wrong[ $second ][]          = $slot;
	$wrong[ $area ][]            = 'sow-third-party-987';
	$wrong['orphaned_widgets_2'] = array( $other );
	wp_set_sidebars_widgets( $wrong );
	SidebarRecovery::change( array( $layout, $button ), array() );
	$expect( array( $inactive ) === array_keys( get_option( $record )['areas'] ), 'Do not recreate duplicate, unknown or orphaned placements.' );
	$return();
	$expect( $wrong === $read(), 'The duplicate fixture remains unchanged.' );
} finally {
	remove_filter( 'sidebars_widgets', $fake, 90 );
	remove_action( 'update_option_sidebars_widgets', $observe );
	unregister_sidebar( $area );
	unregister_sidebar( $second );
	unset( $GLOBALS['wp_registered_widgets'][ $slot ], $GLOBALS['wp_registered_widgets'][ $parked ], $GLOBALS['wp_registered_widgets'][ $other ] );
	foreach ( array_reverse( $keys ) as $key ) {
		if ( null === $original[ $key ] ) {
			delete_option( $key );
		} else {
			update_option( $key, $original[ $key ] );
		}
	}
	list( $GLOBALS['sidebars_widgets'], $GLOBALS['_wp_sidebars_widgets'] ) = $globals;
}
WP_CLI::success( "$checks widget area recovery checks passed." );
