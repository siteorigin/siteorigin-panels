<?php
/** A WordPress export carries attachment numbers from a different database. */
use SiteOrigin\Panels\ImportedMedia;
use SiteOrigin\Panels\ImportLinks;

return static function ( callable $expect, callable $insert, callable $block, array &$ids, string $before, string $after ) {
	$remote = 'https://old.example/branch/pier.jpg';
	$early  = 'https://new.example/pier.jpg';
	$local  = 'https://new.example/uploads/pier-1.jpg';
	$record = array(
		'body'      => $before . $early . $after,
		'rewritten' => array( $remote => $early ),
	);
	$paths  = array( $remote => $local );
	$expect( ImportLinks::mentioned( array( $remote ), $record ), 'Recognize an adjacent native image after WordPress changes the site address.' );
	$expect( ImportLinks::matches( $before . $local . $after, $record, $paths ), 'Accept the exact final attachment address.' );
	$expect( ! ImportLinks::matches( $before . $local . 'new edit' . $after, $record, $paths ), 'A successful URL substitution cannot explain an independent edit.' );
	$expect( ! ImportLinks::matches( $before . $local . $after, $record, array() ), 'Never assume an unknown destination.' );

	$changes              = array(
		11 => 13,
		13 => 17,
	);
	$photo                = array( 'style' => array( 'background_image_attachment' => '11' ) );
	$widget               = static function ( $class, $values ) use ( $photo ) {
		return $values + array(
			'panels_info' => $photo + array(
				'class' => $class,
				'grid'  => 0,
				'cell'  => 0,
			),
		);
	};
	$layout               = array(
		'grids'      => array( $photo + array( 'cells' => 1 ) ),
		'grid_cells' => array(
			$photo + array(
				'grid'   => 0,
				'weight' => 1,
			),
		),
		'widgets'    => array(
			$widget(
				'WP_Widget_Text',
				array(
					'text'  => '11',
					'title' => 'Photo 13',
				)
			),
		),
	);
	$sample               = $layout;
	$sample['widgets'][3] = $widget(
		'WP_Widget_Media_Gallery',
		array(
			'ids' => array(
				'11',
				4 => 13,
				6 => 23,
			),
		)
	);
	$sample['widgets'][7] = $widget(
		'Other_Photo',
		array(
			'image'         => 11,
			'attachment_id' => 13,
		)
	);
	foreach ( array( 'Image', 'Audio', 'Video' ) as $name ) {
		$sample['widgets'][] = $widget( 'WP_Widget_Media_' . $name, array( 'attachment_id' => 11 ) );
	}
	$sample['widgets'][] = $widget( 'SiteOrigin_Widget_Image_Widget', array( 'image' => '13' ) );
	$mapped              = ImportedMedia::layout( $sample, $changes );
	$expect( $mapped['grids'][0]['style']['background_image_attachment'] === '13', 'Map a row once even when the target is a second source.' );
	$expect( $mapped['grid_cells'][0]['style']['background_image_attachment'] === '13', 'Map cell background selections.' );
	$expect( $mapped['widgets'][0]['panels_info']['style']['background_image_attachment'] === '13', 'Map widget background selections.' );
	$expect( $mapped['widgets'][0]['text'] === '11' && $mapped['widgets'][0]['title'] === 'Photo 13', 'Preserve numeric labels.' );
	$expect(
		$mapped['widgets'][3]['ids'] === array(
			'13',
			4 => 17,
			6 => 23,
		),
		'Preserve gallery keys, ID types and absent mappings.'
	);
	$expect( 11 === $mapped['widgets'][7]['image'] && 13 === $mapped['widgets'][7]['attachment_id'], 'Do not infer the fields of an unrelated widget.' );
	foreach ( array( 8, 9, 10 ) as $index ) {
		$expect( $mapped['widgets'][ $index ]['attachment_id'] === 13, 'Remap a core media widget.' );
	}
	$expect( '17' === $mapped['widgets'][11]['image'], 'Support an Image instance between Bundle updates.' );
	$sample['vendor']        = array(
		'zero'  => (object) array( 0 => '11' ),
		'empty' => new stdClass(),
	);
	$original                = wp_json_encode( wp_json_encode( $sample ) );
	$container               = $layout;
	$container['widgets'][0] = array(
		'info'        => array( 'class' => '\SiteOrigin_Panels_Widgets_Layout' ),
		'panels_data' => $original,
	);
	$result                  = ImportedMedia::layout( $container, $changes );
	$inner                   = json_decode( json_decode( $result['widgets'][0]['panels_data'] ) );
	$expect( '13' === $inner->grids[0]->style->background_image_attachment, 'Follow a twice-encoded inner builder with historical placement.' );
	$expect( is_object( $inner->vendor->zero ) && is_object( $inner->vendor->empty ), 'Retain JSON objects on a changed branch.' );
	$expect(
		$container === ImportedMedia::layout(
			$container,
			array(
				11 => 11,
				13 => 0,
			)
		),
		'An unavailable mapping leaves the original bytes intact.'
	);

	$start       = count( $ids );
	$operator    = get_current_user_id();
	$attachments = array();
	$makeFile    = static function ( $name ) use ( &$attachments, $expect ) {
		$id = wp_insert_attachment(
			array(
				'post_mime_type' => 'image/png',
				'post_title'     => $name,
				'post_status'    => 'inherit',
				'guid'           => home_url( '/' . $name . '.png' ),
			),
			false,
			0,
			true
		);
		$expect( is_int( $id ) && $id > 0, 'Create a local attachment.' );
		$attachments[] = $id;
		return $id;
	};
	$classic     = static function ( $post, $data ) {
		add_post_meta( $post, 'panels_data', wp_slash( $data ) );
		do_action( 'import_post_meta', $post, 'panels_data', $data );
	};
	$match       = static function ( $source, $target ) use ( $expect ) {
		$entry = array(
			'post_type' => 'attachment',
			'post_id'   => (string) $source,
		);
		$expect( array() === apply_filters( 'wp_import_post_meta', array(), $target, $entry ), 'Leave native importer metadata intact.' );
	};
	$read        = static function ( $post ) {
		return get_post_meta( $post, 'panels_data', true )['grids'][0]['style']['background_image_attachment'];
	};
	try {
		$old = $makeFile( 'first-bay' );
		$layout['grids'][0]['style']['background_image_attachment'] = (string) $old;
		$already = $insert( 'Existing page' );
		ImportedMedia::register();
		$classic( $already, $layout );
		$plain = $insert( 'Manual copy' );
		$classic( $plain, $layout );
		$change = $insert( 'Independent edit' );
		$classic( $change, $layout );
		$later                        = $layout;
		$later['widgets'][0]['title'] = 'After the import started';
		update_post_meta( $change, 'panels_data', wp_slash( $later ) );
		$content   = $before . $block( $layout ) . $after;
		$gutenberg = $insert( $content );
		$updated   = $insert( $content );
		wp_update_post(
			wp_slash(
				array(
					'ID'           => $updated,
					'post_content' => $before . $after,
				)
			)
		);
		$new = $makeFile( 'second-bay' );
		$match( $old, $new );
		$spare = $makeFile( 'unrelated-bay' );
		$match( $spare + 900000, $spare );
		wp_cache_delete( $spare, 'posts' );
		do_action( 'import_end' );
		$expect( false === wp_cache_get( $spare, 'posts' ), 'Do not load unrelated files while mapping these pages.' );
		$expect( (string) $old === $read( $already ), 'Never update a page reused by the importer.' );
		$expect( (string) $new === $read( $plain ), 'An attachment imported later updates its Classic reference.' );
		$expect( 'Manual copy' === get_post_field( 'post_content', $plain, 'raw' ), 'An attachment change leaves an independent copy intact.' );
		$expect( $later === get_post_meta( $change, 'panels_data', true ), 'Honor another Classic edit completed after insert.' );
		$saved  = get_post_field( 'post_content', $gutenberg, 'raw' );
		$blocks = parse_blocks( $saved );
		$expect( (string) $new === $blocks[1]['attrs']['panelsData']['grids'][0]['style']['background_image_attachment'], 'Refresh an imported Layout block.' );
		$expect( 0 === strpos( $saved, $before ) && substr( $saved, -strlen( $after ) ) === $after, 'Do not reserialize surrounding paragraphs.' );
		$expect( $before . $after === get_post_field( 'post_content', $updated, 'raw' ), 'Honor a later block edit.' );
		$expect( 'private' === get_post_status( $gutenberg ), 'Keep the original audience.' );
		$hiddenSource               = $layout;
		$hiddenSource['widgets'][0] = $widget( 'WP_Widget_Media_Image', array( 'attachment_id' => $old ) );
		ImportedMedia::register();
		$hiddenBlock = $insert( get_comment_delimited_block_content( 'core/group', array( 'metadata' => array( 'blockVisibility' => false ) ), $block( $hiddenSource ) ) );
		$match( $old, $new );
		do_action( 'import_end' );
		$filtered     = get_post_field( 'post_content', $hiddenBlock, 'raw' );
		$hiddenLayout = parse_blocks( $filtered )[0]['innerBlocks'][0]['attrs']['panelsData'];
		$expect( $new === $hiddenLayout['widgets'][0]['attachment_id'], 'A restricted layout must still have the right image if later revealed.' );
		$expect( (string) $new === $hiddenLayout['grids'][0]['style']['background_image_attachment'], 'Keep restricted backgrounds editable.' );
		$expect( false === strpos( $filtered, '<img ' ), 'An ID change must leave a hidden gallery private.' );
		// A second author or a provider can finish a save while core is
		// updating the original. Only our own provisional changes may unwind.
		foreach ( array( 'body', 'title', 'attachment', 'classic' ) as $case ) {
			ImportedMedia::register();
			$target = $insert( 'classic' === $case ? 'Independent copy' : $content );
			$classic( $target, $layout );
			$initial = get_post_field( 'post_content', $target, 'raw' );
			$match( $old, $new );
			$acted         = false;
			$intervene     = static function ( $id ) use ( $target, $case, &$acted ) {
				if ( (int) $id !== $target || $acted ) {
					return;
				}
				$acted = true;
				if ( 'body' === $case || 'title' === $case ) {
					$field = 'body' === $case ? 'post_content' : 'post_title';
					wp_update_post(
						array(
							'ID'   => $target,
							$field => 'A later edit',
						)
					);
				}
			};
			$classicChange = static function ( $meta, $id, $key ) use ( $target, $case, &$acted ) {
				if ( 'classic' === $case && (int) $id === $target && 'panels_data' === $key ) {
					$acted = true;
				}
			};
			$access        = static function ( $caps, $cap, $user, $args ) use ( &$acted, $case, $new ) {
				if ( $acted && in_array( $case, array( 'attachment', 'classic' ), true ) && 'read_post' === $cap && (int) ( $args[0] ?? 0 ) === $new ) {
					return array( 'do_not_allow' );
				}
				return $caps;
			};
			add_action( 'pre_post_update', $intervene );
			add_action( 'updated_post_meta', $classicChange, 10, 3 );
			add_filter( 'map_meta_cap', $access, 99, 4 );
			try {
				do_action( 'import_end' );
			} finally {
				remove_filter( 'map_meta_cap', $access, 99 );
				remove_action( 'updated_post_meta', $classicChange );
				remove_action( 'pre_post_update', $intervene );
			}
			wp_cache_delete( $target, 'posts' );
			wp_cache_delete( $target, 'post_meta' );
			$expect( $acted, 'Exercise a late change to ' . $case . '.' );
			$expect( get_post_field( 'post_content', $target, 'raw' ) === ( 'body' === $case ? 'A later edit' : $initial ), 'Keep the later body or leave the original copy alone for ' . $case . '.' );
			$expect( $read( $target ) === (string) $old, 'Unwind only the staged metadata for ' . $case . '.' );
			if ( 'title' === $case ) {
				$expect( 'A later edit' === get_post_field( 'post_title', $target, 'raw' ), 'Keep the title set by the newer save.' );
			}
		}
		// Reserve and release a local ID. The importer is free to use it again
		// after the post with the reference has already been processed.
		$free = $makeFile( 'reserved-bay' );
		$expect( wp_delete_attachment( $free, true ) instanceof WP_Post, 'Release a fixture attachment number.' );
		array_pop( $attachments );
		$pending            = $layout;
		$pending['widgets'] = array(
			$widget(
				'WP_Widget_Media_Gallery',
				array(
					'ids'  => array( $free ),
					'size' => 'full',
				)
			),
		);
		$pending['grids'][0]['style']['background_image_attachment'] = (string) $free;
		$source               = $before . $block( $pending ) . $after;
		$onlyStyle            = $pending;
		$onlyStyle['widgets'] = $layout['widgets'];
		ImportedMedia::register();
		$first     = $insert( $source );
		$hidden    = $insert( get_comment_delimited_block_content( 'core/group', array( 'metadata' => array( 'blockVisibility' => false ) ), $source ) );
		$unrelated = $insert( $block( $onlyStyle ) );
		$expect( false === strpos( get_post_field( 'post_content', $first, 'raw' ), '<img ' ), 'The early copy has no file yet.' );
		$image = wp_upload_bits( 'late-import-photo.png', null, file_get_contents( ABSPATH . WPINC . '/images/media/default.png' ) );
		$expect( ! $image['error'], 'Prepare the late image.' );
		$actual = wp_insert_attachment(
			array(
				'import_id'      => $free,
				'post_title'     => 'Late photo',
				'post_mime_type' => 'image/png',
				'post_status'    => 'inherit',
				'guid'           => $image['url'],
			),
			$image['file']
		);
		if ( ! $actual ) {
			wp_delete_file( $image['file'] );
			throw new RuntimeException( 'Unable to add the late photo.' );
		}
		$attachments[] = $actual;
		$expect( $actual === $free, 'Simulate an unchanged source ID.' );
		wp_update_attachment_metadata( $actual, wp_generate_attachment_metadata( $actual, $image['file'] ) );
		$match( $actual, $actual );
		$last   = $insert( $source );
		$writes = array();
		$track  = static function ( $id ) use ( &$writes, $first, $last, $hidden, $unrelated ) {
			if ( in_array( $id, array( $first, $last, $hidden, $unrelated ), true ) ) {
				$writes[] = $id;
			}
		};
		add_action( 'pre_post_update', $track );
		try {
			do_action( 'import_end' );
		} finally {
			remove_action( 'pre_post_update', $track );
		}
		$expect( array( $first ) === $writes, 'Refresh the early block exactly once and leave later, hidden and background-only blocks alone.' );
		foreach ( array( $first, $last ) as $page ) {
			$copy = get_post_field( 'post_content', $page, 'raw' );
			$expect( false !== strpos( $copy, '<img ' ) && false !== strpos( $copy, basename( $image['file'] ) ), 'Both pages retain the photo after deactivation.' );
		}
		$expect( false === strpos( get_post_field( 'post_content', $hidden, 'raw' ), '<img ' ), 'A hidden Group stays empty.' );
		foreach ( array( 'missing', 'reuse', 'changed', 'ambiguous', 'wrong-type', 'interrupted' ) as $case ) {
			ImportedMedia::register();
			$post = $insert( 'Additional case' );
			$classic( $post, $layout );
			if ( 'missing' !== $case ) {
				$match( $old, 'wrong-type' === $case ? $already : $new );
			}
			if ( 'ambiguous' === $case ) {
				$match( $old, $old );
			} elseif ( 'interrupted' === $case ) {
				ImportedMedia::register();
			} elseif ( 'changed' === $case ) {
				wp_set_current_user( 0 );
			}
			do_action( 'import_end' );
			wp_set_current_user( $operator );
			$expect( (string) ( 'reuse' === $case ? $new : $old ) === $read( $post ), 'Honor the attachment mapping for ' . $case . '.' );
		}
	} finally {
		wp_set_current_user( $operator );
		foreach ( array_slice( $ids, $start ) as $post ) {
			wp_delete_post( $post, true );
		}
		foreach ( $attachments as $attachment ) {
			wp_delete_attachment( $attachment, true );
		}
	}
};
