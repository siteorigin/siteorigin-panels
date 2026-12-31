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

	// Classic forms have an early nonce check and a second check after
	// WordPress has written its own fields, including the new password.
	$classic     = static function ( $password, $text, $version ) use ( $id, $doc ) {
		$doc['widgets'][0]['text'] = $text;
		$_POST                     = array(
			'post_ID'                    => (string) $id,
			'action'                     => 'editpost',
			'_sopanels_nonce'            => wp_create_nonce( 'so-panels-' . $id ),
			'so_panels_document_version' => $version,
			'panels_data'                => wp_slash( wp_json_encode( $doc ) ),
			'post_password'              => $password,
		);
	};
	$setPassword = static function ( $password ) use ( $id ) {
		wp_update_post(
			array(
				'ID'            => $id,
				'post_password' => $password,
			)
		);
	};
	$password    = wp_generate_password( 16, false );
	$classic( $password, 'Private tour', Drafts::version( $id ) );
	Admin::single()->checkClassicSave( 'update-post_' . $id, true );
	$setPassword( $password );
	$protected = Documents::read( $id );
	$expect(
		'Private tour' === $protected['layout']['widgets'][0]['text'] &&
		$password === get_post_field( 'post_password', $id, 'raw' ),
		'The same Classic form could not save a password and a widget together.'
	);
	$_POST            = array();
	$prior            = Drafts::version( $id );
	$payload['base']  = $prior;
	$payload['token'] = '';
	$held             = $request( 'POST', $payload )->get_data()['draft']['token'];
	$setPassword( wp_generate_password( 16, false ) );
	$expect( $prior !== Drafts::version( $id ) && Documents::read( $id ) === $protected, 'A Classic password-only change was invisible.' );
	$expect( $request()->get_data()['draft']['stale'] && 409 === $request( 'POST', $payload )->get_status(), 'A protected page accepted the older recovery payload.' );
	$packet = array(
		'id'      => $id,
		'nonce'   => wp_create_nonce( 'so-panels-' . $id ),
		'version' => $prior,
		'data'    => $doc,
	);
	$late   = Admin::single()->inline_saving_heartbeat_received( array(), array( 'panels' => wp_json_encode( $packet ) ) );
	$expect( isset( $late['error'] ) && ! isset( $late['panels'] ) && Documents::read( $id ) === $protected, 'An old inline version bypassed the changed password.' );
	$classic( '', 'Late version', $prior );
	$_POST['so_panels_autosave_token'] = $held;
	Admin::single()->save_post( $id );
	$expect( Documents::read( $id ) === $protected && $request()->get_data()['draft']['token'] === $held, 'The older form replaced the protected page or its recovery copy.' );
	$classic( '', 'Updated tour', Drafts::version( $id ) );
	$_POST['so_panels_autosave_token'] = $held;
	Admin::single()->checkClassicSave( 'update-post_' . $id, true );
	$setPassword( '' );
	$expect(
		'Updated tour' === Documents::read( $id )['layout']['widgets'][0]['text'] &&
		'' === get_post_field( 'post_password', $id, 'raw' ) && null === $request()->get_data()['draft'],
		'The current form could not clear protection along with a widget edit.'
	);

	// A password change in our own form cannot authorize an unrelated
	// audience change that finishes before the widget data is validated.
	$classic( $password, 'Late tour', Drafts::version( $id ) );
	$changeAudience = static function ( $post ) use ( $id ) {
		if ( $id === $post ) {
			$rule = array(
				'target' => 'content',
				'action' => 'disable_logged_out',
			);
			update_post_meta( $id, 'siteorigin_premium_meta', array( 'toggle_visibility' => $rule ) );
		}
	};
	add_action( 'save_post', $changeAudience, 8 );
	try {
		$setPassword( $password );
	} finally {
		remove_action( 'save_post', $changeAudience, 8 );
	}
	$expect(
		'Updated tour' === Documents::read( $id )['layout']['widgets'][0]['text'] &&
		'content' === ( get_post_meta( $id, 'siteorigin_premium_meta', true )['toggle_visibility']['target'] ?? null ),
		'Changing a password bypassed a simultaneous audience change.'
	);
	$_POST = array();
	delete_post_meta( $id, 'siteorigin_premium_meta' );
	$setPassword( '' );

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

	// Core allows two tabs signed in as one author to write the same
	// draft. That includes an autosave to the parent post itself.
	$content = static function ( $text ) use ( $doc ) {
		$doc['widgets'][0]['text'] = $text;
		return '<!-- wp:siteorigin-panels/layout-block ' . serialize_block_attributes( array( 'panelsData' => $doc ) ) . ' /-->';
	};
	$page    = wp_insert_post(
		array(
			'post_author'  => $admin,
			'post_title'   => 'Coastal guide',
			'post_type'    => 'page',
			'post_status'  => 'draft',
			'post_content' => wp_slash( $content( 'Kelp forest' ) ),
		),
		true
	);
	$expect( ! is_wp_error( $page ), 'Could not create the block draft.' );
	$prefix   = $page . ':' . $admin . ':';
	$submit   = static function ( $body, $header = null, $tail = '' ) use ( $page ) {
		$write = new WP_REST_Request( $tail ? 'POST' : 'PUT', '/wp/v2/pages/' . $page . $tail );
		foreach ( is_array( $body ) ? $body : array( 'content' => $body ) as $field => $value ) {
			$write->set_param( $field, $value );
		}
		if ( null !== $header ) {
			$write->set_header( 'X-SiteOrigin-Layout-Base', $header );
		}
		return rest_do_request( $write );
	};
	$latest   = static function ( $response ) use ( $page, $prefix, $expect ) {
		$issued = $response->get_data()['siteoriginDocumentVersion'] ?? null;
		$expect( $response->get_status() < 300 && Drafts::version( $page ) === $issued, 'A write did not acknowledge the actual saved Layout.' );
		return $prefix . $issued;
	};
	$conflict = static function ( $response ) use ( $expect ) {
		$expect(
			409 === $response->get_status() && 'so_layout_changed' === ( $response->get_data()['code'] ?? null ) &&
			! isset( $response->get_data()['siteoriginDocumentVersion'] ),
			'A stale editor should see a conflict without another version to retry.'
		);
	};
	$base     = $prefix . Drafts::version( $page );
	$conflict( $submit( $content( 'Different page' ), $id . ':' . $admin . ':' . Drafts::version( $page ) ) );
	wp_set_current_user( $other );
	$conflict( $submit( $content( 'Different user' ), $base ) );
	wp_set_current_user( 0 );
	$expect( $submit( $content( 'Logged out' ), $base )->get_status() === 401, 'Post permission checks no longer ran first.' );
	wp_set_current_user( $admin );
	$first = $latest( $submit( $content( 'Lighthouse' ), $base ) );
	$expect( $base !== $first, 'The first editor did not change the version.' );
	$expect(
		false === strpos( get_post_field( 'post_content', $page, 'raw' ), '_so_layout_request' ) && ! metadata_exists( 'post', $page, '_so_layout_request' ),
		'A transient write hint leaked into a post.'
	);
	$conflict( $submit( $content( 'Shelter' ), $base ) );
	$conflict( $submit( $content( 'Shelter' ), $base, '/autosaves' ) );
	$conflict( $submit( $content( 'Shelter' ), $base ) );
	$expect( false !== strpos( get_post_field( 'post_content', $page, 'raw' ), 'Lighthouse' ), 'A later request overwrote the first tab.' );

	// Two passwords or two restricted audiences can have identical saved
	// HTML. A late clear must not win just because no text changed.
	$secret   = wp_generate_password( 16, false );
	$previous = $latest( $submit( array( 'password' => wp_generate_password( 16, false ) ), $first ) );
	$changed  = $latest( $submit( array( 'password' => $secret ), $previous ) );
	$expect( $previous !== $changed, 'Replacing a password did not advance the document.' );
	$conflict( $submit( array( 'password' => '' ), $previous ) );
	$expect( get_post_field( 'post_password', $page, 'raw' ) === $secret, 'Another tab cleared the current password.' );
	$first = $latest( $submit( array( 'password' => '' ), $changed ) );
	$expect( '' === get_post_field( 'post_password', $page, 'raw' ), 'The current tab could not remove its password.' );

	$meta = array( 'toggle_visibility' => array( 'target' => 'none' ) );
	update_post_meta( $page, 'siteorigin_premium_meta', $meta );
	$expect( $first === $prefix . Drafts::version( $page ), 'A disabled audience invalidated an ordinary save.' );
	$meta['toggle_visibility'] = array(
		'target' => 'content',
		'action' => 'disable_logged_out',
	);
	update_post_meta( $page, 'siteorigin_premium_meta', $meta );
	$previous                            = $prefix . Drafts::version( $page );
	$before                              = Documents::read( $page );
	$meta['toggle_visibility']['action'] = 'disable_logged_in';
	update_post_meta( $page, 'siteorigin_premium_meta', $meta );
	$changed = $prefix . Drafts::version( $page );
	$expect( $previous !== $changed && Documents::read( $page ) === $before, 'The version missed an audience-only edit.' );
	$meta['custom_body_class'] = array( 'body_classes' => 'coastal' );
	update_post_meta( $page, 'siteorigin_premium_meta', $meta );
	$expect( $changed === $prefix . Drafts::version( $page ), 'Unrelated metadata invalidated the active editor.' );
	$conflict( $submit( $content( 'Unrelated edit' ), $previous ) );
	$conflict( $submit( $content( 'Late parent autosave' ), $previous, '/autosaves' ) );
	$expect( Documents::read( $page ) === $before, 'A stale tab replaced a protected layout.' );
	delete_post_meta( $page, 'siteorigin_premium_meta' );
	$first = $prefix . Drafts::version( $page );

	$next = $latest( $submit( $content( 'Sea cave' ), $first, '/autosaves' ) );
	$expect( $next !== $first, 'The author autosave advanced no version.' );
	$refuse = static function () {
		return new WP_Error( 'needs_review', 'Review this change.', array( 'status' => 422 ) );
	};
	add_filter( 'rest_pre_insert_page', $refuse, 15 );
	$veto = $submit( $content( 'Late veto' ), $next );
	remove_filter( 'rest_pre_insert_page', $refuse, 15 );
	$expect( 422 === $veto->get_status() && ! isset( $veto->get_data()['siteoriginDocumentVersion'] ), 'A veto appeared to advance the version.' );
	add_filter( 'wp_insert_post_empty_content', '__return_true', 98 );
	$empty = $submit( $content( 'Host refused' ), $next );
	remove_filter( 'wp_insert_post_empty_content', '__return_true', 98 );
	$expect( 'empty_content' === ( $empty->get_data()['code'] ?? '' ) && ! isset( $empty->get_data()['siteoriginDocumentVersion'] ), 'Another callback’s veto was mislabeled as a version conflict.' );

	// Finish another real edit inside a delayed validation callback.
	$racing = static function ( $prepared ) use ( &$racing, &$winner, $submit, $content, $next ) {
		remove_filter( 'rest_pre_insert_page', $racing, 17 );
		$winner = $submit( $content( 'Storm petrels' ), $next );
		return $prepared;
	};
	add_filter( 'rest_pre_insert_page', $racing, 17 );
	$conflict( $submit( $content( 'Delayed route' ), $next ) );
	$expect( false !== strpos( get_post_field( 'post_content', $page, 'raw' ), 'Storm petrels' ), 'A slow validation ignored another completed write.' );
	$next  = $latest( $winner );
	$plain = $latest( $submit( '<p>Layout removed</p>', $next ) );
	$conflict( $submit( '<p>Stale copy</p>', $next ) );
	$next = $latest( $submit( $content( 'Layout restored' ), $plain ) );

	// Another request can complete after our write, but before the browser
	// receives its response. Never issue a version for that later edit.
	$after = static function ( $response ) use ( $page, $content, &$issued ) {
		$issued = Drafts::version( $page );
		wp_update_post(
			array(
				'ID'           => $page,
				'post_content' => wp_slash( $content( 'Changed after this write' ) ),
			)
		);
		return $response;
	};
	add_filter( 'rest_request_after_callbacks', $after, 5 );
	$early = $submit( $content( 'Returned edit' ), $next );
	remove_filter( 'rest_request_after_callbacks', $after, 5 );
	$expect( $early->get_status() === 200 && $early->get_data()['siteoriginDocumentVersion'] === $issued && $issued !== Drafts::version( $page ), 'The response exposed a version for a later edit.' );
	$conflict( $submit( $content( 'Outdated reply' ), $prefix . $issued ) );
	$direct = $submit( $content( 'Existing integration' ) );
	$expect( $direct->get_status() === 200 && ! isset( $direct->get_data()['siteoriginDocumentVersion'] ), 'An unmarked REST client changed behavior.' );

	// When an ordinary page gets its first Layout, its last native save
	// may have changed the initial version. Compare the exact saved body,
	// including Unicode and line endings, even on sites without Web Crypto.
	$key       = static function ( $prior ) use ( $prefix ) {
		return $prefix . 'native:' . hash( 'sha256', $prior );
	};
	$rawInsert = static function ( $prior, $query = false ) use ( $prefix, $page, $content ) {
		$write = new WP_REST_Request( 'PUT', '/wp/v2/pages/' . $page );
		$write->set_header( 'X-SiteOrigin-Layout-Base', $prefix . 'native:raw' );
		$write->set_header( 'Content-Type', 'application/json' );
		$params = array( 'content' => $content( 'Northern view' ) );
		if ( $query ) {
			$write->set_query_params( array( 'siteoriginNativeBase' => $prior ) );
		} else {
			$params['siteoriginNativeBase'] = $prior;
		}
		$write->set_body( wp_json_encode( $params ) );
		return rest_do_request( $write );
	};
	$existing  = get_post_field( 'post_content', $page, 'raw' );
	$conflict( $submit( $content( 'Existing post' ), $key( $existing ) ) );
	$conflict( $rawInsert( $existing ) );
	$native = "<!-- wp:paragraph -->\r\n<p>Décembre 午前の散歩</p>\r\n<!-- /wp:paragraph -->";
	$plain  = $submit( $native );
	$expect( $plain->get_status() === 200 && ! isset( $plain->get_data()['siteoriginDocumentVersion'] ), 'Saving a native page unexpectedly issued a token.' );
	$exact = $plain->get_data()['content']['raw'];
	$expect( $exact === get_post_field( 'post_content', $page, 'raw' ), 'The saved native response differs from its stored body.' );
	$conflict( $submit( '<p>Native write</p>', $key( $exact ) ) );
	$conflict( $submit( $content( 'Wrong source' ), $key( $exact . ' ' ) ) );
	$conflict( $rawInsert( $exact . ' ' ) );
	$conflict( $rawInsert( $exact, true ) );
	$conflict( $rawInsert( array( $exact ) ) );
	$expect( $exact === get_post_field( 'post_content', $page, 'raw' ), 'A refused first Layout changed native content.' );
	$filtered = false;
	$inspect  = static function ( $prepared, $request ) use ( &$filtered ) {
		$filtered = ! isset( $request['siteoriginNativeBase'] );
		return $prepared;
	};
	add_filter( 'rest_pre_insert_page', $inspect, 15, 2 );
	$afterRaw = $latest( $rawInsert( $exact ) );
	remove_filter( 'rest_pre_insert_page', $inspect, 15 );
	$expect( $filtered, 'Prior native content was forwarded to other post fields.' );
	$conflict( $rawInsert( $exact ) );
	$latest( $submit( $native, $afterRaw ) );
	$fromNative = static function ( $prepared ) use ( &$fromNative, $submit ) {
		remove_filter( 'rest_pre_insert_page', $fromNative, 17 );
		$submit( '<p>Newer native correction</p>' );
		return $prepared;
	};
	add_filter( 'rest_pre_insert_page', $fromNative, 17 );
	$conflict( $submit( $content( 'First insertion' ), $key( $exact ) ) );
	$corrected = get_post_field( 'post_content', $page, 'raw' );
	$expect( false !== strpos( $corrected, 'Newer native correction' ), 'A competing native save during widget validation was lost.' );
	$firstSave = $latest( $submit( $content( 'First insertion' ), $key( $corrected ), '/autosaves' ) );
	$conflict( $submit( $content( 'Late first insertion' ), $key( $corrected ) ) );
	$latest( $submit( $content( 'Ordinary follow-up' ), $firstSave ) );
	wp_update_post(
		array(
			'ID'          => $page,
			'post_status' => 'publish',
		)
	);
	$prior   = Documents::read( $page );
	$preview = $submit( $content( 'Private draft' ), $base, '/autosaves' );
	$expect( $preview->get_status() < 300 && ! isset( $preview->get_data()['siteoriginDocumentVersion'] ) && Documents::read( $page ) === $prior, 'A revision should not advance or replace a published page.' );
	WP_CLI::success( "$checks classic draft checks passed." );
} finally {
	$_POST = $form;
	remove_filter( 'widget_update_callback', $callback );
	wp_set_current_user( $admin );
	if ( isset( $page ) && is_int( $page ) && $page > 0 ) {
		wp_delete_post( $page, true );
	}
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
