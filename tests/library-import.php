<?php
/** File review through the authenticated WordPress route. */
use SiteOrigin\Panels\Layout;
use SiteOrigin\Panels\Routes;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'This test needs an administrator on a disposable local WordPress site.' );
}

class Panels_Test_File_Note extends WP_Widget {
	public $calls = 0;

	public function __construct() {
		parent::__construct( 'panels-test-file-note', 'File note' );
	}

	public function update( $new_instance, $old_instance ) {
		++$this->calls;
		if ( $old_instance || ! empty( $new_instance['veto'] ) ) {
			return false;
		}
		unset( $new_instance['remove_on_update'] );
		$new_instance['text'] = strtoupper( $new_instance['text'] );
		return $new_instance;
	}
}

$count   = 0;
$expect  = static function ( $ok, $reason ) use ( &$count ) {
	if ( ! $ok ) {
		throw new RuntimeException( $reason );
	}
	++$count;
};
$actor   = get_current_user_id();
$post_id = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_title'  => 'Local file review',
		'post_status' => 'draft',
	)
);
$expect( $post_id > 0, 'Missing local draft.' );
$review   = static function ( $source ) use ( $post_id ) {
	$request           = new WP_REST_Request( 'POST', '/' . Routes::API . '/library/import' );
	$request['source'] = $source;
	$request['postId'] = $post_id;
	return rest_do_request( $request );
};
$instance = new Panels_Test_File_Note();
register_widget( $instance );
$maps     = array(
	'fr' => (object) array(),
	'en' => (object) array( 'Welcome' ),
	'ar' => array(),
);
$example  = array(
	'grids'            => array(
		array(
			'cells' => 1,
			'style' => 'prior-row-class',
		),
	),
	'grid_cells'       => array(
		array(
			'grid'   => 0,
			'weight' => 1,
		),
	),
	'widgets'          => array(
		array(
			'panels_info'      => array(
				'class' => get_class( $instance ),
				'grid'  => 0,
				'cell'  => 0,
			),
			'text'             => 'sea',
			'languages'        => $maps,
			'remove_on_update' => (object) array(),
			'_sow_form_id'     => 'old',
			'more'             => array(
				'_sow_form_timestamp'      => 'old',
				'so_field_container_state' => 'open',
			),
		),
	),
	'name'             => 'Côte',
	'translations'     => $maps,
	'remove_on_filter' => (object) array(),
	'file_check'       => 'valid',
);
$observed = array();
$filter   = static function ( $data, $id ) use ( &$observed ) {
	if ( ! isset( $data['file_check'] ) ) {
		return $data;
	}
	$observed[] = $id;
	switch ( $data['file_check'] ) {
		case 'invalid':
			return false;
		case 'incomplete':
			unset( $data['grid_cells'] );
			break;
		case 'throw':
			throw new RuntimeException( 'Extension error' );
		default:
			unset( $data['remove_on_filter'] );
			$data['added'] = 'Here';
	}
	return $data;
};
add_filter( 'siteorigin_panels_data', $filter, 88, 2 );
try {
	wp_set_current_user( 0 );
	$expect( $review( wp_json_encode( $example ) )->get_status() === 401, 'An anonymous request reached a layout provider.' );
	wp_set_current_user( $actor );
	$deny = static function ( $caps, $action, $user, $args ) use ( $actor, $post_id ) {
		if ( $action === 'edit_post' && $user === $actor && ( $args[0] ?? null ) === $post_id ) {
			return array( 'do_not_allow' );
		}
		return $caps;
	};
	add_filter( 'map_meta_cap', $deny, 90, 4 );
	try {
		$expect( $review( wp_json_encode( $example ) )->get_status() === 403, 'A user without access to this page could request an import.' );
	} finally {
		remove_filter( 'map_meta_cap', $deny, 90 );
	}
	$expect( $review( str_repeat( ' ', 16 * MB_IN_BYTES + 1 ) )->get_status() === 413, 'An oversized file was accepted.' );
	$sparse            = $example;
	$sparse['widgets'] = array( 2 => $example['widgets'][0] );
	$missing           = $example;
	unset( $missing['grid_cells'] );
	$encoded = wp_json_encode( wp_json_encode( wp_json_encode( wp_json_encode( $example ) ) ) );
	foreach ( array( 'null', '0', 'true', 'false', '{}', '[]', '"text"', '{', $encoded, wp_json_encode( $sparse ), wp_json_encode( $missing ) ) as $invalid ) {
		$expect( $review( $invalid )->get_status() === 400, 'An incomplete document reached the import filter.' );
	}
	$expect( ! $observed && ! $instance->calls, 'Rejected files ran a layout or widget callback.' );
	foreach ( array( 'invalid', 'incomplete', 'throw' ) as $case ) {
		$file               = $example;
		$file['file_check'] = $case;
		$expect( $review( wp_json_encode( $file ) )->get_status() === 400, 'An invalid filter result reached the widget.' );
	}
	$expect( ! $instance->calls && array( false, false, false ) === $observed, 'Wrong import context or premature update.' );
	$file                       = $example;
	$file['widgets'][0]['veto'] = true;
	$expect( $review( wp_json_encode( $file ) )->get_status() === 400, 'The review ignored a widget veto.' );
	$empty = $example;
	unset( $empty['widgets'] );
	$reply = $review( wp_json_encode( $empty ) );
	$expect( $reply->get_status() === 200 && $reply->get_data()['panelsData']['widgets'] === array(), 'A row-only layout needs an empty widget list.' );
	$observed        = array();
	$instance->calls = 0;
	$source          = "\xEF\xBB\xBF" . wp_json_encode( wp_json_encode( $example ) );
	$reply           = $review( $source );
	$expect( $reply->get_status() === 200 && $reply->get_headers()['Cache-Control'] === 'private, no-store', 'A double-encoded layout failed review or could be cached.' );
	$doc  = $reply->get_data()['panelsData'];
	$note = $doc['widgets'][0];
	$expect( $instance->calls === 1 && $observed === array( false ) && $note['text'] === 'SEA', 'Expected one historical import and one widget update.' );
	$expect( $doc['name'] === 'Côte' && $doc['added'] === 'Here' && $doc['grids'][0]['style'] === array( 'prior-row-class' ), 'The review lost a name or style migration.' );
	$expect( ! array_key_exists( 'remove_on_filter', $doc ) && ! array_key_exists( 'remove_on_update', $note ), 'Restoring a type returned a removed field.' );
	$expect( ! isset( $note['_sow_form_id'] ) && $note['more'] === array( 'so_field_container_state' => 'closed' ), 'The original form state leaked into the import.' );
	$expect( wp_json_encode( $doc['translations'] ) === wp_json_encode( $maps ) && wp_json_encode( $note['languages'] ) === wp_json_encode( $maps ), 'An empty or numeric map became a list.' );

	$outer            = $empty;
	$outer['widgets'] = array(
		array(
			'panels_info' => array(
				'class' => 'SiteOrigin_Panels_Widgets_Layout',
				'grid'  => 0,
				'cell'  => 0,
			),
			'builder_id'  => 'route-board',
			'panels_data' => wp_json_encode( $sparse ),
		),
	);
	$expect( $review( wp_json_encode( $outer ) )->get_status() === 400, 'A nested widget list had a gap.' );
	$child                       = $example;
	$child['widgets'][0]['info'] = $child['widgets'][0]['panels_info'];
	unset( $child['widgets'][0]['panels_info'] );
	$outer['widgets'][0]['panels_data'] = wp_json_encode( $child );
	$result                             = $review( wp_json_encode( $outer ) )->get_data()['panelsData']['widgets'][0];
	$nested                             = $result['panels_data']['widgets'][0];
	$expect( $result['builder_id'] === 'route-board' && isset( $nested['info'] ) && ! isset( $nested['panels_info'] ), 'File import exposed an older hidden child or changed its identity.' );
	$expect( wp_json_encode( $nested['languages'] ) === wp_json_encode( $maps ) && ! isset( $nested['remove_on_update'] ), 'The nested import changed a field type or revived a removed field.' );

	$named                                      = $example;
	$named['grids']                             = array( 'café' => $example['grids'][0] );
	$named['grid_cells'][0]['grid']             = 'café';
	$named['widgets'][0]['panels_info']['grid'] = 'café';
	$result                                     = $review( wp_json_encode( $named ) )->get_data()['panelsData'];
	$expect( Layout::validate( $result ) && $result['widgets'][0]['panels_info']['grid'] === 0, 'A named row was not rebased for a new page.' );
	$expect( ! metadata_exists( 'post', $post_id, 'panels_data' ) && get_post_field( 'post_content', $post_id ) === '' && get_post_status( $post_id ) === 'draft', 'Review changed the receiving page.' );
} finally {
	wp_set_current_user( $actor );
	remove_filter( 'siteorigin_panels_data', $filter, 88 );
	unregister_widget( $instance );
	wp_delete_post( $post_id, true );
}
WP_CLI::success( "$count file import checks passed." );
