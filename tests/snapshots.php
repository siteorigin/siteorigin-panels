<?php
/** Exercise content preservation through both layout-update storage paths. */
use SiteOrigin\Panels\Abilities;
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\BeforeWrite;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\LayoutChanges;
use SiteOrigin\Panels\LayoutValues;
use SiteOrigin\Panels\WidgetSnapshots;
use SiteOrigin\Panels\WriteAborted;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a local administrator test account.' );
}
$count                        = 0;
$expect                       = static function ( $ok, $why ) use ( &$count ) {
	if ( ! $ok ) {
		throw new RuntimeException( $why );
	}
	++$count;
};
$embed                        = '<iframe src="https://example.org/recording/" title="Guide"></iframe>';
$widget                       = array(
	'title'       => 'Watch the tide',
	'content'     => $embed,
	'panels_info' => array(
		'class' => 'WP_Widget_Custom_HTML',
		'grid'  => 0,
		'cell'  => 0,
		'id'    => 0,
	),
);
$second                       = $widget;
$second['panels_info']['id']  = 1;
$other                        = $widget;
$other['panels_info']['cell'] = 1;
$expect( ! WidgetSnapshots::match( array( $other ), array( $second, $widget ) ), 'A move from an ambiguous source was kept.' );
$expect( ! WidgetSnapshots::match( array( $other, $widget, $widget ), array( $widget ) ), 'Two copies were accepted as the stored widget.' );
$expect( ! WidgetSnapshots::match( array( $widget, $other ), array( $widget ), array( 0 ) ), 'A normalized object was taken as a trusted instance.' );
$match = WidgetSnapshots::match( array( $other, $widget ), array( $widget ) );
$expect( array_keys( $match ) === array( 1 ) && ! $match[1]['moved'], 'The original must have priority over a copy in another cell.' );
$expect( WidgetSnapshots::same( array_reverse( $widget, true ), $widget ) && ! WidgetSnapshots::same( (object) $widget, $widget ), 'Keys and object type were confused.' );
$changed                = $widget;
$changed['option_name'] = null;
$expect( ! WidgetSnapshots::match( array( $changed ), array( $widget ) ), 'Null and absent are not interchangeable.' );
$metadata             = $other['panels_info'];
$other['panels_info'] = &$metadata;
$restored             = WidgetSnapshots::restore( array( $other ), array( $widget ), WidgetSnapshots::match( array( $other ), array( $widget ) ) );
$metadata['cell']     = 7;
$expect( $restored[0]['panels_info']['cell'] === 1 && $widget['panels_info']['cell'] === 0, 'Restored metadata still has a reference to the caller.' );
$metadata['cell'] = 1;
$deep             = 'Finish ' . $embed;
for ( $i = 0; $i < 1500; $i++ ) {
	$deep = (object) array( 'step' => $deep );
}
$copy = WidgetSnapshots::floor_value( $deep );
for ( $i = 0; $i < 1500; $i++ ) {
	$copy = $copy->step;
}
$expect( $copy === 'Finish ', 'Deep extension fields were lost or skipped.' );
$loop         = array( 'name' => 'Repeated value' );
$loop['next'] = &$loop;
$expect( ! WidgetSnapshots::walkable( $loop ), 'A circular array was accepted.' );
$expect( LayoutValues::forMetadata( $loop ) === null && ! LayoutValues::sameStored( $loop, $loop ), 'Never compare a circular document recursively or pass it to the metadata API.' );
$graph        = new stdClass();
$graph->items = array( $graph );
$expect( LayoutValues::forMetadata( $graph ) === null && ! LayoutValues::sameStored( array( $graph ), array( $graph ) ), 'Objects cannot contain themselves in a metadata write.' );
$deepTree = array( 'last' => 'Wind \\North' );
for ( $i = 0; $i < 180; $i++ ) {
	$deepTree = array( 'layer' => $deepTree );
}
$expect( LayoutValues::sameStored( $deepTree, wp_unslash( LayoutValues::forMetadata( $deepTree ) ) ), 'The deep metadata path lost a field or slash.' );
try {
	BeforeWrite::detach( $graph );
	throw new RuntimeException( 'A circular object was accepted.' );
} catch ( WriteAborted $error ) {
	$expect( $error->get_error()->get_error_code() === 'siteorigin_panels_layout_update_unsupported_value', 'Unexpected decline code.' );
}
$doc    = array(
	'grids'      => array( array( 'cells' => 2 ) ),
	'grid_cells' => array_fill(
		0,
		2,
		array(
			'grid'   => 0,
			'weight' => 0.5,
		)
	),
	'widgets'    => array( $widget ),
);
$id     = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_title'  => 'Snapshot check',
		'post_status' => 'draft',
	)
);
$post   = get_post( $id );
$api    = Abilities::single();
$edit   = static function ( $layout ) use ( $id, $api ) {
	$result = $api->layout_update(
		array(
			'post_id'     => $id,
			'panels_data' => $layout,
		)
	);
	if ( is_wp_error( $result ) || empty( $result['updated'] ) ) {
		throw new RuntimeException( is_wp_error( $result ) ? $result->get_error_message() : $result['message'] );
	}
};
$extend = static function ( $data ) use ( $embed ) {
	$data['widgets'][0]['panels_info']['extra'] = (object) array( 'title' => 'Cape ' . $embed );
	return $data;
};
try {
	// A PHP add-on can attach plain objects to a classic layout. Each read
	// creates new instances. Backslashes must survive that round trip too.
	$plain                          = $doc;
	$path                           = 'Buoy \\North\\B · O\'Brien \\ 風';
	$plain['widgets'][0]['content'] = 'Lighthouse';
	$plain['widgets'][0]['panels_info']['survey']                = (object) array(
		'path'   => $path,
		'branch' => (object) array( 'notes' => array( $path, 0, true, null ) ),
		'series' => json_decode( '{"0":"Marker","01":"Station","2":{}}' ),
	);
	$plain['widgets'][0]['panels_info']['survey']->series->{'0'} = $path;
	$reviewed = null;
	$inspect  = static function ( $ok, $layout ) use ( &$reviewed ) {
		$reviewed = serialize( $layout );
		$layout['widgets'][0]['panels_info']['survey']->branch->notes[0] = 'Changed at review';
		return $ok;
	};
	add_filter( 'siteorigin_panels_layout_update_pre_write', $inspect, 10, 2 );
	try {
		$edit( $plain );
	} finally {
		remove_filter( 'siteorigin_panels_layout_update_pre_write', $inspect );
	}
	$stored = get_post_meta( $id, 'panels_data', true );
	$expect( $reviewed === serialize( $stored ) && $stored['widgets'][0]['panels_info']['survey']->path === $path, 'Persisted object settings must match the pre-write values.' );
	$expect( $plain['widgets'][0]['panels_info']['survey']->branch->notes[0] === $path, 'The original PHP object was modified.' );
	$series = $stored['widgets'][0]['panels_info']['survey']->series;
	$expect( $series->{'0'} === $path && $series->{'01'} === 'Station' && $series->{'2'} instanceof stdClass, 'Numeric map properties must remain readable.' );
	$expect( LayoutValues::sameStored( array( $series ), array( clone $series ) ), 'Object identity must not invalidate a revision.' );
	$expect( ! LayoutValues::sameStored( array( $series ), array( get_object_vars( $series ) ) ), 'Do not conflate objects and arrays.' );
	$expect( ! LayoutValues::sameStored( array( $series, 0 ), array( clone $series, false ) ), 'Do not conflate zero and false.' );
	$expect( ! LayoutValues::sameStored( array( $series, 0 ), array_reverse( array( clone $series, 0 ), true ) ), 'Keep storage order significant.' );
	$revisions = array_keys( wp_get_post_revisions( $id ) );
	$edit( $stored );
	$expect( array_keys( wp_get_post_revisions( $id ) ) === $revisions, 'A repeated read and write created a redundant revision.' );
	$revision = _wp_put_post_revision( $id );
	$expect( $revision && ! is_wp_error( $revision ) && serialize( get_post_meta( $revision, 'panels_data', true ) ) === $reviewed, 'The revision must retain slashes inside an object.' );
	$expect( Documents::write( $id, null, 'Lighthouse copy', true ) === $id, 'Back up a classic document with plain objects.' );
	$expect( Documents::restore( $id ) === $id && serialize( get_post_meta( $id, 'panels_data', true ) ) === $reviewed, 'Restore the original metadata from the conversion backup.' );
	$expect( Documents::write( $id, $doc, '' ) === $id, 'Replace the original before restoring a revision.' );
	$expect( ! is_wp_error( Documents::restoreRevision( $id, $revision ) ) && serialize( get_post_meta( $id, 'panels_data', true ) ) === $reviewed, 'Restore the original metadata from the WordPress revision.' );
	foreach ( array( 'meta', 'block' ) as $storage ) {
		if ( $storage === 'meta' ) {
			update_post_meta( $id, 'panels_data', wp_slash( $doc ) );
			$get = static function () use ( $id ) {
				return get_post_meta( $id, 'panels_data', true );
			};
		} else {
			delete_post_meta( $id, 'panels_data' );
			$content = serialize_block( Blocks::block( $doc ) );
			wp_update_post(
				wp_slash(
					array(
						'ID'           => $id,
						'post_content' => $content,
					)
				)
			);
			$get = static function () use ( $id ) {
				return parse_blocks( get_post_field( 'post_content', $id, 'raw' ) )[0]['attrs']['panelsData'];
			};
		}
		$data = $get();
		$expect( $data['widgets'][0]['content'] === $embed, "Missing fixture in $storage." );
		$data['widgets'][0]['panels_info']['cell'] = 1;
		$edit( $data );
		$read = $get();
		$expect( $read['widgets'][0]['content'] === $embed && $read['widgets'][0]['panels_info']['cell'] === 1, "Move altered existing markup in $storage." );
		$duplicate                   = $read;
		$copy                        = $read['widgets'][0];
		$copy['panels_info']['cell'] = 0;
		array_unshift( $duplicate['widgets'], $copy );
		$edit( $duplicate );
		$both = $get();
		$expect( $both['widgets'][1]['content'] === $embed && $both['widgets'][0]['content'] === '', "Copy inherited the original embed in $storage." );
		$kept     = array();
		$filtered = $storage === 'meta' ? 'siteorigin_panels_data_pre_save' : 'siteorigin_panels_ai_block_layout_pre_save';
		add_filter( $filtered, $extend );
		try {
			$result = LayoutChanges::prepare( $doc, $doc, $post, $storage, $kept );
			$expect( ! $kept && $result['widgets'][0]['content'] === '' && $result['widgets'][0]['panels_info']['extra']->title === 'Cape ', "A changed extension field was kept in $storage." );
		} finally {
			remove_filter( $filtered, $extend );
		}
		$asObject               = $doc;
		$asObject['widgets'][0] = (object) $widget;
		$result                 = LayoutChanges::prepare( $asObject, $doc, $post, $storage, $kept );
		$expect( ! $kept && $result['widgets'][0]['content'] === '', "A normalized widget inherited the stored embed in $storage." );
	}
} finally {
	wp_delete_post( $id, true );
}
WP_CLI::success( "$count snapshot checks passed." );
