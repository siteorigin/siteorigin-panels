<?php
/** A published layout lets the same page be checked as a visitor and an administrator. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || wp_get_environment_type() !== 'local' || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use an isolated local WordPress site.' );
}

$layout = array(
	'grids'      => array( array( 'cells' => 2 ) ),
	'grid_cells' => array(
		array(
			'grid'   => 0,
			'weight' => 0.35,
		),
		array(
			'grid'   => 0,
			'weight' => 0.65,
		),
	),
	'widgets'    => array(),
);
foreach ( array( 'Tidal pools', 'Coastal paths' ) as $index => $label ) {
	$layout['widgets'][] = array(
		'panels_info' => array(
			'class' => 'WP_Widget_Text',
			'grid'  => 0,
			'cell'  => $index,
		),
		'text'        => $label,
		'visual'      => true,
	);
}
$id = wp_insert_post(
	array(
		'post_title'   => 'Shore ' . wp_generate_uuid4(),
		'post_type'    => 'page',
		'post_content' => 'Tidal pools, coastal paths',
		'post_status'  => 'publish',
		'meta_input'   => array( 'panels_data' => $layout ),
	),
	true
);
if ( is_wp_error( $id ) ) {
	throw new RuntimeException( $id->get_error_message() );
}
echo wp_json_encode(
	array(
		'id'        => $id,
		'page'      => get_permalink( $id ),
		'mode'      => siteorigin_panels_css_mode(),
		'selection' => get_option( 'siteorigin_css_mode', 'auto' ),
	)
);
