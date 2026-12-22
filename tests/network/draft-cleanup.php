<?php
/** A rejected conversion must discard its own draft on the correct site. */
use SiteOrigin\Panels\Conversion;

return static function ( int $source, int $first, int $second, callable $visit, callable $expect ) {
	$cases = array(
		'pre_delete_post',
		'before_delete_post',
		'delete_post_meta',
		'deleted_post_meta',
		'delete_post',
		'deleted_post',
		'clean_post_cache',
		'after_delete_post',
		'veto',
	);
	foreach ( $cases as $case ) {
		$target     = 0;
		$neighbor   = 0;
		$reject     = false;
		$ran        = false;
		$otherTitle = 'Separate draft ' . wp_generate_uuid4();
		$links      = static function ( $mid, $id, $key, $value ) use ( $source, $second, $otherTitle, $visit, &$target, &$neighbor ) {
			if ( $key !== '_so_converted_from' || (int) $value !== $source || $target ) {
				return;
			}
			$target   = (int) $id;
			$neighbor = $visit(
				$second,
				static function () use ( $target, $otherTitle ) {
					if ( get_post( $target ) ) {
						return 0;
					}
					return wp_insert_post(
						array(
							'import_id'   => $target,
							'post_type'   => 'page',
							'post_status' => 'draft',
							'post_title'  => $otherTitle,
							'meta_input'  => array( 'so_draft_example' => $otherTitle ),
						)
					);
				}
			);
		};
		$guard      = static function ( $data, $input ) use ( &$target, &$reject ) {
			if ( $target && (int) ( $input['ID'] ?? 0 ) === $target ) {
				$reject              = true;
				$data['post_status'] = 'pending';
			}
			return $data;
		};
		$started    = false;
		$begin      = static function ( $decision, $post ) use ( &$target, &$started ) {
			if ( $target && $post->ID === $target ) {
				$started = true;
			}
			return $decision;
		};
		$hook       = $case === 'veto' ? 'pre_delete_post' : $case;
		$listener   = static function ( $item, $object = null, $key = null ) use ( $case, $hook, $second, &$target, &$neighbor, &$ran, &$started ) {
			if ( $ran || ! $started || ! $target || $target !== $neighbor ) {
				return $item;
			}
			if ( $hook === 'pre_delete_post' ) {
				$id = $object->ID;
			} elseif ( $hook === 'delete_post_meta' || $hook === 'deleted_post_meta' ) {
				if ( $key !== '_so_converted_from' ) {
					return $item;
				}
				$id = $object;
			} else {
				$id = $item;
			}
			if ( (int) $id === $target ) {
				$ran = true;
				if ( $case === 'veto' ) {
					return $object;
				}
				switch_to_blog( $second );
			}
			return $item;
		};
		$stack      = $GLOBALS['_wp_switched_stack'];
		$hooks      = $GLOBALS['wp_current_filter'];
		add_action( 'added_post_meta', $links, 10, 4 );
		add_filter( 'wp_insert_post_data', $guard, 80, 2 );
		add_filter( 'pre_delete_post', $begin, 1, 2 );
		add_filter( $hook, $listener, 50, 3 );
		try {
			$result = Conversion::run( $source, 'builder' );
			$expect( $reject && $ran && $target === $neighbor, "Run the cleanup listener on matching draft IDs at $case." );
			$expect( is_wp_error( $result ), "A rejected draft was accepted at $case." );
			$expect( $first === get_current_blog_id() && $stack === $GLOBALS['_wp_switched_stack'] && $hooks === $GLOBALS['wp_current_filter'], "Leave the caller on its own site after $case." );
			clean_post_cache( $target );
			if ( $case === 'veto' ) {
				$expect( $result->get_error_code() === 'so_conversion_cleanup' && get_post_status( $target ) === 'draft', 'Report a refused deletion without overriding it.' );
			} else {
				$expect( ! get_post( $target ) && ! metadata_exists( 'post', $target, '_so_converted_from' ), "The temporary draft and link were left behind at $case." );
			}
			$untouched = $visit(
				$second,
				static function () use ( $neighbor, $otherTitle ) {
					clean_post_cache( $neighbor );
					return get_post_field( 'post_title', $neighbor, 'raw' ) === $otherTitle && get_post_meta( $neighbor, 'so_draft_example', true ) === $otherTitle;
				}
			);
			$expect( $untouched, "Leave the neighboring draft and metadata alone at $case." );
		} finally {
			remove_filter( $hook, $listener, 50 );
			remove_filter( 'pre_delete_post', $begin, 1 );
			remove_filter( 'wp_insert_post_data', $guard, 80 );
			remove_action( 'added_post_meta', $links );
			while ( ms_is_switched() ) {
				restore_current_blog();
			}
			if ( $target && $target !== $source && get_post( $target ) ) {
				wp_delete_post( $target, true );
			}
			if ( $neighbor ) {
				$visit(
					$second,
					static function () use ( $neighbor, $otherTitle ) {
						if ( get_post_field( 'post_title', $neighbor, 'raw' ) === $otherTitle ) {
							wp_delete_post( $neighbor, true );
						}
					}
				);
			}
		}
	}
};
