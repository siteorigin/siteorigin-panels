<?php
/** Create two disposable drafts with either release using its native widget updaters. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || wp_get_environment_type() !== 'local' || ! current_user_can( 'manage_options' ) || ( $args[0] ?? '' ) !== 'create' ) {
	throw new RuntimeException( 'Use the create argument on a disposable local site.' );
}
$photo = get_posts(
	array(
		'post_type'      => 'attachment',
		'post_status'    => 'inherit',
		'post_mime_type' => 'image',
		'posts_per_page' => 1,
	)
)[0] ?? null;
if ( ! $photo ) {
	throw new RuntimeException( 'Add at least one image to the media library.' );
}
$image = wp_get_attachment_url( $photo->ID );
$video = content_url( '/uploads/price-qa.mp4' );
$book  = array(
	'button_text'       => 'Book the cabin',
	'button_url'        => home_url( '/cabin/?from=prices&season=spring' ),
	'button_new_window' => true,
);
$rows  = array();
$names = array();
$add   = static function ( $type, array $options ) use ( &$rows, &$names ) {
	$names[] = 'SiteOrigin_Panels_' . $type;
	$rows[]  = $options;
};
$add(
	'Widget_Price_Box',
	$book + array(
		'title'               => 'Dune cottage',
		'price'               => 'R780',
		'per'                 => 'night',
		'information'         => 'Breakfast & dinner',
		'features'            => "Linen\nTea & coffee",
		'origin_style'        => 'simple:clean',
		'origin_style_button' => 'simple:blue',
		'origin_style_list'   => 'simple:green',
	)
);
$add(
	'Widgets_Gallery',
	array(
		'ids'     => (string) $photo->ID,
		'link'    => 'file',
		'columns' => 3,
		'size'    => 'sow-carousel-default',
		'type'    => '',
	)
);
$add(
	'Widget_Animated_Image',
	array(
		'image'     => $image,
		'animation' => 'slide-up',
	)
);
$add(
	'Widget_Testimonial',
	array(
		'image'        => $image,
		'name'         => 'Camille',
		'text'         => 'Cliffs & beaches',
		'location'     => 'Cape Town',
		'url'          => home_url( '/visit/' ),
		'new_window'   => true,
		'origin_style' => 'simple:clean',
	)
);
$add(
	'Widgets_Image',
	array(
		'src'  => $image,
		'href' => home_url( '/dune/' ),
	)
);
$add( 'Widgets_EmbeddedVideo', array( 'video' => $video ) );
$add(
	'Widgets_Video',
	array(
		'url'      => $video,
		'poster'   => $image,
		'autoplay' => 0,
	)
);
foreach ( array( 'light_dashed', 'dark_dashed', 'clean' ) as $style ) {
	$add(
		'Widget_Call_To_Action',
		$book + array(
			'title'               => 'Explore ' . $style,
			'subtitle'            => 'Trips & maps',
			'origin_style'        => 'simple:' . $style,
			'origin_style_button' => 'simple:orange',
		)
	);
}
$align = array( 'left', 'right', 'center', 'justify' );
foreach ( array( 'white', 'charcoal', 'pink', 'orange', 'green', 'blue', 'purple', 'turquoise', 'slate', 'black' ) as $index => $style ) {
	$add(
		'Widget_Button',
		array(
			'text'         => 'Explore ' . $style,
			'url'          => home_url( '/walks/' . $style . '/' ),
			'align'        => $align[ $index % 4 ],
			'new_window'   => $index % 2,
			'origin_style' => 'simple:' . $style,
		)
	);
	if ( $index ) {
		$add(
			'Widget_List',
			array(
				'title'        => 'Trails in ' . $style,
				'text'         => "Lagoon\nCliff path",
				'origin_style' => 'simple:' . $style,
			)
		);
	}
}
$layout = array(
	'grids'      => array(),
	'grid_cells' => array(),
	'widgets'    => array(),
);
foreach ( $rows as $position => $fields ) {
	$name   = $names[ $position ];
	$widget = $GLOBALS['wp_widget_factory']->widgets[ $name ] ?? null;
	if ( ! $widget && class_exists( 'SiteOrigin\Panels\Widgets' ) ) {
		$widget = SiteOrigin\Panels\Widgets::registered( $name );
	}
	if ( ! $widget ) {
		throw new RuntimeException( 'Enable the original bundled widgets first.' );
	}
	$item                   = $widget->update( $fields, array() );
	$item['plan_reference'] = array(
		'path' => 'Map & Compass',
		'note' => 'Pine / South',
		'code' => 22,
	);
	$item['panels_info']    = array(
		'class'     => $name,
		'grid'      => $position,
		'cell'      => 0,
		'widget_id' => 'past-' . $position,
		'id'        => 0,
	);
	$layout['widgets'][]    = $item;
	$layout['grids'][]      = array(
		'cells' => 1,
		'label' => 'Sample ' . ( $position + 1 ),
	);
	$layout['grid_cells'][] = array(
		'grid'   => $position,
		'weight' => 1,
	);
}
$block = serialize_block(
	array(
		'blockName'    => 'siteorigin-panels/layout-block',
		'attrs'        => array( 'panelsData' => $layout ),
		'innerHTML'    => '',
		'innerBlocks'  => array(),
		'innerContent' => array(),
	)
);
foreach ( array( 'classic', 'block' ) as $mode ) {
	$post    = array(
		'post_title'   => 'Old preset test ' . $mode,
		'post_type'    => 'page',
		'post_status'  => 'draft',
		'post_content' => $mode === 'classic' ? '' : $block,
	);
	$created = wp_insert_post( wp_slash( $post ), true );
	if ( is_wp_error( $created ) ) {
		throw new RuntimeException( $created->get_error_message() );
	}
	if ( $mode === 'classic' ) {
		update_post_meta( $created, 'panels_data', wp_slash( $layout ) );
	}
	WP_CLI::line( 'WP_LEGACY_' . strtoupper( $mode ) . '_DRAFT=' . $created );
}
