<?php
/** The same saved Layout and the same sidebar on two disposable sites. */
use SiteOrigin\Panels\Rollback;

return static function ( int $id, int $first, int $second, int $editor, string $raw, callable $visit, callable $expect ) {
	$admin  = get_current_user_id();
	$sites  = array( $first, $second );
	$prior  = array();
	$areas  = array(
		2              => array( 'content' => $raw ),
		'_multiwidget' => 1,
	);
	$read   = static function () use ( $id ) {
		global $wpdb;
		clean_post_cache( $id );
		wp_cache_delete( $id, 'post_meta' );
		$values = array(
			'post'     => get_post_field( 'post_content', $id, 'raw' ),
			'snapshot' => get_post_meta( $id, Rollback::BACKUP, true ),
			'history'  => count( wp_get_post_revisions( $id ) ),
		);
		foreach ( array( 'widget_block', Rollback::AREAS ) as $name ) {
			$values[ $name ] = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		}
		return $values;
	};
	$events = array(
		'metadata'         => 'add_post_metadata',
		'before'           => 'add_post_meta',
		'after'            => 'added_post_meta',
		'revision'         => 'wp_revisions_to_keep',
		'insert'           => 'wp_insert_post_data',
		'cache'            => 'clean_post_cache',
		'finished'         => 'siteorigin_panels_rollback_applied',
		'area-before'      => 'add_option',
		'area-after'       => 'added_option',
		'area-saved'       => 'updated_option',
		'restore-revision' => 'wp_revisions_to_keep',
		'restore-insert'   => 'wp_insert_post_data',
		'restore-cache'    => 'clean_post_cache',
		'restore-finished' => 'deleted_post_meta',
		'area-restore'     => 'deleted_option',
	);
	try {
		foreach ( $sites as $blog ) {
			$visit(
				$blog,
				static function () use ( $blog, $areas, &$prior, $expect ) {
					$expect( ! Rollback::saved( 0 ), 'Use a disposable network without outstanding widget restores.' );
					$prior[ $blog ] = get_option( 'widget_block', null );
					update_option( 'widget_block', $areas );
				}
			);
		}
		foreach ( array( 'visit', 'pop', 'account', 'balanced' ) as $change ) {
			$home  = 'pop' === $change ? $second : $first;
			$other = $first === $home ? $second : $first;
			foreach ( $events as $step => $hook ) {
				$target    = strpos( $step, 'area-' ) === 0 ? 0 : $id;
				$restore   = strpos( $step, 'restore' ) !== false;
				$committed = 'balanced' === $change || in_array( $step, array( 'cache', 'finished', 'area-saved', 'restore-cache', 'restore-finished', 'area-restore' ), true );
				$label     = "$change during $step";
				foreach ( $sites as $blog ) {
					$visit(
						$blog,
						static function () use ( $id, $target, $restore, $expect ) {
							if ( Rollback::saved( $target ) !== $restore ) {
								$plan = Rollback::inspect( $target, ! $restore );
								$expect( ! is_wp_error( $plan ) && Rollback::apply( $target, ! $restore, $plan['token'] ) === 1, 'Prepare the original and its neighbor.' );
							}
							foreach ( wp_get_post_revisions( $id ) as $revision ) {
								wp_delete_post_revision( $revision->ID );
							}
						}
					);
				}
				if ( $home !== $first ) {
					switch_to_blog( $home );
				}
				$original = $read();
				$neighbor = $visit( $other, $read );
				$plan     = Rollback::inspect( $target, $restore );
				$path     = $GLOBALS['_wp_switched_stack'];
				$hooks    = $GLOBALS['wp_current_filter'];
				$ran      = false;
				$listener = static function ( $value, $fields = null ) use ( &$ran, $change, $other, $editor, $hook, $id ) {
					if ( $ran || ( $hook === 'clean_post_cache' && (int) $value !== $id ) ||
						( $hook === 'wp_insert_post_data' && ( $fields['post_type'] ?? '' ) !== 'revision' ) ||
						( in_array( $hook, array( 'add_option', 'added_option', 'deleted_option' ), true ) && $value !== Rollback::AREAS ) ||
						( $hook === 'updated_option' && $value !== 'widget_block' ) ) {
						return $value;
					}
					$ran = true;
					if ( $change === 'pop' ) {
						restore_current_blog();
					} elseif ( $change === 'account' ) {
						wp_set_current_user( $editor );
					} else {
						switch_to_blog( $other );
						if ( $change === 'balanced' ) {
							restore_current_blog();
						}
					}
					return $value;
				};
				add_filter( $hook, $listener, 15, 2 );
				try {
					$result = Rollback::apply( $target, $restore, $plan['token'] );
					$expect( $ran && ( $committed ? $result === 1 : is_wp_error( $result ) ), "Incorrect result for $label." );
					$expect( $home === get_current_blog_id() && $path === $GLOBALS['_wp_switched_stack'] && $hooks === $GLOBALS['wp_current_filter'], "Scope for $label." );
					$expect( get_current_user_id() === ( 'account' === $change ? $editor : $admin ), "Changed account for $label." );
				} finally {
					remove_filter( $hook, $listener, 15 );
					wp_set_current_user( $admin );
					while ( ms_is_switched() ) {
						restore_current_blog();
					}
				}
				$after = $visit( $home, $read );
				unset( $original['history'], $after['history'] );
				$expect( $visit( $other, $read ) === $neighbor, "Neighbor changed for $label." );
				$expect( $committed ? $after !== $original : $after === $original, "Source changed unexpectedly for $label." );
				$saved = $visit(
					$home,
					static function () use ( $target ) {
						return Rollback::saved( $target );
					}
				);
				$expect( $saved === ( $committed ? ! $restore : $restore ), "Lost the correct copy for $label." );
			}
		}
	} finally {
		foreach ( $prior as $blog => $old ) {
			$visit(
				$blog,
				static function () use ( $old, $id ) {
					if ( Rollback::saved( $id ) ) {
						$plan = Rollback::inspect( $id, true );
						if ( ! is_wp_error( $plan ) ) {
							Rollback::apply( $id, true, $plan['token'] );
						}
					}
					if ( $old === null ) {
						delete_option( 'widget_block' );
					} else {
						update_option( 'widget_block', $old );
					}
					delete_option( Rollback::AREAS );
				}
			);
		}
	}
};
