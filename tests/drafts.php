<?php
/** Recovery points must survive a competing save without ever publishing a draft. */
use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\Drafts;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\Routes;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'This test requires a local site and an administrator.' );
}
$checks  = 0;
$expect  = static function ( $condition, $details ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( $details );
	}
	++$checks;
};
$admin   = get_current_user_id();
$form    = $_POST;
$note    = 'so_panels_message_' . $admin;
$oldNote = get_transient( $note );
$id      = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_title'   => 'Private recovery test',
		'post_content' => 'Original',
		'post_status'  => 'draft',
	),
	true
);
$expect( ! is_wp_error( $id ), 'Could not create a draft.' );
$other    = wp_insert_user(
	array(
		'user_login' => 'draft_' . wp_generate_uuid4(),
		'user_pass'  => wp_generate_password(),
		'role'       => 'editor',
	)
);
$doc      = array(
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
				'raw'   => true,
			),
			'text'        => 'Saved at noon',
		),
	),
	'extension'  => array(
		'a' => 'tag=beach&author=4',
		'b' => 'One\\Two',
	),
);
$request  = static function ( $method = 'GET', $fields = array() ) use ( $id ) {
	$query = new WP_REST_Request( $method, '/' . Routes::API . '/autosave' );
	$query->set_query_params( array( 'postId' => $id ) + ( 'GET' === $method ? $fields : array() ) );
	if ( $fields && 'GET' !== $method ) {
		$query->set_header( 'Content-Type', 'application/json' );
		$query->set_body( wp_json_encode( $fields ) );
	}
	return rest_do_request( $query );
};
$updates  = 0;
$callback = static function ( $value ) use ( &$updates ) {
	++$updates;
	return $value;
};
add_filter( 'widget_update_callback', $callback );
try {
	$expect( ! is_wp_error( $other ), 'Could not create a second editor.' );
	$base     = Drafts::version( $id );
	$original = Documents::read( $id );
	$expect( $request()->get_data() === array( 'draft' => null ), 'A new draft had a recovery copy.' );
	$expect(
		$request(
			'POST',
			array(
				'base'       => $base,
				'panelsData' => array( 'grids' => array() ),
			)
		)->get_status() === 400,
		'Partial layout replaced a draft.'
	);
	$payload = array(
		'base'       => $base,
		'panelsData' => $doc,
	);
	$result  = $request( 'POST', $payload );
	$expect( $result->get_status() === 200, 'Saving a recovery copy failed.' );
	$first = $result->get_data()['draft'];
	$expect( ! empty( $first['token'] ) && ! isset( $first['panelsData'] ) && ! $first['stale'], 'Unexpected recovery acknowledgement.' );
	$loaded = $request();
	$expect( $loaded->get_data()['draft']['panelsData'] === $doc && strpos( $loaded->get_headers()['Cache-Control'], 'no-store' ) !== false, 'Stored text, backslashes or privacy changed.' );
	wp_set_current_user( $other );
	$expect( $request()->get_data() === array( 'draft' => null ), 'A coauthor saw another editor’s recovery copy.' );
	$tab = array( 'editorUser' => $admin );
	$expect( $request( 'POST', $payload + $tab )->get_status() === 403 && $request()->get_data() === array( 'draft' => null ), 'An old tab copied its pending changes to the new account.' );
	$theirs = $request( 'POST', $payload )->get_data()['draft'];
	$expect( $theirs['token'] !== $first['token'], 'Coauthors shared a recovery token.' );
	$expect( $request( 'GET', $tab )->get_status() === 403 && $request( 'DELETE', $tab + array( 'token' => $theirs['token'] ) )->get_status() === 403, 'An old tab could read or remove the new account’s draft.' );
	$expect( $request( 'GET', array( 'editorUser' => $other ) )->get_data()['draft']['token'] === $theirs['token'], 'A matching editor lost their draft.' );
	$expect( $request( 'GET', array( 'editorUser' => $other . 'x' ) )->get_status() === 400, 'A partial account ID matched the new account.' );
	wp_set_current_user( 0 );
	$expect( $request()->get_status() === 401 && $request( 'POST', $payload )->get_status() === 401, 'Anonymous editor request accepted.' );
	wp_set_current_user( $admin );
	$expect( $request( 'GET', $tab )->get_data()['draft']['token'] === $first['token'], 'The original account lost access to its recovery copy.' );
	$payload['panelsData']['widgets'][0]['text'] = 'Saved after lunch';
	$expect( $request( 'POST', $payload + array( 'token' => '' ) )->get_status() === 409, 'A new session overwrote its own older recovery point.' );
	$payload['token'] = $first['token'];
	$second           = $request( 'POST', $payload )->get_data()['draft'];
	$expect( $second['token'] !== $first['token'] && $request( 'POST', $payload )->get_status() === 409, 'An older autosave could replace the newest one.' );
	$expect( $request( 'DELETE', array( 'token' => $first['token'] ) )->get_status() === 409, 'An older tab cleared a newer copy.' );
	$expect( $request()->get_data()['draft']['token'] === $second['token'], 'Draft after lunch disappeared.' );
	$expect( ! $updates && $original === Documents::read( $id ) && get_post_status( $id ) === 'draft', 'Recovery updated a widget or changed the underlying post.' );
	// A Heartbeat takeover can happen before the old editor gets its next tick.
	$locked = time() . ':' . $other;
	update_post_meta( $id, '_edit_lock', $locked );
	$_POST = array(
		'post_ID'                    => (string) $id,
		'action'                     => 'editpost',
		'_sopanels_nonce'            => wp_create_nonce( 'so-panels-' . $id ),
		'so_panels_document_version' => $base,
		'so_panels_autosave_token'   => $second['token'],
		'panels_data'                => wp_slash( wp_json_encode( $doc ) ),
	);
	$expect( (int) wp_check_post_lock( $id ) === $other, 'The second user did not take the post lock.' );
	Admin::single()->save_post( $id );
	$expect( ! $updates && Documents::read( $id ) === $original, 'A locked Classic save ran widget updates or wrote the page.' );
	$expect( $request()->get_data()['draft']['token'] === $second['token'], 'A locked save removed the recovery point.' );
	$expect( is_wp_error( Admin::single()->save( $id, $doc ) ), 'An explicit save ignored a competing post lock.' );
	$_POST['panels_data'] = 'false';
	Admin::single()->save_post( $id );
	$expect( $request()->get_data()['draft']['token'] === $second['token'], 'A locked revert removed the recovery point.' );
	$expect( get_post_meta( $id, '_edit_lock', true ) === $locked && Documents::read( $id ) === $original, 'A rejected update changed the post or its lock.' );
	$_POST['panels_data'] = wp_slash( wp_json_encode( $doc ) );
	delete_post_meta( $id, '_edit_lock' );
	$takeover = static function ( $data ) use ( $id, $locked ) {
		update_post_meta( $id, '_edit_lock', $locked );
		return $data;
	};
	add_filter( 'siteorigin_panels_data_pre_save', $takeover );
	try {
		Admin::single()->save_post( $id );
	} finally {
		remove_filter( 'siteorigin_panels_data_pre_save', $takeover );
	}
	$expect( get_post_meta( $id, '_edit_lock', true ) === $locked, 'The late takeover did not run.' );
	$expect( $original === Documents::read( $id ) && $request()->get_data()['draft']['token'] === $second['token'], 'A takeover during validation still saved the page.' );
	delete_post_meta( $id, '_edit_lock' );
	$_POST = array();
	wp_update_post(
		array(
			'ID'           => $id,
			'post_content' => 'Edited in another tab',
		)
	);
	$expect( $request()->get_data()['draft']['stale'] === true, 'An intervening save was not detected.' );
	$expect( $request( 'POST', $payload )->get_status() === 409, 'Delayed autosave replaced the latest changes.' );
	$_POST = array(
		'_sopanels_nonce'            => wp_create_nonce( 'so-panels-' . $id ),
		'so_panels_document_version' => $base,
		'so_panels_autosave_token'   => $second['token'],
		'panels_data'                => wp_slash( wp_json_encode( $doc ) ),
	);
	wp_update_post(
		array(
			'ID'           => $id,
			'post_content' => 'Outdated content',
		)
	);
	$expect( get_post_field( 'post_content', $id, 'raw' ) === 'Edited in another tab' && ! get_post_meta( $id, 'panels_data', true ), 'An outdated form changed the page.' );
	$expect( get_transient( $note ) && $request()->get_data()['draft']['stale'], 'A conflict failed to retain the recovery copy or explain the refusal.' );
	$_POST['so_panels_document_version'] = Drafts::version( $id );
	update_post_meta( $id, '_edit_lock', time() . ':' . $admin );
	wp_update_post(
		array(
			'ID'           => $id,
			'post_content' => 'Form copy',
		)
	);
	$expect( $request()->get_data() === array( 'draft' => null ), 'Successful explicit save left a recovery notice.' );
	$expect( strpos( get_post_field( 'post_content', $id, 'raw' ), 'Saved at noon' ) !== false && get_post_status( $id ) === 'draft', 'Explicit save was not applied correctly.' );
	wp_set_current_user( $other );
	$expect( $request()->get_data()['draft']['token'] === $theirs['token'], 'Successful save cleared another editor’s copy.' );
	$expect( $request( 'DELETE', array( 'token' => $theirs['token'] ) )->get_data() === array( 'draft' => null ), 'Discard failed.' );
	wp_set_current_user( $admin );
	$_POST        = array();
	$before_title = get_post_field( 'post_title', $id, 'raw' );
	$before_rest  = Documents::read( $id );
	update_post_meta( $id, '_edit_lock', $locked );
	$save_title = static function ( $path, $title ) use ( $id ) {
		$edit = new WP_REST_Request( 'POST', '/wp/v2/pages/' . $id . $path );
		$edit->set_param( 'title', $title );
		return rest_do_request( $edit );
	};
	$refused    = $save_title( '', 'Late title from the previous editor' );
	$expect( 409 === $refused->get_status() && 'so_write_locked' === $refused->get_data()['code'], 'The REST endpoint ignored a lock on an existing layout.' );
	$autosave = $save_title( '/autosaves', 'Recover this edit privately' );
	$revision = wp_get_post_autosave( $id, $admin );
	$expect( $autosave->get_status() < 300 && $revision && 'Recover this edit privately' === $revision->post_title, 'The author did not get a private autosave revision.' );
	$expect( get_post_field( 'post_title', $id, 'raw' ) === $before_title && Documents::read( $id ) === $before_rest, 'An autosave overwrote the locked parent.' );
	$expect( get_post_meta( $id, '_edit_lock', true ) === $locked, 'A late REST save took the lock back.' );
	update_post_meta( $id, '_edit_lock', '1:' . $other );
	$unlocked = $save_title( '', 'Ready to edit again' );
	$expect( $unlocked->get_status() < 300 && 'Ready to edit again' === get_post_field( 'post_title', $id, 'raw' ), 'An expired lock prevented normal editing.' );
	WP_CLI::success( "$checks classic draft checks passed." );
} finally {
	$_POST = $form;
	remove_filter( 'widget_update_callback', $callback );
	wp_set_current_user( $admin );
	wp_delete_post( $id, true );
	if ( ! is_wp_error( $other ) ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $other );
	}
	if ( $oldNote ) {
		set_transient( $note, $oldNote, 90 );
	} else {
		delete_transient( $note );
	}
}
