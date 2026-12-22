<?php
/**
 * Both sites have the same page ID. Cold reads distinguish changes to the
 * actual stored data from a stale cache after an interrupted site switch.
 */
use SiteOrigin\Panels\Conversion;
use SiteOrigin\Panels\Documents;

return static function ( int $id, int $first, int $second, int $editor, callable $visit, callable $expect ) {
	$admin  = get_current_user_id();
	$read   = static function () use ( $id ) {
		global $wpdb;
		clean_post_cache( $id );
		wp_cache_delete( $id, 'post_meta' );
		$post = get_post( $id );
		return array(
			'document'  => Documents::read( $id ),
			'backup'    => get_post_meta( $id, Documents::BACKUP, true ),
			'post'      => array( $post->post_title, $post->post_name, $post->post_status, $post->post_author, $post->post_password ),
			'pages'     => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'page'" ),
			'revisions' => (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'revision'", $id )
			),
		);
	};
	$events = array(
		'provider'        => 'siteorigin_panels_widget_object',
		'copy'            => 'siteorigin_panels_portable_widget',
		'backup-input'    => 'update_post_metadata',
		'backup-before'   => 'update_post_meta',
		'backup-after'    => 'updated_post_meta',
		'backup-legacy'   => 'update_postmeta',
		'revision-count'  => 'wp_revisions_to_keep',
		'revision-start'  => 'wp_insert_post_empty_content',
		'revision-fields' => 'wp_insert_post_data',
		'revision-done'   => '_wp_put_post_revision',
		'layout-select'   => 'update_post_metadata',
		'layout-add'      => 'add_post_metadata',
		'layout-before'   => 'add_post_meta',
		'layout-after'    => 'added_post_meta',
		'method'          => 'siteorigin_panels_copy_content_update_method',
		'empty'           => 'wp_insert_post_empty_content',
		'fields'          => 'wp_insert_post_data',
		'update'          => 'pre_post_update',
		'draft-start'     => 'wp_insert_post_empty_content',
		'draft-fields'    => 'wp_insert_post_data',
		'draft-inserted'  => 'wp_after_insert_post',
		'draft-link'      => 'added_post_meta',
		'draft-method'    => 'siteorigin_panels_copy_content_update_method',
	);
	foreach ( array( $first, $second ) as $site ) {
		$visit(
			$site,
			static function () use ( $id, $site ) {
				update_post_meta( $id, Documents::BACKUP, array( 'prior' => $site ) );
			}
		);
	}
	foreach ( array( 'visit', 'nested', 'pop', 'account' ) as $change ) {
		$home  = 'pop' === $change ? $second : $first;
		$other = $first === $home ? $second : $first;
		foreach ( $events as $step => $hook ) {
			$label = "$change at $step";
			if ( $home !== $first ) {
				switch_to_blog( $home );
			}
			if ( strpos( $step, 'revision-' ) === 0 ) {
				// Force a pre-write revision on this disposable page.
				foreach ( wp_get_post_revisions( $id ) as $revision ) {
					wp_delete_post_revision( $revision->ID );
				}
			}
			$original = $read();
			$neighbor = $visit( $other, $read );
			$stack    = $GLOBALS['_wp_switched_stack'];
			$hooks    = $GLOBALS['wp_current_filter'];
			$ran      = false;
			$listener = static function ( $value, $object = null, $key = null ) use ( &$ran, $id, $step, $change, $other, $editor ) {
				if ( $ran ) {
					return $value;
				}
				if ( strpos( $step, 'backup-' ) === 0 && ( (int) $object !== $id || $key !== Documents::BACKUP ) ) {
					return $value;
				}
				if ( strpos( $step, 'layout-' ) === 0 ) {
					$ours = $step === 'layout-before' ? (int) $value === $id && $object === 'panels_data' : (int) $object === $id && $key === 'panels_data';
					if ( ! $ours ) {
						return $value;
					}
				}
				if ( in_array( $step, array( 'empty', 'fields' ), true ) && (int) ( $object['ID'] ?? 0 ) !== $id ) {
					return $value;
				}
				if ( $step === 'update' && (int) $value !== $id ) {
					return $value;
				}
				if ( in_array( $step, array( 'revision-start', 'revision-fields' ), true ) &&
					( ( $object['post_type'] ?? '' ) !== 'revision' || (int) ( $object['post_parent'] ?? 0 ) !== $id ) ) {
					return $value;
				}
				if ( in_array( $step, array( 'draft-start', 'draft-fields' ), true ) &&
					( ( $object['post_type'] ?? '' ) !== 'page' || ! empty( $object['ID'] ) ) ) {
					return $value;
				}
				if ( $step === 'draft-inserted' && ( ! $object instanceof WP_Post || $object->post_type !== 'page' || $key ) ) {
					return $value;
				}
				if ( $step === 'draft-link' && $key !== '_so_converted_from' ) {
					return $value;
				}
				$ran = true;
				if ( $change === 'account' ) {
					wp_set_current_user( $editor );
				} elseif ( $change === 'pop' ) {
					restore_current_blog();
				} else {
					switch_to_blog( $other );
					if ( $change === 'nested' ) {
						switch_to_blog( $other );
					}
				}
				return $value;
			};
			add_filter( $hook, $listener, 15, 3 );
			try {
				$result = Conversion::run( $id, 'builder', strpos( $step, 'draft-' ) !== 0 );
				$expect( $ran && is_wp_error( $result ), "Conversion should stop for $label." );
				$expect( get_current_blog_id() === $home && $stack === $GLOBALS['_wp_switched_stack'], "Site stack for $label." );
				$expect( get_current_user_id() === ( $change === 'account' ? $editor : $admin ), "Do not elevate the account for $label." );
				$expect( $hooks === $GLOBALS['wp_current_filter'], "Unbalanced WordPress filters for $label." );
			} finally {
				remove_filter( $hook, $listener, 15 );
				wp_set_current_user( $admin );
				while ( ms_is_switched() ) {
					restore_current_blog();
				}
			}
			$after = $visit( $home, $read );
			// An extra revision of the unchanged source on its own site is valid.
			unset( $original['revisions'], $after['revisions'] );
			$expect( $original === $after, "Source and earlier backup for $label." );
			$expect( $neighbor === $visit( $other, $read ), "Neighboring page, drafts and revisions for $label." );
		}
	}

	// Events Manager avoids a second publication. By the time a cache listener
	// runs, the body has already been committed on the source blog.
	foreach ( array( 'clean_object_term_cache', 'clean_post_cache', 'clean_page_cache' ) as $hook ) {
		$original  = $read();
		$neighbor  = $visit( $second, $read );
		$requested = false;
		$ran       = false;
		$select    = static function ( $method, $post, $target ) use ( &$requested, $id ) {
			if ( $target === $id ) {
				$requested = true;
				return 'direct_db';
			}
			return $method;
		};
		$listener  = static function ( $target ) use ( &$requested, &$ran, $id, $second ) {
			if ( $requested && ! $ran && in_array( $id, (array) $target, true ) ) {
				$ran = true;
				switch_to_blog( $second );
			}
		};
		add_filter( 'siteorigin_panels_copy_content_update_method', $select, 15, 3 );
		add_action( $hook, $listener );
		try {
			$result = Conversion::run( $id, 'builder', true );
			$expect( $requested && $ran, "Visit the neighboring site at $hook." );
			$expect( $result === $id, "Keep the completed event change at $hook." );
			$expect( get_current_blog_id() === $first && ! ms_is_switched(), "Restore the correct site at $hook." );
		} finally {
			remove_action( $hook, $listener );
			remove_filter( 'siteorigin_panels_copy_content_update_method', $select, 15 );
			while ( ms_is_switched() ) {
				restore_current_blog();
			}
		}
		$expect( $neighbor === $visit( $second, $read ), "Leave the neighbor and its revisions intact at $hook." );
		$expect( ! empty( Documents::read( $id )['layout'] ), "Retain the layout on the correct site at $hook." );
		$expect( Documents::restore( $id ) === $id, "Restore the original after $hook." );
		$expect( Documents::read( $id ) === $original['document'], "Recover the original content after $hook." );
	}

	// An extension may legitimately save on a different site and return.
	$nested   = static function ( $method ) use ( $visit, $second, $id ) {
		$visit(
			$second,
			static function () use ( $id ) {
				update_post_meta( $id, 'so_nested_example', 'Other harbor' );
			}
		);
		return $method;
	};
	$finished = false;
	$away     = static function ( $target, $source ) use ( $id, $second, &$finished ) {
		if ( $target === $id && $source === $id ) {
			$finished = true;
			switch_to_blog( $second );
		}
	};
	add_filter( 'siteorigin_panels_copy_content_update_method', $nested );
	add_action( 'siteorigin_panels_converted', $away, 10, 2 );
	try {
		$expect( Conversion::run( $id, 'builder', true ) === $id, 'A balanced visit keeps the conversion available.' );
		$expect( $finished && ! ms_is_switched() && get_current_blog_id() === $first, 'Return to the original site after notifying a listener of the completed conversion.' );
	} finally {
		remove_filter( 'siteorigin_panels_copy_content_update_method', $nested );
		remove_action( 'siteorigin_panels_converted', $away, 10 );
		while ( ms_is_switched() ) {
			restore_current_blog();
		}
	}
	$expect(
		$visit(
			$second,
			static function () use ( $id ) {
				return get_post_meta( $id, 'so_nested_example', true );
			}
		) === 'Other harbor' && ! metadata_exists( 'post', $id, 'so_nested_example' ),
		'Allow the intended, independent metadata write on the second site.'
	);
	$expect( Documents::restore( $id ) === $id, 'Restore the converted page.' );
	foreach ( array( $first, $second ) as $site ) {
		$visit(
			$site,
			static function () use ( $id ) {
				delete_post_meta( $id, Documents::BACKUP );
			}
		);
	}
};
