<?php
/** WordPress, multilingual slugs and the two independent event integrations. */
use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\Events;
use SiteOrigin\Panels\Plugin;
use SiteOrigin\Panels\Settings;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a disposable local site with an administrator.' );
}
$expect   = static function ( $condition, $failure ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( $failure );
	}
	++$checks;
};
$checks   = 0;
$enabled  = true;
$settings = static function ( $values ) use ( &$enabled ) {
	$values['copy-content'] = $enabled;
	$values['post-types']   = array( 'event', 'page', 'event-recurring', 'event_listing' );
	return $values;
};
add_filter( 'siteorigin_panels_settings', $settings );
Settings::single()->clear_cache();
$created  = array();
$create   = static function ( $type = 'page' ) use ( &$created ) {
	$post = wp_insert_post(
		array(
			'post_type'    => $type,
			'post_status'  => 'publish',
			'post_title'   => 'A trail in the forest',
			'post_content' => 'Before the hike',
		),
		true
	);
	if ( is_wp_error( $post ) ) {
		throw new RuntimeException( $post->get_error_message() );
	}
	$created[] = $post;
	return $post;
};
$document = array(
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
				'class' => 'WP_Widget_Custom_HTML',
			),
			'content'     => '<p>Meet at the ranger\'s hut \\ forêt 🏕</p>',
		),
	),
);
$original = $GLOBALS['post'] ?? null;
$admin    = Admin::single();
$observed = array();
$method   = static function ( $value, $post, $id, $data ) use ( &$observed ) {
	$observed[ $id ] = array( $value, $post->post_content, $data );
	return $value;
};
add_filter( 'siteorigin_panels_copy_content_update_method', $method, 20, 4 );
$slug      = static function () {
	return 'an-unrelated-translated-slug';
};
$providers = array( 'core' );
try {
	$id   = $create();
	$name = get_post_field( 'post_name', $id );
	add_filter( 'wp_unique_post_slug', $slug );
	$actual = $admin->save( $id, $document );
	$post   = get_post( $id );
	$expect( $post->post_name === $name && $name !== '', 'Content sync changed a published page slug.' );
	$expect( strpos( $post->post_content, "ranger's hut \\ forêt" ) !== false, 'Portable copy lost a slash, apostrophe or accented letter.' );
	$expect( $observed[ $id ] === array( 'wp_update_post', $post->post_content, $actual ), 'An extension did not see the canonical copy.' );
	$expect( wp_unique_post_slug( 'after', $id, 'publish', 'page', 0 ) === 'an-unrelated-translated-slug', 'The slug lock leaked out of the save.' );
	remove_filter( 'wp_unique_post_slug', $slug );
	$enabled = false;
	Settings::single()->clear_cache();
	$new                          = $document;
	$new['widgets'][0]['content'] = 'Different text';
	$admin->copy_content_to_post( $post, $id, $new );
	$expect( get_post( $id )->post_content === $post->post_content && $post->post_content === $observed[ $id ][1], 'Disabled mirror changed the post.' );
	$enabled = true;
	Settings::single()->clear_cache();
	$admin->copy_content_to_post( $post, $id, $new );
	$expect( get_post( $id )->post_content === $post->post_content && strpos( $post->post_content, 'Different text' ) !== false, 'Public content mirror failed.' );

	if ( function_exists( 'wpem_get_event_description' ) ) {
		$providers[] = 'WP Event Manager';
		$listing     = $create( 'event_listing' );
		update_post_meta( $listing, 'panels_data', wp_slash( $document ) );
		$GLOBALS['post'] = get_post( $listing );
		setup_postdata( $GLOBALS['post'] );
		$expect( strpos( wpem_get_event_description( $listing ), 'id="pl-' . $listing . '"' ) !== false, 'New description hook was ignored.' );
		$expect( strpos( apply_filters( 'display_event_description', 'Old description' ), 'ranger' ) !== false, 'Classic description hook was ignored.' );

		// Current templates run the overview through a different, shared filter.
		if ( function_exists( 'wpem_get_event_manager_template_part' ) ) {
			$bulletin = $create( 'post' );
			wp_update_post(
				array(
					'ID'         => $bulletin,
					'post_title' => 'New trail bulletin',
				)
			);
			$news                            = $document;
			$news['grids'][0]['cells']       = 2;
			$news['grid_cells'][0]['weight'] = 0.5;
			$news['grid_cells'][]            = $news['grid_cells'][0];
			$news['widgets'][]               = array(
				'panels_info' => array(
					'grid'  => 0,
					'cell'  => 1,
					'class' => 'WP_Widget_Recent_Posts',
				),
				'title'       => 'Trail updates',
				'number'      => 5,
			);
			$overview                        = static function ( $id ) {
				$GLOBALS['post'] = get_post( $id );
				setup_postdata( $GLOBALS['post'] );
				ob_start();
				try {
					wpem_get_event_manager_template_part( 'content-single', 'event_listing' );
					return ob_get_contents();
				} finally {
					ob_end_clean();
				}
			};
			foreach ( array( true, false ) as $mirror ) {
				$event = $create( 'event_listing' );
				update_post_meta( $event, '_event_start_date', gmdate( 'Y-m-d', time() + DAY_IN_SECONDS ) );
				update_post_meta( $event, '_event_end_date', gmdate( 'Y-m-d', time() + DAY_IN_SECONDS * 2 ) );
				if ( $mirror ) {
					$admin->save( $event, $news );
				} else {
					wp_update_post(
						array(
							'ID'           => $event,
							'post_content' => '',
						)
					);
					update_post_meta( $event, 'panels_data', wp_slash( $news ) );
				}
				$source = get_post( $event )->post_content;
				$saved  = get_post_meta( $event, 'panels_data', true );
				$expect( $mirror === ( '' !== $source ) && strpos( $source, 'New trail bulletin' ) === false, 'Expected a static event copy or an empty body.' );
				$body = $overview( $event );
				$expect( substr_count( $body, 'id="pl-' . $event . '"' ) === 1 && strpos( $body, 'ranger' ) !== false && strpos( $body, 'New trail bulletin' ) !== false, 'The event overview lost a live column or duplicated the layout.' );
				$expect( get_the_ID() === $event && get_post( $event )->post_content === $source && get_post_meta( $event, 'panels_data', true ) === $saved, 'Reading the event changed the current post or saved data.' );
				foreach ( array( '', 'Organizer notes', $source ) as $other ) {
					$expect( strpos( apply_filters( 'wpem_the_content', $other ), 'New trail bulletin' ) === false, 'A venue or organizer inherited the event layout.' );
				}
				// A second event can render inside an overview. It has its own body.
				do_action( 'single_event_overview_start' );
				try {
					$outer = $GLOBALS['post'];
					$expect( strpos( apply_filters( 'wpem_the_content', 'Venue map' ), 'Venue map' ) !== false, 'Unrelated content inside the overview was replaced.' );
					$nested = $overview( $listing );
					$expect( strpos( $nested, 'id="pl-' . $listing . '"' ) !== false && strpos( $nested, 'New trail bulletin' ) === false, 'The nested event used the parent layout.' );
					$GLOBALS['post'] = $outer;
					setup_postdata( $outer );
					$expect( strpos( apply_filters( 'wpem_the_content', $source ), 'New trail bulletin' ) !== false, 'A nested event consumed the outer overview.' );
					$expect( strpos( apply_filters( 'wpem_the_content', $source ), 'New trail bulletin' ) === false, 'The same overview rendered twice.' );
				} finally {
					do_action( 'single_event_overview_end' );
				}
				wp_update_post(
					array(
						'ID'            => $event,
						'post_password' => wp_generate_password( 12 ),
					)
				);
				$locked = $overview( $event );
				$expect( strpos( $locked, 'New trail bulletin' ) === false && strpos( $locked, 'ranger' ) === false, 'Protected event content appeared in the overview.' );
			}
			$providers[] = 'event listing template';
			$details     = require __DIR__ . '/access/event-description.php';
			$details( $create, $expect, $news );
		}
	}

	if ( defined( 'EM_VERSION' ) && class_exists( 'EM_Event' ) ) {
		$providers[]             = 'Events Manager';
		$event                   = new EM_Event();
		$event->event_owner      = get_current_user_id();
		$event->event_name       = 'SiteOrigin event ' . wp_generate_uuid4();
		$event->post_content     = 'Time and directions';
		$event->event_start_date = gmdate( 'Y-m-d', time() + DAY_IN_SECONDS * 30 );
		$event->event_end_date   = $event->event_start_date;
		$event->event_start_time = '14:00:00';
		$event->event_end_time   = '15:00:00';
		$event->event_timezone   = 'Africa/Johannesburg';
		$event->event_status     = 1;
		$event->location_id      = 0;
		$event->force_status     = 'publish';
		$ok                      = $event->save();
		$source                  = (int) $event->post_id;
		if ( $source ) {
			$created[] = $source;
		}
		$expect( $ok && $source && get_post_status( $source ) === 'publish', 'Cannot create a live event.' );
		$published = get_post( $source );
		$second    = 0;
		$count     = static function ( $target ) use ( $source, &$second ) {
			if ( $target === $source ) {
				++$second;
			}
		};
		add_action( 'save_post', $count );
		$actual = $admin->save( $source, $document );
		remove_action( 'save_post', $count );
		$expect( get_post_status( $source ) === 'publish' && get_post( $source )->post_name === $published->post_name && ! $second, 'Event was republished, renamed or returned to draft.' );
		$expect( $observed[ $source ][0] === 'direct_db' && strpos( get_post( $source )->post_content, 'ranger' ) !== false, 'Event content sync did not refresh the post cache.' );
		$expect( get_post_meta( $source, 'panels_data', true ) === $actual && metadata_exists( 'post', $source, Documents::BACKUP ), 'Source data or snapshot missing.' );
		$events = Events::single();
		$one    = (object) array( 'post' => $published );
		$two    = clone $one;
		$events->loop_start( $one );
		$events->loop_start( $two );
		$events->loop_end( $two );
		$expect( ! apply_filters( 'siteorigin_panels_filter_content_enabled', true, $published ), 'Nested loop end enabled the event body too early.' );
		$expect( apply_filters( 'siteorigin_panels_filter_content_enabled', true, $post ), 'An event loop disabled a different post.' );
		$events->loop_end( $one );
		$expect( apply_filters( 'siteorigin_panels_filter_content_enabled', true, $published ), 'The event loop disabled subsequent content.' );
		$copy   = $event->duplicate();
		$target = (int) ( $copy->post_id ?? 0 );
		if ( $target ) {
			$created[] = $target;
		}
		$expect( $target && $source !== $target && get_post_status( $target ) === 'draft', 'Events Manager did not create a separate draft.' );
		$expect( get_post_meta( $target, 'panels_data', true ) === $actual, 'Duplicate lost nested layout data.' );
		$expect( ! metadata_exists( 'post', $target, Documents::BACKUP ), 'A duplicate should not inherit the original event’s conversion history.' );
		$meta = array(
			'panels_data' => $document,
			'other'       => true,
		);
		$events->duplicate_pre();
		$expect( $events->filter_duplicate_meta( $meta ) === array( 'other' => true ), 'Bulk event copier received the layout.' );
		$events->duplicate_copy_panels_data( false, $event );
		$expect( $events->filter_duplicate_meta( $meta ) === $meta, 'Failed duplication affected later metadata reads.' );
	}
	WP_CLI::success( "$checks mirror checks passed with " . implode( ', ', $providers ) . '.' );
} finally {
	remove_filter( 'siteorigin_panels_settings', $settings );
	remove_filter( 'siteorigin_panels_copy_content_update_method', $method, 20 );
	remove_filter( 'wp_unique_post_slug', $slug );
	Settings::single()->clear_cache();
	$GLOBALS['post'] = $original;
	wp_reset_postdata();
	foreach ( array_reverse( $created ) as $id ) {
		wp_delete_post( $id, true );
	}
}
