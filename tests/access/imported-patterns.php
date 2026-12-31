<?php
/** Confirm ID collisions on a fresh import without changing existing synced patterns. */
use SiteOrigin\Panels\ImportedMedia;
use SiteOrigin\Panels\PatternReferences;
use SiteOrigin\Panels\PatternReview;

return static function ( callable $expect, callable $block ) {
	$created = array();
	$author  = get_current_user_id();
	$put     = static function ( string $body, string $type, int $old = 0, string $status = 'publish' ) use ( &$created, $author ) {
		$fields = array(
			'post_content' => $body,
			'post_type'    => $type,
			'post_title'   => wp_generate_uuid4(),
			'post_status'  => $status,
			'post_author'  => $author,
		);
		$item   = array(
			'post_id'      => $old,
			'post_type'    => $type,
			'status'       => $status,
			'post_content' => $body,
		);
		if ( $old ) {
			$fields['import_id'] = $old;
			$fields              = apply_filters( 'wp_import_post_data_processed', $fields, $item );
		}
		$fields = wp_slash( $fields );
		$id     = wp_insert_post( $fields, true );
		if ( is_wp_error( $id ) || ! $id || $id === $old ) {
			throw new RuntimeException( 'Expected a newly assigned local ID.' );
		}
		$created[] = $id;
		if ( $old ) {
			do_action( 'wp_import_insert_post', $id, $old, $fields, $item );
			apply_filters( 'wp_import_post_meta', array(), $id, $item );
		}
		return $id;
	};
	$ref     = static function ( int $id ) {
		return '<!-- wp:block {"ref":' . $id . '} /-->';
	};
	$body    = static function ( int $id ) {
		wp_cache_delete( $id, 'posts' );
		return get_post_field( 'post_content', $id, 'raw' );
	};
	$layout  = $block(
		array(
			'grids'      => array( array( 'cells' => 1 ) ),
			'grid_cells' => array(
				array(
					'grid'   => 0,
					'weight' => 1,
				),
			),
			'widgets'    => array(
				array(
					'panels_info' => array(
						'grid'  => 0,
						'cell'  => 0,
						'class' => 'WP_Widget_Text',
					),
					'text'        => 'Imported pattern lighting',
				),
			),
		)
	);
	try {
		// Pattern 72 moved to a number that is also the source of an unrelated design.
		$checklist = new PatternReview();
		$checklist->pattern( 71, 94, $ref( 72 ) );
		$checklist->pattern( 72, 73, $layout );
		$checklist->pattern( 73, 95, '<p>Native only</p>' );
		$checklist->pattern( 74, 74, $layout );
		$checklist->pattern( 75, 96, $ref( 76 ) );
		$checklist->pattern( 76, 97, $ref( 75 ) );
		$uses = array(
			80 => array( 'refs' => array( 71, 71, 72 ) ),
			81 => array( 'refs' => array( 73, 74, 75, 76, 77 ) ),
			82 => array( 'refs' => array( 72 ) ),
		);
		$expect( array( 80, 82 ) === $checklist->pending( $uses ), 'Flag a host once, including a chain to a moved SiteOrigin pattern.' );
		$checklist->applied( 80, array( 71 => 94 ) );
		$checklist->applied( 82, array( 72 => 73 ) );
		$expect( array( 80 ) === $checklist->pending( $uses ), 'Keep the incomplete host on the checklist.' );
		$checklist->applied(
			80,
			array(
				71 => 94,
				72 => 73,
			)
		);
		$expect( array() === $checklist->pending( $uses ), 'Skip native and unchanged numbers and completed hosts.' );
		$expect( ! PatternReview::screen(), 'The importer notice is never shown in a CLI job.' );
		$observed  = array();
		$listeners = array();
		foreach ( array( 5, 20, 21, 30 ) as $priority ) {
			$listeners[ $priority ] = static function () use ( &$observed, $priority ) {
				$observed[] = $priority;
			};
			add_action( 'import_end', $listeners[ $priority ], $priority );
		}
		try {
			foreach ( array( 'one', 'two' ) as $batch ) {
				$observed = array();
				ImportedMedia::register();
				do_action( 'import_end' );
				$expect( $observed === array_keys( $listeners ), 'A neighboring import_end action was skipped in batch ' . $batch . '.' );
			}
		} finally {
			foreach ( $listeners as $priority => $listener ) {
				remove_action( 'import_end', $listener, $priority );
			}
		}
		$local     = $put( 'Other local pattern', 'wp_block' );
		$group     = $put( 'Other local group', 'wp_block' );
		$localPage = $put( $ref( $local ), 'page' );
		$plain     = $put( 'A native design', 'wp_block' );
		$opening   = '<!-- wp:group --><div class="wp-block-group">';
		$closing   = '</div><!-- /wp:group -->';
		$custom    = '<!-- wp:block { "content": {"Label":{"content":"Route ' . $local . '"}}, "ref" : ' . $local . ', "metadata":{} } /-->';
		$direct    = $opening . $ref( $local ) . $custom . $ref( $plain ) . $closing;
		$expected  = static function ( string $text, int $from, int $to ) {
			return preg_replace( '/("ref"\\s*:\\s*)' . $from . '(?=[,}])/', '${1}' . $to, $text );
		};
		foreach ( array( 'host-first', 'leaf-first' ) as $order ) {
			ImportedMedia::register();
			if ( 'leaf-first' === $order ) {
				$leaf = $put( $layout, 'wp_block', $local );
			}
			$host   = $put( $ref( $group ), 'page', $localPage );
			$middle = $put( $direct, 'wp_block', $group );
			$native = $put( '<p>Native only</p>', 'wp_block', $plain );
			if ( 'host-first' === $order ) {
				$leaf = $put( $layout, 'wp_block', $local );
			}
			$before = $body( $middle );
			do_action( 'import_end' );
			$expect( $body( $host ) === $ref( $middle ), 'The imported host kept its old pattern for ' . $order . '.' );
			$expect( $body( $middle ) === $expected( $before, $local, $leaf ), 'Remap repeated references without rewriting override data or native patterns.' );
			$expect( $body( $localPage ) === $ref( $local ) && 'Other local pattern' === $body( $local ), 'A pre-existing local document changed.' );
			$expect( $native !== $plain && strpos( $body( $middle ), $ref( $plain ) ) !== false, 'A native-only reference was reassigned.' );
			$expect( ! metadata_exists( 'post', $host, 'panels_data' ), 'A pattern reference activated Classic editing.' );
		}

		// A page can have a native image before its only pattern, with no widget of its own.
		ImportedMedia::register();
		$remote = 'https://example.invalid/files/walk.png';
		$near   = static function ( $url ) {
			return get_comment_delimited_block_content( 'core/image', array(), '<figure class="wp-block-image"><img src="' . $url . '" alt=""></figure>' );
		};
		$host   = $put( $near( $remote ) . $ref( $local ), 'page', $localPage );
		$other  = $put( $near( $remote ) . $ref( $local ), 'page', $group );
		$leaf   = $put( $near( $remote ) . $layout, 'wp_block', $local );
		$photo  = wp_insert_attachment(
			array(
				'post_mime_type' => 'image/png',
				'post_title'     => wp_generate_uuid4(),
				'post_status'    => 'inherit',
				'guid'           => home_url( '/walk-3.png' ),
			)
		);
		$expect( $photo && ! is_wp_error( $photo ), 'Create the migrated photo.' );
		$created[] = $photo;
		apply_filters(
			'wp_import_post_meta',
			array(),
			$photo,
			array(
				'post_type'      => 'attachment',
				'post_id'        => $plain,
				'attachment_url' => $remote,
			)
		);
		$destination = get_post_field( 'guid', $photo, 'raw' );
		foreach ( array( $host, $other, $leaf ) as $imported ) {
			$prefix = $imported === $other ? 'New introduction ' : '';
			wp_update_post(
				wp_slash(
					array(
						'ID'           => $imported,
						'post_content' => $prefix . str_replace( $remote, $destination, $body( $imported ) ),
					)
				)
			);
		}
		do_action( 'import_end' );
		$expect( $body( $host ) === $near( $destination ) . $ref( $leaf ), 'A verified URL replacement should not block the pattern move.' );
		$expect( $body( $other ) === 'New introduction ' . $near( $destination ) . $ref( $local ), 'A verified photo does not authorize a separate edit.' );
		$expect( 0 === strpos( $body( $leaf ), $near( $destination ) ), 'Keep the rewritten native image in the pattern.' );

		foreach ( array( 'draft', 'password', 'unsynced', 'ambiguous', 'reused', 'replaced', 'other-edit', 'renumbered', 'late', 'cycle', 'missing' ) as $case ) {
			ImportedMedia::register();
			$host = $put( $ref( $local ), 'page', $localPage );
			$leaf = 'missing' === $case ? 0 : $put( $layout . ( 'cycle' === $case ? $ref( $local ) : '' ), 'wp_block', $local, 'draft' === $case ? 'draft' : 'publish' );
			switch ( $case ) {
				case 'password':
					wp_update_post(
						array(
							'ID'            => $leaf,
							'post_password' => '0',
						)
					);
					break;
				case 'unsynced':
					update_post_meta( $leaf, 'wp_pattern_sync_status', 'unsynced' );
					break;
				case 'ambiguous':
					do_action( 'wp_import_post_exists', array( 'post_id' => $local ) );
					break;
				case 'reused':
					apply_filters(
						'wp_import_post_meta',
						array(),
						$local,
						array(
							'post_id'   => $local,
							'post_type' => 'wp_block',
						)
					);
					break;
				case 'replaced':
					wp_update_post(
						array(
							'ID'           => $leaf,
							'post_content' => 'Another editor changed this pattern.',
						)
					);
					break;
				case 'other-edit':
					wp_update_post(
						array(
							'ID'           => $host,
							'post_content' => 'New intro' . $ref( $local ),
						)
					);
					break;
				case 'renumbered':
					wp_update_post(
						array(
							'ID'           => $host,
							'post_content' => $ref( $plain ),
						)
					);
					break;
			}
			$prior   = $body( $host );
			$changed = false;
			$late    = static function ( $id ) use ( &$changed, $case, $host, $leaf ) {
				if ( 'late' === $case && $host === $id && ! $changed ) {
					$changed = true;
					update_post_meta( $leaf, 'wp_pattern_sync_status', 'unsynced' );
				}
			};
			add_action( 'pre_post_update', $late );
			try {
				do_action( 'import_end' );
			} finally {
				remove_action( 'pre_post_update', $late );
			}
			$expect( $changed === ( 'late' === $case ), 'The late pattern change did not run as expected.' );
			$expect( $body( $host ) === $prior, "Leave an unverified $case pattern reference unchanged." );
		}

		$ignored = array(
			'<!-- wp:block {"ref":"23"} /-->',
			'<!-- wp:block {"ref":23,"ref":24} /-->',
			'<!-- wp:block {"content":{"ref":23}} /-->',
			'<!-- wp:block {"ref":23.0} /-->',
			'<!-- wp:block {"ref":23000000000000000000000000000} /-->',
			'<!-- wp:html -->' . $ref( 23 ) . '<!-- /wp:html -->',
			'<!-- wp:code -->' . $ref( 23 ) . '<!-- /wp:code -->',
			'<!-- wp:group -->' . $ref( 23 ),
			'<!-- wp:block {"ref":23} -->Not a reference<!-- /wp:block -->',
		);
		foreach ( $ignored as $example ) {
			$owned = true;
			$expect( array() === PatternReferences::scan( $example, $owned ) && false === $owned, 'Ignored syntax was treated as a live pattern.' );
		}
		$expect( ! PatternReferences::possible( '<!-- wp:blockquote -->wp:block<!-- /wp:blockquote -->' ), 'A quote was treated as a synced pattern.' );
		$expect( PatternReferences::possible( "<!--\nwp:core/block\t{\"ref\":23} /-->" ), 'The explicit core namespace was skipped.' );
	} finally {
		foreach ( array_reverse( $created ) as $id ) {
			wp_delete_post( $id, true );
		}
	}
};
