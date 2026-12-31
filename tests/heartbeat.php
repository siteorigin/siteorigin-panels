<?php
/** A 2.x page can remain open when an administrator upgrades the plugin. */
use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Drafts;
use SiteOrigin\Panels\Documents;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a local administrator test account.' );
}
$owner   = get_current_user_id();
$request = $_POST;
$checks  = 0;
$expect  = static function ( $ok, $message ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
$id      = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_title'  => 'Heartbeat test',
		'post_status' => 'draft',
	)
);
$admin   = Admin::single();
$initial = array( 'unrelated' => 'retained' );
$send    = static function ( $packet ) use ( $admin, $initial ) {
	return $admin->inline_saving_heartbeat_received( $initial, array( 'panels' => wp_json_encode( $packet ) ) );
};
$doc     = array(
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
			'text'        => 'A path \\ to the sea – 海',
			'visual'      => true,
		),
	),
);
try {
	$expect( $id && has_filter( 'heartbeat_received', array( $admin, 'inline_saving_heartbeat_received' ) ) !== false, 'Heartbeat handler present.' );
	$expect( $admin->inline_saving_heartbeat_received( $initial, array() ) === $initial, 'Other heartbeat messages pass unchanged.' );
	$expect( has_filter( 'wp_refresh_nonces', array( $admin, 'refreshPostNonce' ) ) > 10, 'Classic refresh follows the core post nonce callback.' );
	$key      = 'wp-refresh-post-nonces';
	$refresh  = array(
		$key => array(
			'post_id'        => (string) $id,
			'so_panels_user' => (string) $owner,
		),
	);
	$issued   = array( '_wpnonce' => wp_create_nonce( 'update-post_' . $id ) );
	$response = $initial + array( $key => array( 'replace' => $issued ) );
	$renewed  = $admin->refreshPostNonce( $response, $refresh );
	$token    = $renewed[ $key ]['replace']['_sopanels_nonce'] ?? '';
	$expect( wp_verify_nonce( $token, 'so-panels-' . $id ) && ! wp_verify_nonce( $token, 'so-panels-' . ( $id + 1 ) ), 'The replacement is scoped to the current page.' );
	unset( $renewed[ $key ]['replace']['_sopanels_nonce'] );
	$expect( $renewed === $response && $_POST === $request && ! metadata_exists( 'post', $id, 'panels_data' ), 'Refreshing a tab changes neither its layout nor other response fields.' );
	$expect( $admin->refreshPostNonce( $initial, $refresh ) === $initial, 'No replacement without core refresh.' );
	$expired = array( $key => array( 'replace' => array( '_wpnonce' => 'expired' ) ) );
	$expect( $admin->refreshPostNonce( $expired, $refresh ) === $expired, 'A refused core renewal stays refused.' );
	foreach ( array(
		array(),
		array( $key => array( 'post_id' => $id ) ),
		array(
			$key => array(
				'post_id'        => $id,
				'so_panels_user' => $owner + 1,
			),
		),
		array(
			$key => array(
				'post_id'        => $id + 1,
				'so_panels_user' => $owner,
			),
		),
		array(
			$key => array(
				'post_id'        => (string) $id . 'x',
				'so_panels_user' => $owner,
			),
		),
		array(
			$key => array(
				'post_id'        => $id,
				'so_panels_user' => array( $owner ),
			),
		),
	) as $mismatch ) {
		$expect( $admin->refreshPostNonce( $response, $mismatch ) === $response, 'An unrelated request, changed account or mismatched tab cannot renew the builder.' );
	}
	$deny = static function ( $caps, $cap ) {
		return $cap === 'edit_post' ? array( 'do_not_allow' ) : $caps;
	};
	add_filter( 'map_meta_cap', $deny, 100, 2 );
	try {
		$expect( $admin->refreshPostNonce( $response, $refresh ) === $response, 'Losing edit access stops renewal.' );
	} finally {
		remove_filter( 'map_meta_cap', $deny, 100 );
	}
	$packet = array(
		'id'    => (string) $id,
		'data'  => $doc,
		'nonce' => wp_create_nonce( 'save' ),
	);
	$before = Drafts::version( $id );
	$result = $send( $packet );
	$state  = Documents::read( $id );
	$expect( ! isset( $result['error'] ) && $result['unrelated'] === 'retained', 'Old saves keep existing heartbeat client data.' );
	$expect( $state['layout']['widgets'][0]['text'] === $doc['widgets'][0]['text'], 'Escaping and Unicode survive inline saves.' );
	$expect( $result['panels']['version'] === Drafts::version( $id ) && $result['panels']['version'] !== $before, 'The editor can use the new version for its next save.' );
	$expect( $_POST === $request && get_post_status( $id ) === 'draft', 'No global mutation or accidental publishing.' );
	foreach ( array( array( 'nonce' => '' ), array( 'id' => 0 ), array( 'data' => array() ), array( 'version' => $before ) ) as $edits ) {
		$expect( ! empty( $send( $edits + $packet )['error'] ) && Documents::read( $id ) === $state, 'An incomplete or outdated request cannot replace a document.' );
	}
	wp_set_current_user( 0 );
	$expect( ! empty( $send( $packet )['error'] ) && Documents::read( $id ) === $state, 'Editing capability is required.' );
	$expect( $admin->refreshPostNonce( $response, $refresh ) === $response && Documents::read( $id ) === $state, 'A signed-out tab gets no builder nonce.' );
	wp_set_current_user( $owner );
	$packet['data']['widgets'][0]['text'] = 'Second save';
	$packet['nonce']                      = wp_create_nonce( 'so-panels-' . $id );
	$packet['version']                    = Drafts::version( $id );
	$expect( ! isset( $send( $packet )['error'] ) && Documents::read( $id )['layout']['widgets'][0]['text'] === 'Second save', 'A new client with a per-page nonce can save.' );
	delete_post_meta( $id, 'panels_data' );
	$native = '<!-- wp:paragraph --><p>Keep me</p><!-- /wp:paragraph -->';
	Blocks::storePrepared( $id, $native );
	unset( $packet['version'] );
	$expect( isset( $send( $packet )['error'] ) && get_post( $id )->post_content === $native && ! get_post_meta( $id, 'panels_data', true ), 'A stale classic session cannot replace a page switched to native blocks.' );
} finally {
	wp_set_current_user( $owner );
	$_POST = $request;
	if ( $id ) {
		wp_delete_post( $id, true );
	}
}
WP_CLI::success( "$checks heartbeat checks passed." );
