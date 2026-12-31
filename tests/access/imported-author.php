<?php
/** A destination can have Premium installed with its Author Box extension off. */
use SiteOrigin\Panels\ImportedMedia;
use SiteOrigin\Widgets\Catalog;

return static function ( callable $expect, callable $insert, callable $block, array &$ids, string $before, string $after ) {
	$start   = count( $ids );
	$author  = 'SiteOrigin_Widget_Author_Box_Widget';
	$recent  = 'SiteOrigin_Widget_Recent_Posts_Widget';
	$hook    = 'siteorigin_widgets_form_options_sow-author-box';
	$remove  = static function ( $form ) {
		unset( $form['settings']['fields']['recent_posts'], $form['settings']['fields']['recent_posts_widget'] );
		return $form;
	};
	$declare = static function ( $fields, $class ) use ( $author, $recent ) {
		if ( $class === $author ) {
			$fields['settings']['fields']['recent_posts_widget'] = array(
				'type'  => 'widget',
				'class' => $recent,
			);
		}
		return $fields;
	};
	$factory = $GLOBALS['wp_widget_factory'];
	$prior   = $factory->widgets;
	add_filter( $hook, $remove, PHP_INT_MAX );
	add_filter( 'siteorigin_widgets_import_dormant_author_posts', '__return_true', PHP_INT_MAX );
	add_filter( 'siteorigin_widgets_imported_post_fields', $declare, PHP_INT_MAX, 2 );
	try {
		$factory->widgets[ $author ] = Catalog::widget( $author );
		$factory->widgets[ $recent ] = Catalog::widget( $recent );
		$old                         = $insert( 'An unrelated article already using the imported number' );
		$query                       = 'post_type=post&post__in=';
		$layout                      = array(
			'grids'      => array( array( 'cells' => 1 ) ),
			'grid_cells' => array(
				array(
					'grid'   => 0,
					'weight' => 1,
				),
			),
			'widgets'    => array(
				array(
					'settings'    => array(
						'recent_posts'        => true,
						'recent_posts_widget' => array(
							'recent_query' => $query . $old,
							'unregistered' => 'A control outside the form',
						),
					),
					'panels_info' => array(
						'class' => $author,
						'grid'  => 0,
						'cell'  => 0,
					),
				),
			),
		);
		$source                      = $before . $block( $layout ) . $after;
		$read                        = static function ( $id ) {
			$blocks = parse_blocks( get_post_field( 'post_content', $id, 'raw' ) );
			return $blocks[1]['attrs']['panelsData']['widgets'][0]['settings'] ?? array();
		};
		ImportedMedia::register();
		$host    = $insert( $source );
		$initial = $read( $host );
		$expect( ! empty( $initial['recent_posts'] ) && ( $initial['recent_posts_widget']['recent_query'] ?? null ) === $query . $old, 'Validate the supported control before its target arrives.' );
		$expect( ! isset( $initial['recent_posts_widget']['unregistered'] ), 'Do not import undeclared settings.' );
		$fields = array(
			'import_id'   => $old,
			'post_author' => get_current_user_id(),
			'post_type'   => 'post',
			'post_status' => 'publish',
			'post_title'  => wp_generate_uuid4(),
		);
		$new    = wp_insert_post( $fields, true );
		$expect( ! is_wp_error( $new ) && $new && $new !== $old, 'Import the selected article with a new number.' );
		$ids[] = $new;
		$item  = array(
			'post_id'   => $old,
			'post_type' => 'post',
		);
		do_action( 'wp_import_insert_post', $new, $old, $fields, $item );
		apply_filters( 'wp_import_post_meta', array(), $new, $item );
		do_action( 'import_end' );
		$expected                                        = $initial;
		$expected['recent_posts_widget']['recent_query'] = $query . $new;
		$expect( $read( $host ) === $expected, 'Revalidate only the remapped selection in the late save.' );
		$body = get_post_field( 'post_content', $host, 'raw' );
		$expect( 0 === strpos( $body, $before ) && substr( $body, -strlen( $after ) ) === $after, 'Keep adjacent content unchanged.' );
		$fields['post_content'] = $source;
		$fields['post_status']  = 'draft';
		$ordinary               = wp_insert_post( wp_slash( $fields ), true );
		$expect( ! is_wp_error( $ordinary ) && $ordinary, 'Make an independent save with an import number.' );
		$ids[] = $ordinary;
		$expect( ! isset( $read( $ordinary )['recent_posts_widget'] ), 'A numeric import ID alone must not enable the dormant fields.' );
	} finally {
		remove_filter( $hook, $remove, PHP_INT_MAX );
		remove_filter( 'siteorigin_widgets_import_dormant_author_posts', '__return_true', PHP_INT_MAX );
		remove_filter( 'siteorigin_widgets_imported_post_fields', $declare, PHP_INT_MAX );
		$factory->widgets = $prior;
		foreach ( array_splice( $ids, $start ) as $id ) {
			wp_delete_post( $id, true );
		}
	}
};
