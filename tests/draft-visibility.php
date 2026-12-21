<?php
/** Draft copies keep the source post's WordPress protection across formats. */
use SiteOrigin\Panels\Conversion;
use SiteOrigin\Panels\Documents;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Run as an administrator on a disposable site.' );
}
$checks  = 0;
$created = array();
$expect  = static function ( $test, $message ) use ( &$checks ) {
	if ( ! $test ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
$guard   = null;
try {
	$password = wp_generate_password( 18, false );
	$id       = wp_insert_post(
		wp_slash(
			array(
				'post_type'     => 'page',
				'post_status'   => 'publish',
				'post_title'    => 'Protected itinerary',
				'post_password' => $password,
				'post_content'  => '<p>Member route.</p>',
				'post_excerpt'  => 'Stored walking notes',
			)
		),
		true
	);
	$expect( is_int( $id ) && $id > 0, 'Create the isolated test page.' );
	$created[] = $id;
	$source    = Documents::read( $id );
	$plan      = Conversion::describe( $id );
	$expect( strpos( implode( ' ', $plan['warnings'] ), $password ) === false, 'Review text must not include the password.' );
	$copies = array();
	foreach ( array( 'builder', 'block', 'refresh', 'portable' ) as $format ) {
		$copy = Conversion::run( $copies ? end( $copies ) : $id, $format );
		$expect( is_int( $copy ) && $copy !== $id, 'Create a separate ' . $format . ' draft.' );
		$created[] = $copy;
		$copies[]  = $copy;
		$draft     = get_post( $copy );
		$expect( $draft->post_status === 'draft' && $draft->post_password === $password, 'The ' . $format . ' draft lost its WordPress protection.' );
		$expect( $draft->post_excerpt === 'Stored walking notes' && post_password_required( $draft ), 'The protected draft must still require the original password.' );
	}
	$expect( get_post( $id )->post_status === 'publish' && Documents::read( $id ) === $source, 'Copying leaves the source untouched.' );
	$plan        = Conversion::describe( $id );
	$replacement = wp_generate_password( 18, false );
	global $wpdb;
	$wpdb->update( $wpdb->posts, array( 'post_password' => $replacement ), array( 'ID' => $id ) );
	clean_post_cache( $id );
	$expect( is_wp_error( Conversion::run( $id, 'builder', false, $plan['token'] ) ), 'Changing protection alone invalidates the review.' );

	$private = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_title'   => 'Private field notes',
			'post_status'  => 'private',
			'post_content' => 'Upper ridge',
		),
		true
	);
	$expect( is_int( $private ) && $private > 0, 'Create the private source.' );
	$created[] = $private;
	$plan      = Conversion::describe( $private );
	$expect( ! empty( $plan['warnings'] ), 'Explain publication settings for a private source.' );
	$draft = Conversion::run( $private, 'block' );
	$expect( is_int( $draft ) && $draft !== $private, 'Create a draft copy for review.' );
	$created[] = $draft;
	$expect( get_post_status( $draft ) === 'draft' && get_post_status( $private ) === 'private', 'A private post must not be published by a conversion.' );

	$intercepted = array();
	$guard       = static function ( $data, $post ) use ( &$intercepted ) {
		if ( ( $data['post_type'] ?? '' ) === 'page' && ( $data['post_status'] ?? '' ) === 'draft' ) {
			if ( ! empty( $post['ID'] ) ) {
				$intercepted[] = $post['ID'];
			}
			$data['post_password'] = '';
		}
		return $data;
	};
	add_filter( 'wp_insert_post_data', $guard, 15, 2 );
	$blocked = Conversion::run( $id, 'builder' );
	remove_filter( 'wp_insert_post_data', $guard, 15 );
	if ( is_int( $blocked ) ) {
		$created[] = $blocked;
	}
	$expect( is_wp_error( $blocked ) && ! $intercepted, 'Decline to populate a new draft if a filter cleared its protection.' );
	$expect( get_post( $id )->post_password === $replacement && Documents::read( $id ) === $source, 'Failed conversion must leave the source intact.' );
	$guard = static function ( $data, $post ) use ( &$intercepted ) {
		if ( ! empty( $post['ID'] ) && ( $data['post_type'] ?? '' ) === 'page' && ( $data['post_status'] ?? '' ) === 'draft' ) {
			$intercepted[]         = (int) $post['ID'];
			$data['post_password'] = '';
		}
		return $data;
	};
	add_filter( 'wp_insert_post_data', $guard, 15, 2 );
	$blocked = Conversion::run( $id, 'block' );
	remove_filter( 'wp_insert_post_data', $guard, 15 );
	if ( is_int( $blocked ) ) {
		$created[] = $blocked;
	}
	$expect( is_wp_error( $blocked ) && count( $intercepted ) === 1 && ! get_post( $intercepted[0] ), 'Discard the new draft if a later filter removed its password while saving content.' );
	WP_CLI::success( "$checks draft visibility checks passed." );
} finally {
	if ( $guard ) {
		remove_filter( 'wp_insert_post_data', $guard, 15 );
	}
	foreach ( $created as $id ) {
		wp_delete_post( $id, true );
	}
}
