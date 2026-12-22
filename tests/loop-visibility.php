<?php
/** Check read access on actual posts before themes receive loop results. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a local administrator test account.' );
}

$checks = 0;
$expect = static function ( $ok, $note ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $note );
	}
	++$checks;
};
$owner  = get_current_user_id();
$posts  = array();
$media  = array();
$calls  = array();
$watch  = static function ( $caps, $permission, $user, $args ) use ( &$calls ) {
	if ( $permission === 'read_post' ) {
		$calls[] = array( $user, $args[0] );
	}
	return $caps;
};
$can    = static function ( $row ) {
	return SiteOrigin_Panels_Widgets_PostLoop::viewer_can_read( $row );
};
try {
	foreach ( array( 'publish', 'private', 'draft' ) as $state ) {
		$id = wp_insert_post(
			array(
				'post_type'   => 'post',
				'post_status' => $state,
				'post_title'  => 'Harbour ' . $state,
			),
			true
		);
		$expect( ! is_wp_error( $id ) && $id > 0, 'Create a post with this status.' );
		$posts[ $state ] = $id;
		$file            = wp_insert_attachment(
			array(
				'post_title'     => 'Notice ' . $state,
				'post_status'    => 'inherit',
				'post_mime_type' => 'text/plain',
			),
			false,
			$id,
			true
		);
		$expect( ! is_wp_error( $file ) && $file > 0 && get_post_status( $file ) === $state, 'Media must inherit its parent status.' );
		$media[ $state ] = $file;
	}
	foreach ( array( $owner, 0 ) as $viewer ) {
		wp_set_current_user( $viewer );
		foreach ( array( $posts, $media ) as $set ) {
			foreach ( $set as $state => $id ) {
				$public   = $state === 'publish';
				$readable = $public || current_user_can( 'read_post', $id );
				if ( ! $viewer && ! $public ) {
					$expect( ! $readable, "The guest must not have access to $state." );
				}
				$candidates = array(
					get_post( $id ),
					$id,
					'00' . $id,
					(object) array(
						'ID'          => $id,
						'post_parent' => 0,
					),
					(object) array(
						'ID'          => $id,
						'post_status' => $public ? 'private' : 'publish',
					),
				);
				foreach ( $candidates as $position => $row ) {
					$calls = array();
					add_filter( 'map_meta_cap', $watch, 99, 4 );
					try {
						$expect( $can( $row ) === $readable, "The $state result changed with query shape $position." );
					} finally {
						remove_filter( 'map_meta_cap', $watch, 99 );
					}
					$expect( $public ? ! $calls : in_array( array( $viewer, $id ), $calls, true ), "Wrong capability checks on $state shape $position." );
				}
			}
		}
		$id = $posts['publish'];
		foreach ( array( 0, -1, false, null, array( $id ), new stdClass(), $id . '.22', $id . 'e0', PHP_INT_MAX . '2', (object) array( 'ID' => $id . '.1' ) ) as $index => $invalid ) {
			$expect( ! $can( $invalid ), "An invalid loop result selected a real post at $index." );
		}
	}
	wp_set_current_user( $owner );
	$changed = wp_update_post(
		array(
			'ID'          => $posts['publish'],
			'post_status' => 'private',
		),
		true
	);
	$expect( $changed === $posts['publish'], 'Make the parent private.' );
	wp_set_current_user( 0 );
	$expect( ! $can( $media['publish'] ), 'A previous public lookup must not be reused after a parent changes.' );
} finally {
	wp_set_current_user( $owner );
	foreach ( $media as $id ) {
		wp_delete_attachment( $id, true );
	}
	foreach ( $posts as $id ) {
		wp_delete_post( $id, true );
	}
}
$expect( ! $can( $posts['publish'] ) && ! $can( (object) array( 'ID' => $media['publish'] ) ), 'Drop a record that disappeared between the query and rendering.' );
WP_CLI::success( "$checks loop visibility checks passed." );
