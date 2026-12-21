<?php
/** Publish one temporary page on a disposable loopback site. The browser test removes it. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || wp_get_environment_type() !== 'local' || ! current_user_can( 'manage_options' ) || ! wp_is_uuid( $args[0] ?? '' ) ) {
	throw new RuntimeException( 'Use an isolated local site with a unique test key.' );
}
$images = get_posts(
	array(
		'post_type'      => 'attachment',
		'post_status'    => 'inherit',
		'post_mime_type' => 'image',
		'numberposts'    => 1,
	)
);
if ( ! $images || ! has_filter( 'siteorigin_panels_row_style_attributes', 'siteorigin_apply_lazy_load_attributes' ) ) {
	throw new RuntimeException( 'Enable Lazy Load by WP Rocket for images and add an image to the Media Library.' );
}
$image = (int) $images[0]->ID;
$page  = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_title'  => 'Backgrounds ' . $args[0],
		'post_status' => 'publish',
	),
	true
);
if ( is_wp_error( $page ) ) {
	throw new RuntimeException( $page->get_error_message() );
}
$data = array();
foreach ( array( array(), array( 'background_image_opacity' => 45 ), array( 'background_display' => 'parallax' ) ) as $i => $overrides ) {
	$data['grids'][]      = array(
		'cells' => 1,
		'style' => $overrides + array(
			'background_display'          => 'cover',
			'background_image_attachment' => $image,
			'background_image_size'       => 'medium',
			'padding'                     => '24px',
		),
	);
	$data['grid_cells'][] = array(
		'grid'   => $i,
		'weight' => 1,
	);
	$data['widgets'][]    = array(
		'panels_info' => array(
			'grid'  => $i,
			'cell'  => 0,
			'class' => 'WP_Widget_Text',
		),
		'title'       => '',
		'text'        => 'Walking route ' . $i,
	);
}
update_post_meta( $page, 'panels_data', wp_slash( $data ) );
echo wp_json_encode(
	array(
		'id'     => $page,
		'page'   => get_permalink( $page ),
		'image'  => wp_get_attachment_image_url( $image, 'medium' ),
		'legacy' => siteorigin_panels_setting( 'parallax-type' ) === 'legacy',
	)
);
