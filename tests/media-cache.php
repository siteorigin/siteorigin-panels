<?php
/** Image-heavy pages should load the selected records together, leaving their rendering to each provider. */
use SiteOrigin\Panels\Layout;
use SiteOrigin\Panels\MediaCache;
use SiteOrigin\Panels\MediaReview;
use SiteOrigin\Panels\Portable;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Local administrator required.' );
}

$checks  = 0;
$expect  = static function ( $condition, $why ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( $why );
	}
	++$checks;
};
$files   = array();
$parents = array();
$folder  = 'so-media-cache-' . wp_generate_uuid4();
try {
	for ( $i = 0; $i < 13; ++$i ) {
		$file       = $folder . '/harbour-' . $i . '.png';
		$attachment = wp_insert_attachment(
			array(
				'post_status'    => 'inherit',
				'post_title'     => 'At the harbour ' . $i,
				'post_mime_type' => 'image/png',
			),
			$file,
			0,
			true
		);
		if ( is_wp_error( $attachment ) || ! $attachment ) {
			throw new RuntimeException( 'The photo fixture could not be created.' );
		}
		$files[] = $attachment;
		wp_update_attachment_metadata(
			$attachment,
			array(
				'width'  => 320,
				'height' => 200,
				'file'   => $file,
				'sizes'  => array(),
			)
		);
		update_post_meta( $attachment, '_wp_attachment_image_alt', 'Seabird ' . $i );
	}
	$clear      = static function () use ( $files ) {
		foreach ( $files as $id ) {
			wp_cache_delete( $id, 'posts' );
			wp_cache_delete( $id, 'post_meta' );
		}
	};
	$selected   = array_reverse( array_slice( $files, 0, 12 ) );
	$selected[] = $selected[0];
	$layout     = array(
		'grids'      => array( array( 'cells' => 1 ) ),
		'grid_cells' => array(
			array(
				'grid'   => 0,
				'weight' => 1,
			),
		),
		'widgets'    => array(),
	);
	$widget     = static function ( $class, $key ) {
		return array(
			'class' => $class,
			'grid'  => 0,
			'cell'  => 0,
			'id'    => $key,
		);
	};
	$check      = static function () use ( $expect, $files, $selected ) {
		foreach ( array_unique( $selected ) as $file ) {
			$expect( wp_cache_get( $file, 'posts' ) !== false && wp_cache_get( $file, 'post_meta' ) !== false, 'The first widget ran before the selected files were loaded together.' );
		}
		$expect( wp_cache_get( end( $files ), 'posts' ) === false && wp_cache_get( end( $files ), 'post_meta' ) === false, 'An unrelated widget setting was treated as a media selection.' );
	};
	foreach ( array( 'WP_Widget_Media_Image', 'SiteOrigin_Widget_Image_Widget' ) as $class ) {
		$data              = $layout;
		$data['widgets'][] = array(
			'panels_info'   => $widget( 'WP_Widget_Text', 0 ),
			'text'          => 'The walk starts here',
			'image'         => end( $files ),
			'attachment_id' => end( $files ),
		);
		foreach ( $selected as $index => $file ) {
			$data['widgets'][] = array(
				'panels_info' => $widget( $class, $index + 1 ),
				( $class === 'WP_Widget_Media_Image' ? 'attachment_id' : 'image' ) => $index % 2 ? (string) $file : $file,
				'size'        => 'full',
				'alt'         => 'Seabird ' . $index,
			);
		}
		$rows = Layout::tree( $data );
		$clear();
		$queries = get_num_queries();
		$bundle  = MediaCache::prime( $rows, true );
		$expect( get_num_queries() - $queries <= 2, 'At most one grouped query each for the photos and their metadata.' );
		$expect( $bundle === ( $class === 'WP_Widget_Media_Image' ? array() : array_values( array_unique( $selected ) ) ), 'The Bundle received unrelated IDs or duplicates.' );
		$queries = get_num_queries();
		MediaCache::prime( $rows );
		$expect( get_num_queries() === $queries, 'Warm images were read again.' );
		$clear();
		$previous = wp_suspend_cache_addition();
		wp_suspend_cache_addition( true );
		try {
			$queries = get_num_queries();
			MediaCache::prime( $rows );
			$expect( get_num_queries() === $queries, 'A suspended cache should not be warmed.' );
		} finally {
			wp_suspend_cache_addition( $previous );
		}
		foreach ( array( 'render', 'copy' ) as $mode ) {
			$clear();
			$seen  = 0;
			$watch = static function ( $value ) use ( $check, &$seen ) {
				if ( $seen++ === 0 ) {
					$check();
				}
				return $value;
			};
			$hook  = $mode === 'render' ? 'siteorigin_panels_widget_instance' : 'siteorigin_panels_portable_widget';
			add_filter( $hook, $watch, 1 );
			try {
				$html = $mode === 'render' ? SiteOrigin_Panels::renderer()->render( 'shoreline', false, $data ) : Portable::layout( $data );
			} finally {
				remove_filter( $hook, $watch, 1 );
			}
			$expect( $seen > 0 && strpos( $html, 'The walk starts here' ) !== false, 'A neighbouring text widget disappeared.' );
			$expect( substr_count( $html, '<img' ) === count( $selected ), 'Repeated or imported images were dropped from ' . $class . ' ' . $mode );
			$expect( strpos( $html, 'harbour-11.png' ) < strpos( $html, 'harbour-0.png' ) && substr_count( $html, 'harbour-11.png' ) >= 2, 'Attachment order changed.' );
		}
		// A save hook can change which files are public after cache priming.
		$restrict = static function ( $html ) use ( $selected ) {
			update_post_meta(
				$selected[0],
				'siteorigin_premium_meta',
				array(
					'toggle_visibility' => array(
						'target' => 'content',
						'action' => 'disabled',
					),
				)
			);
			return $html;
		};
		add_filter( 'siteorigin_panels_portable_widget', $restrict );
		try {
			$html = Portable::layout( $data );
			$expect( strpos( $html, 'harbour-11.png' ) === false && substr_count( $html, '<img' ) === 11, 'Warming records must not freeze the visibility decision.' );
		} finally {
			remove_filter( 'siteorigin_panels_portable_widget', $restrict );
			delete_post_meta( $selected[0], 'siteorigin_premium_meta' );
		}
		$expect( substr_count( Portable::layout( $data ), '<img' ) === 13, 'A restored photo stayed hidden in the next copy.' );
	}
	$images = '';
	foreach ( $selected as $index => $file ) {
		$images .= get_comment_delimited_block_content( 'core/image', array( 'id' => $index % 2 ? '00' . $file : $file ), '<figure><img src="/coast-' . $file . '.png"></figure>' );
	}
	$group  = get_comment_delimited_block_content( 'core/group', array( 'id' => end( $files ) ), '<div>' . get_comment_delimited_block_content( 'core/gallery', array(), '<figure>' . $images . '</figure>' ) . '</div>' );
	$blocks = parse_blocks( $group );
	$clear();
	$previous = wp_suspend_cache_addition();
	wp_suspend_cache_addition( true );
	try {
		$queries = get_num_queries();
		MediaCache::primeBlocks( $blocks );
		$expect( get_num_queries() === $queries, 'A suspended cache should not be warmed for nested blocks.' );
	} finally {
		wp_suspend_cache_addition( $previous );
	}
	$queries = get_num_queries();
	MediaCache::primeBlocks( $blocks );
	$expect( get_num_queries() - $queries <= 2, 'Use one grouped query each for the gallery and its metadata.' );
	$check();
	$queries = get_num_queries();
	MediaCache::primeBlocks( $blocks );
	$expect( get_num_queries() === $queries, 'Warm gallery images were read again.' );
	$restrict( '' );
	try {
		$html = Portable::widget( 'WP_Widget_Block', array( 'content' => $group ) );
		$expect( strpos( $html, '/coast-' . $selected[0] . '.png' ) === false && substr_count( $html, '<img' ) === 11, 'A restricted image survived in a warmed gallery.' );
	} finally {
		delete_post_meta( $selected[0], 'siteorigin_premium_meta' );
	}
	$expect( substr_count( Portable::widget( 'WP_Widget_Block', array( 'content' => $group ) ), '<img' ) === 13, 'A restored gallery image stayed hidden.' );
	// Imported photographs can each have a different parent. Only copies
	// and the review tool need those posts and their display conditions.
	foreach ( array_unique( $selected ) as $file ) {
		$parent = wp_insert_post(
			array(
				'post_type'   => 'post',
				'post_title'  => $folder . '-' . $file,
				'post_status' => 'publish',
			),
			true
		);
		if ( ! $parent || is_wp_error( $parent ) ) {
			throw new RuntimeException( 'Cannot prepare a parent for the image.' );
		}
		$parents[] = $parent;
		$expect(
			wp_update_post(
				array(
					'ID'          => $file,
					'post_parent' => $parent,
				),
				true
			) === $file,
			'Cannot attach a gallery photo to its post.'
		);
	}
	$clearAll = static function () use ( $parents, $clear ) {
		$clear();
		foreach ( $parents as $parent ) {
			wp_cache_delete( $parent, 'posts' );
			wp_cache_delete( $parent, 'post_meta' );
		}
	};
	$clearAll();
	$queries = get_num_queries();
	MediaCache::prime( $rows );
	$expect( get_num_queries() - $queries <= 2 && wp_cache_get( $parents[0], 'posts' ) === false, 'Ordinary rendering unnecessarily loaded image parents.' );
	$clearAll();
	$queries = get_num_queries();
	MediaCache::prime( $rows, true );
	$expect( get_num_queries() - $queries <= 4, 'Expected grouped lookups for the files, parents and metadata.' );
	foreach ( $parents as $parent ) {
		$expect( wp_cache_get( $parent, 'posts' ) && wp_cache_get( $parent, 'post_meta' ) !== false, 'A copy would load this parent separately.' );
	}
	$clearAll();
	$queries = get_num_queries();
	$before  = Portable::widget( 'WP_Widget_Block', array( 'content' => $group ) );
	$expect( get_num_queries() - $queries <= 4 && substr_count( $before, '<img' ) === 13, 'A nested Gallery read its photo owners one at a time.' );
	$review = '<img class="wp-image-' . $selected[0] . '" src="/first.png">';
	$clearAll();
	$queries = get_num_queries();
	$expect( ! MediaReview::stale( $data, $review ) && get_num_queries() - $queries <= 4, 'A saved copy review read its photo owners one at a time.' );
	wp_update_post(
		array(
			'ID'            => $parents[0],
			'post_password' => 'private-test',
		)
	);
	$expect( MediaReview::stale( $data, $review ), 'The report missed a password change after the grouped read.' );
	$expect( substr_count( Portable::widget( 'WP_Widget_Block', array( 'content' => $group ) ), '<img' ) === 11, 'A protected parent left both copies of its photo visible.' );
	wp_update_post(
		array(
			'ID'            => $parents[0],
			'post_password' => '',
		)
	);
	$expect( $before === Portable::widget( 'WP_Widget_Block', array( 'content' => $group ) ), 'Restoring the parent changed the gallery.' );
	foreach ( array( true, false, -2, '3px', '1.5', '/images/23.png', (string) PHP_INT_MAX . '1', array( 'id' => 4 ) ) as $value ) {
		$expect( MediaCache::selection( 'WP_Widget_Media_Image', array( 'attachment_id' => $value ) ) === 0, 'An invalid attachment selection was coerced to an ID.' );
		$expect( MediaCache::blockId( 'core/cover', array( 'id' => $value ) ) === 0, 'An invalid block selection was coerced to an ID.' );
	}
} finally {
	foreach ( $files as $id ) {
		wp_delete_attachment( $id, true );
	}
	foreach ( $parents as $parent ) {
		wp_delete_post( $parent, true );
	}
}
WP_CLI::success( "$checks checks for grouped media reads and unchanged image order." );
