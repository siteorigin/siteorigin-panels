<?php
/** Run the saved block through real core filters, also on versions before wp_get_ability(). */
use SiteOrigin\Panels\Abilities;
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\WriteAborted;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a local administrator test account.' );
}
$count  = 0;
$expect = static function ( $ok, $message ) use ( &$count ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	++$count;
};
$doc    = array(
	'grids'      => array( array( 'cells' => 1 ) ),
	'grid_cells' => array(
		array(
			'grid'   => 0,
			'weight' => 1,
		),
	),
	'widgets'    => array(
		array(
			'content'     => '<p>View from the shore</p>',
			'title'       => 'Station',
			'panels_info' => array(
				'grid'  => 0,
				'cell'  => 0,
				'class' => 'WP_Widget_Custom_HTML',
			),
		),
	),
);
$id     = wp_insert_post(
	array(
		'post_title'   => 'Block save filters',
		'post_type'    => 'page',
		'post_status'  => 'draft',
		'post_content' => wp_slash( serialize_block( Blocks::block( $doc ) ) ),
	)
);
$expect( $id > 0, 'Create an isolated draft.' );
$read          = static function () use ( $id ) {
	return get_post_field( 'post_content', $id, 'raw' );
};
$update        = static function ( $data ) use ( $id ) {
	return Abilities::single()->layout_update(
		array(
			'post_id'     => $id,
			'panels_data' => $data,
			'block_index' => 0,
		)
	);
};
$events        = array();
$reviews       = array();
$observer      = static function ( $allowed, $value, $post, $source, $index ) use ( &$events, &$reviews, $id, $expect ) {
	$expect( $post === $id && $source === 'block' && $index === 0, 'Review the requested layout exactly once.' );
	$events[]  = 'review';
	$reviews[] = $value;
	return $allowed;
};
$provider      = static function ( $value ) use ( &$events ) {
	$events[] = 'provider';
	return $value;
};
$render        = static function ( $markup ) use ( &$events ) {
	$events[] = 'render';
	return $markup;
};
$assertStopped = static function ( $result, $error, $body, $revisionIds ) use ( $expect, $read, $id, &$events ) {
	$expect( is_wp_error( $result ) && $result->get_error_code() === 'siteorigin_panels_layout_update_' . $error, 'Missing decline for ' . $error );
	$expect( $body === $read() && $revisionIds === array_keys( wp_get_post_revisions( $id ) ), 'A stopped update wrote a document or revision.' );
	$expect( ! in_array( 'render', $events, true ), 'A refused layout must not generate portable markup.' );
};
add_filter( 'siteorigin_panels_ai_block_layout_pre_save', $provider );
add_filter( 'siteorigin_panels_layout_update_pre_write', $observer, 10, 5 );
add_filter( 'siteorigin_panels_portable_widget', $render );
try {
	// Each pass advances one step. Seven changes and a final check fit.
	$early = static function ( $text ) use ( &$events ) {
		$events[] = 'early';
		return preg_replace_callback(
			'/Beacon ([1-8])/',
			static function ( $found ) {
				return 'Beacon ' . ( (int) $found[1] - 1 );
			},
			$text
		);
	};
	$late  = static function ( $text ) use ( &$events ) {
		$events[] = 'late';
		return str_replace( 'Station', 'Weather station', $text );
	};
	add_filter( 'pre_post_content', $early, 99 );
	add_filter( 'content_save_pre', $late, 99 );
	try {
		foreach ( array( 1, 7, 8 ) as $steps ) {
			$events                        = array();
			$reviews                       = array();
			$body                          = $read();
			$revisions                     = array_keys( wp_get_post_revisions( $id ) );
			$next                          = $doc;
			$next['widgets'][0]['content'] = "<p>Beacon $steps near Lüderitz \\ 灯</p>";
			$answer                        = $update( $next );
			if ( $steps === 8 ) {
				$assertStopped( $answer, 'unstable', $body, $revisions );
				$expect( ! $reviews, 'Skip review on an unstable layout.' );
				continue;
			}
			$expect( ! is_wp_error( $answer ) && $answer['updated'], 'Persist a stable transformed document.' );
			$saved = parse_blocks( $read() )[0]['attrs']['panelsData'];
			$expect( $reviews === array( $saved ), 'The reviewed layout must match the parsed stored data.' );
			$expect( $saved['widgets'][0]['content'] === '<p>Beacon 0 near Lüderitz \\ 灯</p>' && $saved['widgets'][0]['title'] === 'Weather station', 'Both WordPress content filters must run.' );
			$before = array_slice( $events, 0, array_search( 'review', $events, true ) );
			$expect( $before === array_merge( array( 'provider' ), ...array_fill( 0, $steps + 1, array( 'early', 'late' ) ) ), 'Run the provider once, then settle before review.' );
			$expect( in_array( 'render', $events, true ), 'Approved layouts still need a portable copy.' );
		}
	} finally {
		remove_filter( 'pre_post_content', $early, 99 );
		remove_filter( 'content_save_pre', $late, 99 );
	}
	$body      = $read();
	$revisions = array_keys( wp_get_post_revisions( $id ) );
	$orphan    = static function ( $body ) {
		$nodes = parse_blocks( wp_unslash( $body ) );
		$nodes[0]['attrs']['panelsData']['widgets'][0]['panels_info']['cell'] = 77;
		return wp_slash( serialize_blocks( $nodes ) );
	};
	foreach ( array(
		'pre_post_content'                          => '__return_empty_string',
		'content_save_pre'                          => $orphan,
		'siteorigin_panels_layout_update_pre_write' => '__return_false',
	) as $hook => $filter ) {
		$events = array();
		add_filter( $hook, $filter, 100 );
		try {
			$answer = $update( $doc );
		} finally {
			remove_filter( $hook, $filter, 100 );
		}
		$veto = $hook === 'siteorigin_panels_layout_update_pre_write';
		$assertStopped( $answer, $veto ? 'aborted' : ( $hook === 'content_save_pre' ? 'unresolved_reference' : 'unstable' ), $body, $revisions );
		$expect( in_array( 'review', $events, true ) === $veto, 'Do not review missing or invalid block data.' );
	}
	$events                       = array();
	$bad                          = $doc;
	$bad['grid_cells'][0]['grid'] = 99;
	$assertStopped( $update( $bad ), 'unresolved_reference', $body, $revisions );
	$expect( ! in_array( 'review', $events, true ), 'A missing row must stop the write before review.' );
	$events = array();
	$broken = array(
		'blockName' => Editor::BLOCK,
		'attrs'     => array( 'panelsData' => $bad ),
	);
	try {
		Blocks::single()->sanitize_block_for_layout_update( $broken, $id, 0 );
		throw new RuntimeException( 'A direct ability sanitizer accepted a missing row.' );
	} catch ( WriteAborted $error ) {
		$assertStopped( $error->get_error(), 'unresolved_reference', $body, $revisions );
	}
	$events  = array();
	$reviews = array();
	$empty   = array(
		'blockName' => Editor::BLOCK,
		'attrs'     => array( 'panelsData' => array() ),
	);
	$expect( Blocks::single()->sanitize_block_for_layout_update( $empty, $id, 0 ) === $empty, 'Leave an empty legacy block untouched.' );
	$expect( $events === array( 'review' ) && $reviews === array( array() ), 'A requested empty layout still goes through review without rendering.' );
	$events = array();
	Blocks::single()->sanitize_block_untrusted( $empty );
	$expect( ! $events, 'A normal editor block must never run ability review.' );
	$embed                             = '<iframe title="Forecast" src="https://example.org/forecast/"></iframe>';
	$historic                          = $doc;
	$historic['widgets'][0]['content'] = $embed;
	$source                            = get_comment_delimited_block_content( Editor::BLOCK, array( 'panelsData' => $historic ), '' );
	$expect( Blocks::storePrepared( $id, $source ) === $id && $read() === $source, 'Load an administrator-authored embed.' );
	$limited = static function ( $caps, $permission ) {
		return $permission === 'unfiltered_html' ? array( 'do_not_allow' ) : $caps;
	};
	add_filter( 'map_meta_cap', $limited, 100, 2 );
	kses_init();
	try {
		$events    = array();
		$revisions = array_keys( wp_get_post_revisions( $id ) );
		$answer    = $update( $historic );
		$assertStopped( $answer, 'needs_unfiltered_html', $source, $revisions );
		$expect( ! in_array( 'review', $events, true ) && $answer->get_error_data()['status'] === 403, 'Decline before review when a preserved widget would change.' );
		$events                         = array();
		$reviews                        = array();
		$next                           = $doc;
		$next['widgets'][0]['content'] .= $embed;
		$next['widgets'][0]['panels_info']['caption'] = 'Wind &amp;amp; waves \\ 舟';
		$next['widgets'][0]['panels_info']['target']  = 'https://example.org/chart/?station=1&hour=2';
		$answer                                       = $update( $next );
		$expect( ! is_wp_error( $answer ) && $answer['updated'], 'A restricted edit can intentionally replace the embed.' );
		$saved = parse_blocks( $read() )[0]['attrs']['panelsData'];
		$expect( $reviews === array( $saved ) && $saved['widgets'][0]['content'] === $doc['widgets'][0]['content'], 'A changed widget is subject to KSES before review.' );
		foreach ( array( 'caption', 'target' ) as $field ) {
			$expect( $saved['widgets'][0]['panels_info'][ $field ] === $next['widgets'][0]['panels_info'][ $field ], 'Preserve the authored value of ' . $field );
		}
		$events  = array();
		$reviews = array();
		$answer  = $update( $saved );
		$expect( ! is_wp_error( $answer ) && $answer['updated'] && $reviews === array( $saved ), 'A second restricted write preserves the stored entities and query string.' );
	} finally {
		remove_filter( 'map_meta_cap', $limited, 100 );
		kses_init();
	}
	// An integration can finish a different save during review. The outer
	// request must not silently replace that edit with a stale document.
	$events                       = array();
	$inner                        = $doc;
	$inner['widgets'][0]['title'] = 'A newer observation';
	$nested                       = null;
	$listener                     = static function ( $allowed ) use ( &$listener, $update, $inner, &$nested ) {
		remove_filter( 'siteorigin_panels_layout_update_pre_write', $listener, 20 );
		$nested = $update( $inner );
		return $allowed;
	};
	add_filter( 'siteorigin_panels_layout_update_pre_write', $listener, 20 );
	try {
		$answer = $update( $doc );
	} finally {
		remove_filter( 'siteorigin_panels_layout_update_pre_write', $listener, 20 );
	}
	$conflict = static function ( $answer ) {
		return is_wp_error( $answer ) && $answer->get_error_code() === 'siteorigin_panels_layout_update_conflict' && $answer->get_error_data()['status'] === 409;
	};
	$expect( ! is_wp_error( $nested ) && $nested['updated'] && $conflict( $answer ), 'Protect a newer Layout block saved during review.' );
	$expect( parse_blocks( $read() )[0]['attrs']['panelsData']['widgets'][0]['title'] === 'A newer observation', 'The newer block edit must survive.' );
	$expect( ! is_wp_error( $update( $doc ) ), 'A later independent update should read the new baseline.' );
	remove_filter( 'siteorigin_panels_layout_update_pre_write', $observer );
	$body = $read();
	update_post_meta( $id, 'panels_data', $doc );
	$other = static function ( $allow ) use ( $id, $inner ) {
		update_post_meta( $id, 'panels_data', $inner );
		return $allow;
	};
	add_filter( 'siteorigin_panels_layout_update_pre_write', $other );
	try {
		$answer = Abilities::single()->layout_update(
			array(
				'post_id'     => $id,
				'panels_data' => array(),
			)
		);
	} finally {
		remove_filter( 'siteorigin_panels_layout_update_pre_write', $other );
	}
	$expect( $conflict( $answer ) && get_post_meta( $id, 'panels_data', true ) === $inner, 'A pending clear must not delete a newer classic layout.' );
	$expect( $read() === $body, 'Keep the live block document when a classic edit conflicts.' );
} finally {
	remove_filter( 'siteorigin_panels_ai_block_layout_pre_save', $provider );
	remove_filter( 'siteorigin_panels_layout_update_pre_write', $observer );
	remove_filter( 'siteorigin_panels_portable_widget', $render );
	wp_delete_post( $id, true );
}
WP_CLI::success( "$count ability block write checks passed." );
