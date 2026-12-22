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

	// A retention policy can deliberately refuse to delete a failed draft.
	// Returning the post from the filter resembles a successful deletion.
	$veto    = static function ( $decision, $post ) use ( &$intercepted ) {
		return in_array( $post->ID, $intercepted, true ) ? $post : $decision;
	};
	$events  = array();
	$observe = static function ( $target, $from, $to ) use ( &$events ) {
		$events[] = array( $target, $from, $to );
	};
	add_action( 'siteorigin_panels_converted', $observe, 10, 3 );
	try {
		add_filter( 'pre_delete_post', $veto, 10, 2 );
		add_filter( 'wp_insert_post_data', $guard, 15, 2 );
		try {
			$blocked = Conversion::run( $id, 'block' );
		} finally {
			remove_filter( 'wp_insert_post_data', $guard, 15 );
			remove_filter( 'pre_delete_post', $veto, 10 );
		}
		$retained = end( $intercepted );
		if ( $retained && ! in_array( $retained, $created, true ) ) {
			$created[] = $retained;
		}
		$expect( ! $events && is_wp_error( $blocked ) && $blocked->get_error_code() === 'so_conversion_cleanup', 'Report the retained draft without sending a completion event.' );
		clean_post_cache( $retained );
		$expect( get_post_status( $retained ) === 'draft' && get_post( $retained )->post_password === $replacement, 'Keep the unfinished draft protected when removal is vetoed.' );
		$next = Conversion::run( $id, 'block' );
		if ( is_int( $next ) ) {
			$created[] = $next;
		}
		$expect( is_int( $next ) && $next !== $retained && $events === array( array( $next, $id, 'block' ) ), 'A retry creates its own draft and notifies listeners once.' );
		$expect( get_post_status( $retained ) === 'draft' && Documents::read( $id ) === $source, 'Leave the retained draft and original alone on retry.' );
	} finally {
		remove_action( 'siteorigin_panels_converted', $observe, 10 );
	}

	// A conversion in place has no reason to change the rest of a page.
	// Exercise a content filter after both the post and layout have been read.
	foreach ( array( 'block', 'builder' ) as $format ) {
		$baseline = array(
			'post_type'     => 'page',
			'post_status'   => 'publish',
			'post_title'    => "L'heure du départ",
			'post_name'     => 'ferry-times-' . wp_generate_uuid4(),
			'post_password' => $password,
			'post_content'  => '<!-- wp:paragraph --><p>Evening ferry</p><!-- /wp:paragraph -->',
			'post_excerpt'  => 'Passes \\ groups',
			'menu_order'    => 6,
		);
		$page     = wp_insert_post( wp_slash( $baseline ), true );
		$expect( is_int( $page ) && $page > 0, 'Create the protected page.' );
		$created[] = $page;
		$read      = static function () use ( $page ) {
			clean_post_cache( $page );
			$fields = get_object_vars( get_post( $page ) );
			unset( $fields['post_modified'], $fields['post_modified_gmt'] );
			return array( $fields, Documents::read( $page ), get_post_meta( $page, Documents::BACKUP, true ) );
		};
		$old       = $read();
		$token     = Conversion::describe( $page )['token'];
		$columns   = array(
			'post_password' => '',
			'post_title'    => 'Title changed by a save listener',
			'post_status'   => 'draft',
			'post_parent'   => $id,
			'post_author'   => 0,
			'post_excerpt'  => '',
			'post_name'     => 'unrelated-permalink',
			'menu_order'    => 7,
		);
		foreach ( $columns as $field => $change ) {
			$ran   = false;
			$guard = static function ( $data, $request ) use ( $field, $change, $page, &$ran ) {
				if ( (int) ( $request['ID'] ?? 0 ) === $page ) {
					$ran            = true;
					$data[ $field ] = $change;
				}
				return $data;
			};
			add_filter( 'wp_insert_post_data', $guard, 300, 2 );
			try {
				$failed = Conversion::run( $page, $format, true, $token );
			} finally {
				remove_filter( 'wp_insert_post_data', $guard, 300 );
			}
			$expect( $ran && is_wp_error( $failed ) && $failed->get_error_code() === 'so_refresh_filtered', "Detect a change to $field during $format conversion." );
			$expect( $read() === $old, "Leave the original post, layout and backup alone after a filtered $field." );
		}
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_title' => 'Later heading' ), array( 'ID' => $page ) );
		$latest = $read();
		$stale  = Conversion::run( $page, $format, true, $token );
		$expect( is_wp_error( $stale ) && $stale->get_error_code() === 'so_conversion_stale' && $latest === $read(), 'A new title alone invalidates a review even within one second.' );

		$slug = static function ( $value, $target ) use ( $page ) {
			return (int) $target === $page ? 'other-language-page' : $value;
		};
		add_filter( 'wp_unique_post_slug', $slug, 10, 2 );
		try {
			$expect( Conversion::run( $page, $format, true ) === $page && get_post( $page )->post_name === $baseline['post_name'], "Keep the permalink through a translated $format conversion." );
			$expect( Documents::restore( $page ) === $page && get_post( $page )->post_name === $baseline['post_name'], 'The undo uses the same permalink.' );
			$expect( wp_unique_post_slug( 'probe', $page, 'publish', 'page', 0 ) === 'other-language-page', 'Restore the translation filter after conversion.' );
		} finally {
			remove_filter( 'wp_unique_post_slug', $slug, 10 );
		}
	}
	// Deleting a rejected copy after insertion would still notify publication
	// listeners. Observe status transitions at both stages of each draft.
	$actor   = get_current_user_id();
	$changes = array(
		'post_password' => '',
		'post_status'   => 'publish',
		'post_author'   => 0,
		'post_type'     => 'post',
	);
	foreach ( array(
		'builder'  => $id,
		'block'    => $id,
		'refresh'  => $copies[1],
		'portable' => $copies[1],
	) as $mode => $sourceID ) {
		$expected = get_post( $sourceID );
		foreach ( array( 'insert', 'update' ) as $phase ) {
			foreach ( $changes as $column => $proposal ) {
				$label       = "$mode $phase $column";
				$altered     = false;
				$transitions = array();
				$guard       = static function ( $data, $input ) use ( $sourceID, $phase, $column, $proposal, &$altered ) {
					if ( ( $data['post_type'] ?? null ) === 'page' && ( $data['post_status'] ?? null ) === 'draft' &&
						(int) ( $input['ID'] ?? 0 ) !== $sourceID && empty( $input['ID'] ) === ( $phase === 'insert' ) ) {
						$altered         = true;
						$data[ $column ] = $proposal;
					}
					return $data;
				};
				$watch       = static function ( $next, $prior, $post ) use ( $sourceID, &$transitions ) {
					if ( in_array( $post->post_type, array( 'post', 'page' ), true ) && $post->ID !== $sourceID ) {
						$transitions[] = clone $post;
					}
				};
				add_filter( 'wp_insert_post_data', $guard, 900, 2 );
				add_action( 'transition_post_status', $watch, 10, 3 );
				try {
					$result = Conversion::run( $sourceID, $mode );
				} finally {
					remove_action( 'transition_post_status', $watch, 10 );
					remove_filter( 'wp_insert_post_data', $guard, 900 );
				}
				if ( is_int( $result ) && $result !== $sourceID ) {
					$created[] = $result;
				}
				$expect( $altered && is_wp_error( $result ) && $transitions, "Reject the filtered draft at $label." );
				foreach ( $transitions as $event ) {
					$empty = $event->post_title === '' && $event->post_excerpt === '' && $event->post_content === '';
					$expect( $event->post_status === 'draft' && $event->post_type === 'page' && (int) $event->post_author === $actor, "Never notify a different author, status or post type at $label." );
					$expect( $empty || $event->post_password === $expected->post_password, "A notification received unprotected source material at $label." );
					$expect( ! get_post( $event->ID ), "Remove the unfinished draft at $label." );
				}
				$expect( get_post( $sourceID )->post_content === $expected->post_content, "Do not alter the source at $label." );
			}
		}
	}
	WP_CLI::success( "$checks draft visibility checks passed." );
} finally {
	if ( $guard ) {
		remove_filter( 'wp_insert_post_data', $guard, 15 );
	}
	foreach ( $created as $id ) {
		wp_delete_post( $id, true );
	}
}
