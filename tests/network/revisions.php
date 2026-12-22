<?php
/** A revision must be read and replayed on the site that owns its parent. */
use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\ClassicMaps;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\Revisions;
use SiteOrigin\Panels\Sources;

return static function ( int $parent, int $first, int $second, int $editor, array $doc, callable $visit, callable $expect ) {
	$admin    = get_current_user_id();
	$top      = static function () {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" );
	};
	$revision = max( $top(), $visit( $second, $top ) ) + 3;
	$layout   = static function ( string $name ) use ( $doc ) {
		$doc['widgets'][0]['text']         = $name;
		$doc['widgets'][0]['empty_object'] = array();
		return $doc;
	};
	$write    = static function ( $id, $data ) {
		$source                               = $data;
		$source['widgets'][0]['empty_object'] = new stdClass();
		$hints                                = ClassicMaps::capture( $data, $source );
		update_metadata( 'post', $id, 'panels_data', wp_slash( $data ) );
		ClassicMaps::store( $id, $data, $hints );
	};
	$read     = static function () use ( $parent, $revision ) {
		global $wpdb;
		$state = array();
		foreach ( array( $parent, $revision ) as $id ) {
			clean_post_cache( $id );
			wp_cache_delete( $id, 'post_meta' );
			$state[ $id ] = array(
				Documents::read( $id ),
				get_post_meta( $id, ClassicMaps::KEY, true ),
				get_post_meta( $id, Sources::ARCHIVED, true ),
				get_post_meta( $id, '_so_layout_revision', true ),
			);
		}
		$state['count'] = $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'revision'", $parent )
		);
		return $state;
	};
	foreach ( array( $first, $second ) as $site ) {
		$visit(
			$site,
			static function () use ( $site, $revision, $parent, $expect, $layout, $write ) {
				$write( $parent, $layout( "Current $site" ) );
				delete_post_meta( $parent, Sources::ARCHIVED );
				$fields              = _wp_post_revision_data( get_post( $parent ) );
				$fields['import_id'] = $revision;
				$expect( wp_insert_post( wp_slash( $fields ) ) === $revision, 'Create matching revision IDs on the two sites.' );
				$write( $revision, $layout( "Earlier $site" ) );
				update_metadata( 'post', $revision, '_so_layout_revision', 3 );
				update_metadata( 'post', $revision, Sources::ARCHIVED, 1 );
			}
		);
	}
	$cases = array(
		'read'    => array( 'get_post_metadata', $revision, '_so_layout_revision' ),
		'select'  => array( 'update_post_metadata', $parent, 'panels_data' ),
		'layout'  => array( 'updated_post_meta', $parent, 'panels_data' ),
		'maps'    => array( 'updated_post_meta', $parent, ClassicMaps::KEY ),
		'archive' => array( 'added_post_meta', $parent, Sources::ARCHIVED ),
	);
	foreach ( array( 'visit', 'nested', 'pop', 'account' ) as $change ) {
		$home  = $change === 'pop' ? $second : $first;
		$other = $home === $first ? $second : $first;
		foreach ( $cases as $step => $case ) {
			list( $hook, $target, $name ) = $case;
			$label                        = "$change during revision $step";
			if ( $home !== $first ) {
				switch_to_blog( $home );
			}
			$original = $read();
			$neighbor = $visit( $other, $read );
			$stack    = $GLOBALS['_wp_switched_stack'];
			$hooks    = $GLOBALS['wp_current_filter'];
			$ran      = false;
			$listener = static function ( $value, $id, $key ) use ( $target, $name, $editor, $other, $change, &$ran ) {
				if ( $ran || (int) $id !== $target || $key !== $name ) {
					return $value;
				}
				$ran = true;
				if ( $change === 'account' ) {
					wp_set_current_user( $editor );
				} elseif ( $change === 'pop' ) {
					restore_current_blog();
				} else {
					switch_to_blog( $other );
					if ( $change === 'nested' ) {
						switch_to_blog( $other );
					}
				}
				return $value;
			};
			add_filter( $hook, $listener, 15, 3 );
			try {
				Revisions::single()->revisions_restore( $parent, $revision );
				$expect( $ran, "Reach $label." );
				$expect( $home === get_current_blog_id() && $stack === $GLOBALS['_wp_switched_stack'] && $hooks === $GLOBALS['wp_current_filter'], "Balance the caller's site and hooks at $label." );
				$expect( get_current_user_id() === ( $change === 'account' ? $editor : $admin ), "Do not assume the previous editor at $label." );
				$expect( $original === $read(), "Keep the current layout and history at $label." );
				$expect( $neighbor === $visit( $other, $read ), "Protect the neighboring layout and revision at $label." );
			} finally {
				remove_filter( $hook, $listener, 15 );
				while ( ms_is_switched() ) {
					restore_current_blog();
				}
				wp_set_current_user( $admin );
			}
		}
	}
	// Interrupt the marker write that normally precedes the layout snapshot.
	$neighbor = $visit( $second, $read );
	foreach ( array( '_so_layout_revision', 'panels_data', ClassicMaps::KEY, Sources::ARCHIVED ) as $key ) {
		delete_metadata( 'post', $revision, $key );
	}
	$ran    = false;
	$switch = static function ( $mid, $id, $key ) use ( $revision, $second, &$ran ) {
		if ( ! $ran && (int) $id === $revision && $key === '_so_layout_revision' ) {
			$ran = true;
			switch_to_blog( $second );
		}
	};
	add_action( 'added_post_meta', $switch, 15, 3 );
	try {
		Admin::snapshot( $revision );
		$expect( $ran && $first === get_current_blog_id() && ! ms_is_switched(), 'Return to the parent site after an interrupted snapshot.' );
		$expect( $neighbor === $visit( $second, $read ), 'Never overwrite matching revision metadata on the other site.' );
		$expect( ! metadata_exists( 'post', $revision, 'panels_data' ), 'Do not finish the layout snapshot with an interrupted editor.' );
		$expect( is_wp_error( Documents::restoreRevision( $parent, $revision ) ), 'An interrupted layout snapshot cannot be restored as a plain page.' );
	} finally {
		remove_action( 'added_post_meta', $switch, 15 );
		while ( ms_is_switched() ) {
			restore_current_blog();
		}
	}
	foreach ( array( $first, $second ) as $site ) {
		$visit(
			$site,
			static function () use ( $parent, $revision, $admin ) {
				wp_delete_post_revision( $revision );
				delete_post_meta( $parent, 'panels_data' );
				delete_post_meta( $parent, ClassicMaps::KEY );
				delete_post_meta( $parent, Sources::ARCHIVED );
				delete_transient( 'so_panels_message_' . $admin );
			}
		);
	}
};
