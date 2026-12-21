<?php
/**
 * A map can have exactly the keys of a list. Keep their JSON types across
 * actual editor submissions, conversion, recovery, duplication and rollback.
 */
use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\BlockSpans;
use SiteOrigin\Panels\ClassicMaps;
use SiteOrigin\Panels\Conversion;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\Drafts;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Layout;
use SiteOrigin\Panels\Layouts;
use SiteOrigin\Panels\Library;
use SiteOrigin\Panels\Routes;
use SiteOrigin\Panels\Sources;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a local WordPress install with a test administrator.' );
}

$checks       = 0;
$expect       = static function ( $ok, $message ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
$created      = array();
$postPage     = static function () use ( &$created ) {
	$next = wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_status' => 'draft',
			'post_title'  => 'Classic JSON types',
		),
		true
	);
	if ( is_wp_error( $next ) || ! $next ) {
		throw new RuntimeException( 'Test page creation failed.' );
	}
	$created[] = $next;
	return $next;
};
$oldForm      = $_POST;
$originalUser = get_current_user_id();
$messageKey   = 'so_panels_message_' . $originalUser;
$oldMessage   = get_transient( $messageKey );
$latest       = static function ( $id ) {
	$revisions = wp_get_post_revisions(
		$id,
		array(
			'orderby'     => 'ID',
			'order'       => 'DESC',
			'numberposts' => 1,
		)
	);
	return (int) key( $revisions );
};
$map          = json_decode( '{"fr":{},"en":{"0":"Coast","1":{"0":"Bay"}},"ar":[],"pt":[{},[],{"0":[]}]}' );
$input        = array(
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
				'class'      => 'WP_Widget_Text',
				'grid'       => 0,
				'cell'       => 0,
				'cell_index' => 0,
			),
			'text'        => 'A new day',
			'languages'   => $map,
		),
	),
	'extension'  => array(
		'map'  => $map,
		'name' => 'Été\\Bay',
	),
);
$encoded      = wp_json_encode( $input );
$plain        = Layout::decode( $encoded );
$view         = static function ( $id ) {
	return ClassicMaps::editor( $id, Editor::document( $id ) );
};
$matches      = static function ( $data ) use ( $map ) {
	$copy = json_decode( wp_json_encode( $data ) );
	return isset( $copy->extension->map, $copy->widgets[0]->languages ) &&
		wp_json_encode( $copy->extension->map ) === wp_json_encode( $map ) &&
		wp_json_encode( $copy->widgets[0]->languages ) === wp_json_encode( $map );
};
$submit       = static function ( $id, $doc, $intent = '' ) {
	$_POST = array(
		'panels_data'                => wp_slash( wp_json_encode( $doc ) ),
		'_sopanels_nonce'            => wp_create_nonce( 'so-panels-' . $id ),
		'so_panels_intent'           => $intent,
		'so_panels_document_version' => Drafts::version( $id ),
	);
	try {
		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => 'Old hidden input',
			)
		);
	} finally {
		$_POST = array();
	}
};
try {
	$hints = ClassicMaps::capture( $plain, $encoded );
	$expect( $matches( ClassicMaps::apply( $plain, $hints ) ), 'A nested map was flattened.' );
	$expect( ! ClassicMaps::capture( $plain, wp_json_encode( $plain ) ), 'Normal arrays should need no type hints.' );
	$expect( ! ClassicMaps::capture( Layout::emptyLayout(), '{"grids":{},"grid_cells":{},"widgets":{}}' ), 'Structural lists cannot be changed to empty objects.' );
	$expect( ClassicMaps::apply( $plain, array( $hints[0], array( 'abc' ) ) ) === $plain, 'Invalid ordinals were accepted.' );
	$changed = $plain;
	unset( $changed['extension']['map']['en'] );
	$changed['widgets'][0]['languages']['en'][0] = 'Cape';
	$projected                                   = ClassicMaps::apply( $changed, ClassicMaps::capture( $changed, $encoded ) );
	// PHP 7.0 and 7.1 cannot read numeric properties on a cast object. Inspect
	// the actual JSON consumed by the editor instead.
	$visible = json_decode( wp_json_encode( $projected ) );
	$expect( ! isset( $visible->extension->map->en ) && $visible->widgets[0]->languages->en->{0} === 'Cape', 'Removed or filtered values reappeared.' );
	$expect( ClassicMaps::apply( $changed, $hints ) === $changed, 'Stale hints affected different data.' );
	$expect( is_protected_meta( ClassicMaps::KEY, 'post' ), 'Shape metadata exposed in Custom Fields.' );

	// Page templates can contain several layouts with equal PHP values and
	// different JSON types. Only the top-level layouts appear in the picker.
	$mixed       = $postPage();
	$nested      = get_comment_delimited_block_content( Editor::BLOCK, array( 'panelsData' => $plain ), '' );
	$firstBlock  = get_comment_delimited_block_content( Editor::BLOCK, array( 'panelsData' => $input ), '' );
	$emptyBlock  = get_comment_delimited_block_content( Editor::BLOCK, array(), '' );
	$secondBlock = get_comment_delimited_block_content( Editor::BLOCK, array( 'panelsData' => $plain ), '' );
	$body        = '<!-- wp:group -->' . $nested . '<!-- /wp:group -->' . $emptyBlock . $firstBlock . $secondBlock;
	wp_update_post(
		wp_slash(
			array(
				'ID'           => $mixed,
				'post_content' => $body,
			)
		)
	);
	update_post_meta( $mixed, 'panels_data', wp_slash( $plain ) );
	ClassicMaps::store( $mixed, $plain, $hints );
	$original = Documents::read( $mixed );
	$clone    = static function ( $index ) use ( $mixed ) {
		$request           = new WP_REST_Request( 'GET', '/' . Routes::API . '/library/item' );
		$request['id']     = $mixed . ':' . $index;
		$request['source'] = 'clone_page';
		return rest_do_request( $request )->get_data()['panelsData'] ?? array();
	};
	$expect( $matches( $clone( 0 ) ), 'Cloning the Classic source flattened its maps.' );
	$expect( $matches( $clone( 1 ) ), 'The first top-level block used a nested or empty block’s types.' );
	$expect( ( $clone( 2 )['widgets'][0]['languages'] ?? null ) === $plain['widgets'][0]['languages'], 'The second block inherited its sibling’s types.' );
	$api = rest_do_request( new WP_REST_Request( 'GET', '/siteorigin-panels/v1/layouts/' . $mixed ) )->get_data()['layouts'] ?? array();
	$expect( count( $api ) === 3 && $matches( $api[0]['panels_data'] ) && $matches( $api[1]['panels_data'] ) && ! $matches( $api[2]['panels_data'] ), 'Layout REST results lost the source-specific maps.' );
	$records = Layouts::single()->read_layouts( $mixed );
	$phpCopy = Library::single()->item( 'clone_page', $mixed . ':1' );
	$expect( is_array( $records['layouts'][1]['panels_data']['widgets'][0]['languages']['en'] ) && is_array( $phpCopy['extension']['map']['fr'] ), 'PHP consumers must continue to see arrays.' );
	$translate = static function ( $doc, $origin ) use ( $mixed ) {
		if ( (int) $origin === $mixed && isset( $doc['widgets'][0]['languages'] ) ) {
			unset( $doc['extension']['map'] );
			$doc['widgets'][0]['languages']['en'][0] = 'Cliff';
		}
		return $doc;
	};
	add_filter( 'siteorigin_panels_data', $translate, 90, 2 );
	try {
		foreach ( array( 0, 1 ) as $position ) {
			$result = json_decode( wp_json_encode( $clone( $position ) ) );
			$expect( ! isset( $result->extension->map ) && ( $result->widgets[0]->languages->en->{0} ?? null ) === 'Cliff', 'A copy reinstated a field that an extension removed or translated.' );
		}
	} finally {
		remove_filter( 'siteorigin_panels_data', $translate, 90 );
	}
	$expect( Documents::read( $mixed ) === $original, 'Copying a layout changed its source.' );

	$id = $postPage();
	$submit( $id, $input );
	$first = Documents::read( $id );
	$typed = $latest( $id );
	$expect( $typed && $matches( $view( $id ) ), 'Classic post form save lost extension map types.' );
	$expect( isset( $first['maps'] ) && $first['maps'] === get_post_meta( $typed, ClassicMaps::KEY, true ), 'Revision did not record the hints.' );
	$expect( is_array( $first['layout']['extension']['map']['en'] ) && is_array( $first['layout']['widgets'][0]['languages']['fr'] ), 'The PHP widget contract changed.' );
	$expect( strpos( serialize( $first['maps'] ), 'Coast' ) === false && strpos( serialize( $first['maps'] ), 'languages' ) === false, 'Type hints stored extension values or names.' );
	$version = Drafts::version( $id );
	$submit( $id, $first['layout'] );
	$untyped = $latest( $id );
	$expect( $untyped > $typed && ! metadata_exists( 'post', $id, ClassicMaps::KEY ), 'A type-only edit did not create a clean revision.' );
	$expect( Documents::read( $id )['layout'] === $first['layout'] && Drafts::version( $id ) !== $version, 'Version token ignored a type-only edit.' );
	// Block only the second metadata write while restoring a different
	// document. The previous array must never acquire the next revision's types.
	$other                      = $first['layout'];
	$other['extension']['name'] = 'Village';
	$submit( $id, $other );
	$refuse = static function ( $result, $target, $key ) use ( $id ) {
		return $target === $id && $key === ClassicMaps::KEY ? false : $result;
	};
	add_filter( 'update_post_metadata', $refuse, 10, 3 );
	try {
		Admin::restore( $id, $typed );
		$expect( get_post_meta( $id, 'panels_data', true ) === $other && ! metadata_exists( 'post', $id, ClassicMaps::KEY ), 'A failed revision write replaced the previous layout.' );
	} finally {
		remove_filter( 'update_post_metadata', $refuse, 10 );
	}
	$denyArchive = static function ( $result, $target, $key ) use ( $id ) {
		return $target === $id && $key === Sources::ARCHIVED ? false : $result;
	};
	update_metadata( 'post', $typed, Sources::ARCHIVED, 1 );
	add_filter( 'update_post_metadata', $denyArchive, 10, 3 );
	try {
		Admin::restore( $id, $typed );
		$expect( get_post_meta( $id, 'panels_data', true ) === $other && ! metadata_exists( 'post', $id, ClassicMaps::KEY ) && ! get_post_meta( $id, Sources::ARCHIVED, true ), 'A failed archive write left a partial revision.' );
	} finally {
		remove_filter( 'update_post_metadata', $denyArchive, 10 );
		delete_metadata( 'post', $typed, Sources::ARCHIVED );
	}
	wp_restore_post_revision( $typed );
	$expect( $matches( $view( $id ) ), 'WordPress could not restore the typed revision.' );
	delete_metadata( 'post', $typed, ClassicMaps::KEY );
	Admin::restore( $id, $typed );
	$expect( $matches( $view( $id ) ), 'A damaged revision silently flattened the current layout.' );
	ClassicMaps::store( $typed, $first['layout'], $first['maps'] );
	$submit( $id, $view( $id ) );
	$expect( Documents::read( $id ) === $first, 'Opening and saving a typed document changed the source.' );

	$copy = $postPage();
	Sources::duplicate( $id, $copy );
	$expect( $matches( $view( $copy ) ), 'Duplicated layout lost type hints.' );
	$expect( Conversion::run( $id, 'block', true ) === $id, 'Cannot convert to a Layout block.' );
	$body = get_post_field( 'post_content', $id, 'raw' );
	$expect( $matches( BlockSpans::layoutSource( $body ) ) && ! metadata_exists( 'post', $id, ClassicMaps::KEY ), 'Classic to block conversion lost types or left private metadata.' );
	$draft = Conversion::run( $id, 'builder' );
	$expect( ! is_wp_error( $draft ) && $draft !== $id, 'A Block to Classic draft could not be created.' );
	$created[] = $draft;
	$expect( $matches( $view( $draft ) ) && $matches( BlockSpans::layoutSource( get_post_field( 'post_content', $id, 'raw' ) ) ), 'Draft conversion altered the original or flattened the copy.' );
	$expect( Documents::restore( $id ) === $id && Documents::read( $id ) === $first, 'Undo lost typed Classic data.' );
	$submit( $id, $view( $id ), 'block' );
	$expect( $matches( BlockSpans::layoutSource( get_post_field( 'post_content', $id, 'raw' ) ) ), 'The conversion form lost JSON types.' );
	$expect( Conversion::run( $id, 'builder', true ) === $id && $matches( $view( $id ) ), 'In-place conversion did not restore Classic types.' );
	$expect( Conversion::run( $id, 'refresh', true ) === $id && $matches( $view( $id ) ), 'Refreshing the public copy changed the private data.' );

	$request = new WP_REST_Request( 'POST', '/' . Routes::API . '/autosave' );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_body(
		wp_json_encode(
			array(
				'postId'     => $id,
				'base'       => Drafts::version( $id ),
				'panelsData' => $input,
			)
		)
	);
	$point = rest_do_request( $request )->get_data()['draft'] ?? array();
	$expect( isset( $point['token'] ) && ! isset( $point['maps'] ), 'Could not create a private recovery point.' );
	$request = new WP_REST_Request( 'GET', '/' . Routes::API . '/autosave' );
	$request->set_param( 'postId', $id );
	$recovered = rest_do_request( $request )->get_data()['draft'] ?? array();
	$expect( ! isset( $recovered['maps'] ) && $matches( $recovered['panelsData'] ?? null ), 'The recovery point flattened map data.' );
	Drafts::clear( $id, $point['token'] );

	$payload = wp_json_encode(
		array(
			'id'    => $id,
			'nonce' => wp_create_nonce( 'so-panels-' . $id ),
			'data'  => $input,
		)
	);
	$result  = Admin::single()->inline_saving_heartbeat_received( array(), array( 'panels' => $payload ) );
	$expect( isset( $result['panels']['version'] ) && $matches( $view( $id ) ), 'The previous editor’s heartbeat failed.' );
	$before                           = Documents::read( $id );
	$fail                             = static function ( $result, $target, $key ) use ( $id ) {
		return $target === $id && $key === ClassicMaps::KEY ? false : $result;
	};
	$replacement                      = $input;
	$replacement['extension']['name'] = 'Other';
	add_filter( 'update_post_metadata', $fail, 10, 3 );
	try {
		Admin::single()->save( $id, Layout::decode( wp_json_encode( $replacement ) ), '', wp_json_encode( $replacement ) );
		$expect( false, 'A failed metadata write was silently accepted.' );
	} catch ( InvalidArgumentException $error ) {
		$expect( Documents::read( $id ) === $before && $matches( $view( $id ) ), 'The layout was not rolled back after a failed hint write.' );
	} finally {
		remove_filter( 'update_post_metadata', $fail, 10 );
	}
	$outside                           = $before['layout'];
	$outside['extension']['map']['en'] = array( 'Changed externally' );
	update_post_meta( $id, 'panels_data', wp_slash( $outside ) );
	$expect( is_array( $view( $id )['extension']['map']['en'] ) && ! isset( Documents::read( $id )['maps'] ), 'A direct integration update reused stale hints.' );
	delete_post_meta( $id, 'panels_data' );
	$expect( ! metadata_exists( 'post', $id, ClassicMaps::KEY ), 'Orphaned hints survived layout deletion.' );
} finally {
	$_POST = $oldForm;
	foreach ( $created as $createdId ) {
		delete_transient( 'so_panels_draft_' . $originalUser . '_' . $createdId );
		wp_delete_post( $createdId, true );
	}
	if ( $oldMessage === false ) {
		delete_transient( $messageKey );
	} else {
		set_transient( $messageKey, $oldMessage, 90 );
	}
}
WP_CLI::success( "$checks Classic JSON container checks passed." );
