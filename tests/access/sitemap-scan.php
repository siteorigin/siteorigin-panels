<?php
/**
 * Exercise AIOSEO's scheduled scan on both database drivers. Test persistence
 * on MySQL or MariaDB, where the provider's LAST_INSERT_ID() is available.
 */
return static function ( int $id, callable $expect ): array {
	$fields   = array( 'ID', 'post_type', 'post_content', 'post_excerpt', 'post_modified_gmt' );
	$row      = (object) array_intersect_key( get_post( $id )->to_array(), array_flip( $fields ) );
	$selected = null;
	$boundary = defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE ? new RuntimeException( 'End of the image selection phase on SQLite.' ) : null;
	$capture  = static function ( $list, $post ) use ( $id, &$selected, $boundary ) {
		if ( $post->ID === $id ) {
			$selected = $list;
			if ( $boundary ) {
				throw $boundary;
			}
		}
		return $list;
	};
	add_filter( 'aioseo_sitemap_images', $capture, PHP_INT_MAX, 2 );
	try {
		aioseo()->sitemap->image->scanPost( $row );
	} catch ( RuntimeException $error ) {
		if ( $error !== $boundary ) {
			throw $error;
		}
	} finally {
		remove_filter( 'aioseo_sitemap_images', $capture, PHP_INT_MAX );
	}
	$expect( is_array( $selected ), 'The AIOSEO image selection filter did not run for this post.' );
	$results = array( 'selection' => $selected );
	if ( ! $boundary ) {
		$record = AIOSEO\Plugin\Common\Models\Post::getPost( $id );
		$expect( $record->exists() && (int) $record->post_id === $id && ! empty( $record->image_scan_date ), 'The provider did not save this post’s image scan.' );
		$results['storage'] = $record->images;
	}
	return $results;
};
