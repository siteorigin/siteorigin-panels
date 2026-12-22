<?php
/** Local WordPress conversion checks with nested saves on the same page. */
use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Conversion;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Mirror;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Run on a disposable site as its administrator.' );
}
$checks  = 0;
$expect  = static function ( $ok, $message ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
$old     = '<!-- wp:paragraph --><p>Kayak times</p><!-- /wp:paragraph -->';
$latest  = '<!-- wp:paragraph --><p>New ferry times</p><!-- /wp:paragraph -->';
$cases   = array(
	'early'          => 'content_save_pre',
	'late'           => 'wp_insert_post_data',
	'heading'        => 'wp_insert_post_data',
	'before-sql'     => 'pre_post_update',
	'heading-sql'    => 'pre_post_update',
	'protection-sql' => 'pre_post_update',
	'custom-sql'     => 'pre_post_update',
	'uncached'       => 'pre_post_update',
	'provider'       => 'siteorigin_panels_copy_content_update_method',
	'direct'         => 'siteorigin_panels_copy_content_update_method',
	'layout'         => 'siteorigin_panels_copy_content_update_method',
	'metadata'       => 'added_post_meta',
	'replace'        => 'added_post_meta',
	'after'          => 'save_post',
	'sibling'        => 'wp_insert_post_data',
);
$fixture = static function () use ( $old ) {
	$page = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_title'   => 'Daily departures',
			'post_status'  => 'draft',
			'post_content' => $old,
		),
		true
	);
	if ( is_wp_error( $page ) || ! $page ) {
		throw new RuntimeException( 'The test page could not be created.' );
	}
	wp_save_post_revision( $page );
	return $page;
};
foreach ( $cases as $step => $hook ) {
	$id    = $fixture();
	$other = 0;
	try {
		$target    = in_array( $step, array( 'metadata', 'replace', 'direct', 'provider', 'layout' ), true ) ? 'builder' : 'block';
		$other     = $step === 'sibling' ? $fixture() : $id;
		$nested    = null;
		$layout    = null;
		$write     = static function () use ( $other, $latest, $step, &$layout, &$nested ) {
			if ( $nested !== null ) {
				return;
			}
			$nested = false;
			if ( $step === 'uncached' ) {
				global $wpdb;
				$written = $wpdb->update(
					$wpdb->posts,
					array(
						'post_content' => $latest,
						'post_title'   => 'Revised schedule',
					),
					array( 'ID' => $other )
				);
				$nested  = $written === 1 ? $other : false;
				return;
			}
			if ( $step === 'layout' || $step === 'replace' ) {
				$layout                          = get_post_meta( $other, 'panels_data', true );
				$layout['widgets'][0]['content'] = $latest;
				$nested                          = update_post_meta( $other, 'panels_data', wp_slash( $layout ) );
				return;
			}
			$change = array(
				'ID'         => $other,
				'post_title' => 'Revised schedule',
			);
			if ( in_array( $step, array( 'protection-sql', 'custom-sql' ), true ) ) {
				$change['post_password'] = 'FerryAlmanac';
				$change['post_name']     = 'revised-ferry-almanac';
				$change['post_excerpt']  = 'Storm warning';
				$change['menu_order']    = 49;
				if ( $step === 'custom-sql' ) {
					$change['post_content'] = $latest;
				}
			} elseif ( strpos( $step, 'heading' ) !== 0 ) {
				$change['post_content'] = $latest;
			}
			$nested = wp_update_post( wp_slash( $change ), true );
		};
		$listener  = static function ( $value, $post = null, $field = null ) use ( $id, $hook, $step, $write ) {
			switch ( $hook ) {
				case 'content_save_pre':
					if ( false !== strpos( $value, 'wp:' . Editor::BLOCK ) ) {
						$write();
					}
					break;
				case 'wp_insert_post_data':
					if ( (int) ( $post['ID'] ?? 0 ) === $id && false !== strpos( $value['post_content'], 'wp:' . Editor::BLOCK ) ) {
						$write();
					}
					break;
				case 'pre_post_update':
					if ( (int) $value === $id && has_block( Editor::BLOCK, $post['post_content'] ?? '' ) ) {
						$write();
					}
					break;
				case 'siteorigin_panels_copy_content_update_method':
					if ( $field === $id ) {
						$write();
						return $step === 'direct' ? 'direct_db' : 'wp_update_post';
					}
					break;
				case 'added_post_meta':
					if ( $post === $id && $field === 'panels_data' ) {
						$write();
					}
					break;
				case 'save_post':
					if ( $value === $id && has_block( Editor::BLOCK, $post ) ) {
						$write();
					}
					break;
			}
			return $value;
		};
		$custom    = static function ( $query ) {
			// A reporting drop-in may annotate the SQL before other filters.
			return is_string( $query ) && strpos( $query, 'UPDATE ' ) === 0 ? ' ' . $query : $query;
		};
		$earlier   = $GLOBALS['wp_filter']['query']->callbacks[ PHP_INT_MIN ] ?? array();
		$published = false;
		$watch     = static function ( $page, $value ) use ( $id, &$published ) {
			if ( $id === $page && has_block( Editor::BLOCK, $value ) ) {
				$published = true;
			}
		};
		add_action( 'save_post', $watch, 1, 2 );
		if ( $step === 'custom-sql' ) {
			add_filter( 'query', $custom, PHP_INT_MIN );
		}
		add_filter( $hook, $listener, 350, 3 );
		try {
			$result = Conversion::run( $id, $target, true );
		} finally {
			remove_filter( $hook, $listener, 350 );
			remove_filter( 'query', $custom, PHP_INT_MIN );
			remove_action( 'save_post', $watch, 1 );
		}
		$expect( ( $GLOBALS['wp_filter']['query']->callbacks[ PHP_INT_MIN ] ?? array() ) === $earlier, 'Remove only the temporary write guard.' );
		if ( $hook === 'pre_post_update' && $step !== 'custom-sql' ) {
			$expect( ! $published, "A declined edit reached save_post during $step." );
		}
		if ( $step === 'uncached' ) {
			clean_post_cache( $id );
		}
		$expect( ! Admin::writing(), "Save guard did not close at $step." );
		$expect( ! metadata_exists( 'post', $id, '_so_panels_review' ), 'Temporary review information persisted.' );
		$state  = Documents::read( $id );
		$backup = get_post_meta( $id, Documents::BACKUP, true );
		if ( $step === 'layout' || $step === 'replace' ) {
			$expect( $nested && $layout && $state['layout'] === $layout && $state['content'] === $old, "Keep a newer classic edit without adding an unrelated mirror at $step." );
		} else {
			$expect( $nested === $other, "Blocked an independent save during $step." );
			$expected = strpos( $step, 'heading' ) === 0 || $step === 'protection-sql' ? $old : $latest;
			$expect( get_post_field( 'post_content', $other, 'raw' ) === $expected && get_post_field( 'post_title', $other, 'raw' ) === 'Revised schedule', "Lost a newer page edit during $step." );
			if ( in_array( $step, array( 'protection-sql', 'custom-sql' ), true ) ) {
				clean_post_cache( $id );
				$live = get_post( $id );
				$expect( $live->post_password === 'FerryAlmanac' && $live->post_name === 'revised-ferry-almanac' && $live->post_excerpt === 'Storm warning' && (int) $live->menu_order === 49, 'Retain the newer audience, address, menu order and summary.' );
			}
			if ( $hook === 'pre_post_update' ) {
				foreach ( wp_get_post_revisions( $id ) as $revision ) {
					$expect( ! has_block( Editor::BLOCK, $revision ), "An interrupted conversion left a revision during $step." );
				}
			}
			$expect( $state['layout'] === '', "Partial layout left behind at $step." );
		}
		if ( $step === 'sibling' ) {
			$expect( $result === $id && has_block( Editor::BLOCK, $state['content'] ) && Documents::matches( $id, $backup, $state ), 'A different page edit interrupted the conversion.' );
			$expect( Documents::restore( $id ) === $id && get_post_field( 'post_content', $id, 'raw' ) === $old, 'A separate page edit must not invalidate undo.' );
			continue;
		}
		$expect( is_wp_error( $result ) && $result->get_error_code() === 'so_conversion_stale', "Missing conflict notice at $step." );
		if ( $step === 'after' ) {
			$expect( is_array( $backup ) && $backup['content'] === $old && ! Documents::matches( $id, $backup, $state ), 'Identify the committed conversion as superseded.' );
			$expect( is_wp_error( Documents::restore( $id ) ) && Documents::read( $id ) === $state, 'Undo cannot replace an independent later edit.' );
		} else {
			$expect( $backup === '', "An uncommitted conversion left a backup at $step." );
		}
	} finally {
		if ( $other && $other !== $id ) {
			wp_delete_post( $other, true );
		}
		wp_delete_post( $id, true );
	}
}
// Even an apparently read-only review may ask a widget provider for help.
// An edit made there belongs to its author and cannot be silently superseded.
$doc  = array(
	'grids'      => array( array( 'cells' => 1 ) ),
	'grid_cells' => array(
		array(
			'grid'   => 0,
			'weight' => 1,
		),
	),
	'widgets'    => array(
		array(
			'text'        => 'Harbor hours',
			'panels_info' => array(
				'grid'  => 0,
				'cell'  => 0,
				'class' => 'WP_Widget_Text',
			),
		),
	),
);
$body = serialize_block( Blocks::block( $doc ) );
foreach ( array( 'describe', 'portable', 'mirror', 'draft' ) as $step ) {
	$id = $fixture();
	$expect( Blocks::storePrepared( $id, $body ) === $id, "Unable to prepare a block for $step." );
	$previous = array( 'older' => 'The earlier conversion' );
	update_post_meta( $id, Documents::BACKUP, $previous );
	$token = Conversion::describe( $id )['token'];
	$ran   = false;
	$hook  = $step === 'describe' ? 'siteorigin_panels_widget_object' : 'siteorigin_panels_portable_widget';
	$edit  = static function ( $value ) use ( $latest, $id, &$ran, $expect ) {
		if ( ! $ran ) {
			$ran = true;
			$expect(
				wp_update_post(
					array(
						'ID'           => $id,
						'post_content' => $latest,
					),
					true
				) === $id,
				'The newer edit should be accepted.'
			);
		}
		return $value;
	};
	add_filter( $hook, $edit );
	$result = null;
	try {
		$result = $step === 'mirror' ? Documents::write( $id, $doc, new Mirror( $doc ), true ) : Conversion::run( $id, 'builder', $step !== 'draft', $token );
		$expect( $ran && is_wp_error( $result ) && $result->get_error_code() === 'so_conversion_stale', "Stop if an edit arrives at $step." );
		$state = Documents::read( $id );
		$expect( $state['content'] === $latest && $state['layout'] === '', "Preserve the new edit at $step." );
		$expect( get_post_meta( $id, Documents::BACKUP, true ) === $previous, "Preserve the previous backup at $step." );
	} finally {
		remove_filter( $hook, $edit );
		if ( is_int( $result ) && $result > 0 && $result !== $id ) {
			wp_delete_post( $result, true );
		}
		wp_delete_post( $id, true );
	}
}
// Events Manager skips wp_update_post to avoid publishing an event twice.
// A second request can commit between the last PHP check and the UPDATE.
$columns = array(
	'post_content'  => str_replace( 'Kayak', 'KAYAK', $old ),
	'post_title'    => 'DAILY DEPARTURES',
	'post_name'     => 'updated-route',
	'post_excerpt'  => 'Current tide table',
	'post_author'   => 0,
	'post_status'   => 'pending',
	'post_parent'   => 1,
	'post_type'     => 'post',
	'menu_order'    => 17,
	'post_password' => '0',
);
foreach ( array( false, true ) as $snapshot ) {
	// A valid write must still match literal percent sequences, slashes,
	// apostrophes, trailing spaces and multibyte text in the original row.
	$id    = $fixture();
	$start = array(
		'ID'            => $id,
		'post_excerpt'  => "Prices up to 20% off \\ côtier's %d  ",
		'post_content'  => "Current 100% \\ Ümlaut's map %s, %1\$s and %20 🚣  ",
		'post_password' => 'guest-pass',
		'post_status'   => 'publish',
		'menu_order'    => -5,
	);
	$expect( wp_update_post( wp_slash( $start ), true ) === $id, 'Set up the published event copy.' );
	$prior   = get_post( $id );
	$select  = static function ( $method, $post, $target ) use ( $id ) {
		if ( $id === $target ) {
			$post->post_title   = 'A local change to the proposed object';
			$post->post_content = 'A different proposal';
			return 'direct_db';
		}
		return $method;
	};
	$called  = 0;
	$publish = static function ( $target ) use ( $id, &$called ) {
		if ( $target === $id ) {
			++$called;
		}
	};
	add_filter( 'siteorigin_panels_copy_content_update_method', $select, 999, 3 );
	add_action( 'save_post', $publish );
	try {
		$mirror   = new Mirror( $doc );
		$expected = $mirror->html( $id );
		$expect( strpos( $expected, 'Harbor hours' ) !== false, 'The private readable copy has the proposed text.' );
		$expect( Documents::write( $id, $doc, $mirror, $snapshot ) === $id, 'Complete a valid direct update.' );
		$expect( ! $called, 'The valid update should not replay publication.' );
		$expect( get_post( $id )->post_content === $expected, 'Refresh the readable copy in the post cache.' );
		clean_post_cache( $id );
		$current             = get_post( $id );
		$prior->post_content = $expected;
		$expect( get_object_vars( $current ) === get_object_vars( $prior ), 'The direct update may only change the readable copy.' );
		$expect( get_post_meta( $id, 'panels_data', true ) === $doc, 'Keep the edited layout.' );
		$expect( metadata_exists( 'post', $id, Documents::BACKUP ) === $snapshot, 'Honor the conversion backup setting.' );
	} finally {
		remove_action( 'save_post', $publish );
		remove_filter( 'siteorigin_panels_copy_content_update_method', $select, 999 );
		wp_delete_post( $id, true );
	}
	foreach ( $columns as $column => $change ) {
		$id       = $fixture();
		$label    = ( $snapshot ? 'conversion ' : 'editor ' ) . $column;
		$previous = array( 'prior' => $column );
		update_post_meta( $id, Documents::BACKUP, $previous );
		$ready   = false;
		$written = null;
		$called  = 0;
		$select  = static function ( $method, $post, $target ) use ( $id, &$ready ) {
			if ( $target === $id ) {
				$ready = true;
				return 'direct_db';
			}
			return $method;
		};
		$edit    = static function ( $query ) use ( $id, $column, $change, &$ready, &$written ) {
			global $wpdb;
			if ( $ready && preg_match( '/^\s*UPDATE\s+`?' . preg_quote( $wpdb->posts, '/' ) . '`?\s+SET\s+`?post_content/i', $query ) ) {
				$ready   = false;
				$written = $wpdb->update( $wpdb->posts, array( $column => $change ), array( 'ID' => $id ) );
			}
			return $query;
		};
		$publish = static function ( $target ) use ( $id, &$called ) {
			if ( $target === $id ) {
				++$called;
			}
		};
		add_filter( 'siteorigin_panels_copy_content_update_method', $select, 999, 3 );
		add_filter( 'query', $edit, 20 );
		add_action( 'save_post', $publish );
		try {
			$result = Documents::write( $id, $doc, new Mirror( $doc ), $snapshot );
			$expect( $written === 1, "Complete a concurrent edit at $label." );
			$expect( is_wp_error( $result ) && $result->get_error_code() === 'so_conversion_stale', "Decline the direct update at $label." );
			$expect( ! $called, "Publishing logic ran a second time at $label." );
			$expect( (string) get_post_field( $column, $id, 'raw' ) === (string) $change, "Refresh the cached $label." );
			clean_post_cache( $id );
			$expect( (string) get_post_field( $column, $id, 'raw' ) === (string) $change, "Preserve the newer $label." );
			$expect( get_post_field( 'post_content', $id, 'raw' ) === ( $column === 'post_content' ? $change : $old ), "Do not save a stale copy at $label." );
			$expect( ! metadata_exists( 'post', $id, 'panels_data' ) && get_post_meta( $id, Documents::BACKUP, true ) === $previous, "Discard only provisional metadata at $label." );
		} finally {
			remove_action( 'save_post', $publish );
			remove_filter( 'query', $edit, 20 );
			remove_filter( 'siteorigin_panels_copy_content_update_method', $select, 999 );
			wp_delete_post( $id, true );
		}
	}
}
WP_CLI::success( "$checks conversion conflict checks passed." );
