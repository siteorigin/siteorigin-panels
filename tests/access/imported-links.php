<?php
/** Check a page that stores both Classic metadata and a Layout block. */
use SiteOrigin\Panels\ImportedMedia;

return static function ( callable $expect, callable $insert, callable $block, array &$ids, string $before, string $after ) {
	$start = count( $ids );
	try {
		$old    = $insert( 'An unrelated page on this site' );
		$value  = 'post: ' . $old;
		$layout = array(
			'grids'      => array( array( 'cells' => 1 ) ),
			'grid_cells' => array(
				array(
					'grid'   => 0,
					'weight' => 1,
				),
			),
			'widgets'    => array(
				array(
					'text'        => $value,
					'url'         => $value,
					'panels_info' => array(
						'class' => 'SiteOrigin_Widget_Button_Widget',
						'grid'  => 0,
						'cell'  => 0,
					),
				),
			),
		);
		$item   = array(
			'post_id'   => $old,
			'post_type' => 'page',
		);
		$fields = array(
			'import_id'   => $old,
			'post_author' => get_current_user_id(),
			'post_status' => 'publish',
			'post_type'   => 'page',
		);
		foreach ( array( 'mapped', 'duplicate', 'draft', 'updated', 'audience' ) as $case ) {
			ImportedMedia::register();
			$host = $insert( $before . $block( $layout ) . $after );
			add_post_meta( $host, 'panels_data', wp_slash( $layout ) );
			do_action( 'import_post_meta', $host, 'panels_data', $layout );
			$body = get_post_field( 'post_content', $host, 'raw' );
			$new  = wp_insert_post( $fields + array( 'post_title' => wp_generate_uuid4() ), true );
			$expect( ! is_wp_error( $new ) && $new && $new !== $old, 'Create a new destination for ' . $case . '.' );
			$ids[] = $new;
			do_action( 'wp_import_insert_post', $new, $old, $fields, $item );
			apply_filters( 'wp_import_post_meta', array(), $new, $item );
			$expected = $layout;
			if ( 'duplicate' === $case ) {
				apply_filters( 'wp_import_post_meta', array(), $old, $item );
			} elseif ( 'draft' === $case ) {
				wp_update_post(
					array(
						'ID'          => $new,
						'post_status' => 'draft',
					)
				);
			} elseif ( 'updated' === $case ) {
				$expected['widgets'][0]['text'] = 'Changed during import';
				update_post_meta( $host, 'panels_data', wp_slash( $expected ) );
			} elseif ( 'mapped' === $case ) {
				$expected['widgets'][0]['url'] = 'post: ' . $new;
			}

			// Premium can update the destination's rules while the host is being saved.
			$changed  = false;
			$restrict = static function ( $id ) use ( $host, $new, $case, &$changed ) {
				if ( $host === (int) $id && 'audience' === $case && ! $changed ) {
					$changed = true;
					update_post_meta(
						$new,
						'siteorigin_premium_meta',
						array(
							'toggle_visibility' => array(
								'action' => 'disable_logged_out',
								'target' => 'content',
							),
						)
					);
				}
			};
			add_action( 'pre_post_update', $restrict );
			try {
				do_action( 'import_end' );
			} finally {
				remove_action( 'pre_post_update', $restrict );
			}
			$expect( ( 'audience' === $case ) === $changed, 'Exercise a late change to the destination.' );
			wp_cache_delete( $host, 'posts' );
			wp_cache_delete( $host, 'post_meta' );
			$expect( $expected === get_post_meta( $host, 'panels_data', true ), 'Keep the expected Classic selection and label for ' . $case . '.' );
			$saved = get_post_field( 'post_content', $host, 'raw' );
			if ( 'mapped' === $case ) {
				$button = parse_blocks( $saved )[1]['attrs']['panelsData']['widgets'][0];
				$expect( $value === $button['text'] && $expected['widgets'][0]['url'] === $button['url'], 'Map only the Link control in the Layout block.' );
				$expect( 0 === strpos( $saved, $before ) && substr( $saved, -strlen( $after ) ) === $after, 'Keep adjacent paragraphs byte-for-byte.' );
			} else {
				$expect( $saved === $body, 'Keep the earlier block copy for ' . $case . '.' );
			}
		}
	} finally {
		foreach ( array_splice( $ids, $start ) as $id ) {
			wp_delete_post( $id, true );
		}
	}
};
