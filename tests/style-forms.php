<?php
/** Extension-defined style controls in a real REST request, including toggles. */
use SiteOrigin\Panels\Routes;
use SiteOrigin\Panels\StyleFields;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Run in a disposable administrator fixture.' );
}

$checks = 0;
$assert = static function ( $condition, $why ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( $why );
	}
	++$checks;
};
$admin  = get_current_user_id();
$id     = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_title'  => 'Extension fields',
		'post_status' => 'draft',
	)
);
$assert( $id > 0, 'Create the style form fixture.' );
$call    = static function ( array $payload ) use ( $id ) {
	$request = new WP_REST_Request( 'POST', '/' . Routes::API . '/style-fields' );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_body(
		wp_json_encode(
			$payload + array(
				'postId' => $id,
				'scope'  => 'row',
				'style'  => array(),
			)
		)
	);
	return rest_do_request( $request );
};
$events  = array();
$fields  = static function ( $fields, $post_id, $args ) use ( &$events ) {
	$events[]              = array( 'definitions', $post_id, $args );
	$fields['tide']        = array(
		'type'    => 'so_tide',
		'default' => 17,
	);
	$fields['coast']       = array(
		'type'   => 'toggle',
		'fields' => array(
			'wind' => array(
				'type'    => 'so_tide',
				'default' => 7,
			),
			'note' => array( 'type' => 'so_note' ),
		),
	);
	$fields['standard']    = array( 'type' => 'text' );
	$fields['unavailable'] = array( 'type' => 'so_unavailable' );
	return $fields;
};
$general = static function ( $styles, $post_id, $scope, $args ) use ( &$events ) {
	$events[]           = array( 'general', $post_id, $scope, $args );
	$styles['locality'] = 'bay';
	return $styles;
};
$row     = static function ( $styles, $post_id, $args ) use ( &$events ) {
	$events[]            = array( 'row', $post_id, $args );
	$styles['locality'] .= '/north';
	return $styles;
};
$render  = static function ( $field, $name, $value, $key, $styles ) use ( &$events ) {
	$events[] = array( 'control', $key, $value, $styles['locality'], $field['type'] );
	return sprintf( '<input name="%s" value="%s">', esc_attr( $name ), esc_attr( $value ) );
};
$label   = static function ( $field, $name ) {
	echo '<span>', esc_html( $name ), '</span>';
	return $field;
};
$fault   = static function () {
	echo 'incomplete';
	ob_start();
	throw new RuntimeException( 'Stopped inside a third-party form.' );
};
$hooks   = array(
	array( 'siteorigin_panels_general_style_fields', $fields, 99, 3 ),
	array( 'siteorigin_panels_general_current_styles', $general, 99, 4 ),
	array( 'siteorigin_panels_general_current_styles_row', $row, 99, 3 ),
	array( 'siteorigin_panels_style_field_so_tide', $render, 0, 5 ),
	array( 'siteorigin_panels_style_field_so_note', $label, 10, 2 ),
);
try {
	foreach ( $hooks as $hook ) {
		add_filter( ...$hook );
	}
	$definitions = StyleFields::fields( 'row', $id );
	$types       = StyleFields::formTypes( array( $definitions, $definitions ) );
	$assert( 1 === count( array_keys( $types, 'so_tide', true ) ) && in_array( 'so_note', $types, true ), 'Register each renderer once, including priority zero and nested fields.' );
	$assert( ! in_array( 'so_unavailable', $types, true ), 'A missing extension has no advertised renderer.' );

	// Older animation fields only advertise slide transitions inside the
	// Layout Slider. A normal form must still run its filters just once.
	global $wp_widget_factory;
	$factory = $wp_widget_factory->widgets;
	$slider  = 'SiteOrigin_Widget_LayoutSlider_Widget';
	$context = array(
		'builderType'     => 'editor_attached',
		'builderSupports' => (object) array( 'history' => true ),
	);
	$base    = array(
		'animation_type'  => array( 'type' => 'select' ),
		'animation_event' => array(
			'type'    => 'select',
			'options' => array( 'enter' => 'Enter' ),
		),
	);
	$frames  = static function ( $fields, $post_id, $args ) use ( $base ) {
		if ( 'layout_slider_builder' === ( $args['builderType'] ?? '' ) ) {
			$fields['animation_event']                             = $base['animation_event'];
			$fields['animation_event']['options']['slide_display'] = 'Show slide';
			$fields['animation_type_slide_out']                    = array( 'type' => 'select' );
		}
		return $fields;
	};
	add_filter( 'siteorigin_panels_general_style_fields', $frames, 1000, 3 );
	try {
		$events = array();
		unset( $wp_widget_factory->widgets[ $slider ] );
		$assert( ! StyleFields::sliderFields( array( 'row' => $base ), $id, $context ) && ! $events, 'No extra field registration without a slider.' );
		$wp_widget_factory->widgets[ $slider ] = new WP_Widget_Text();
		$normal                                = array(
			'cell'   => array(),
			'row'    => array( 'animation_type_slide_out' => array( 'type' => 'hidden' ) ) + $base,
			'widget' => $base,
		);
		$normal['widget']['animation_event']['options']['slide_display'] = 'Show';
		$assert( ! StyleFields::sliderFields( $normal, $id, $context ) && ! $events, 'No extra field registration for unrelated scopes or current animation controls.' );
		$normal['widget'] = $base;
		$changed          = StyleFields::sliderFields( $normal, $id, $context );
		$assert( array( 'widget' ) === array_keys( $changed ) && array( 'animation_event', 'animation_type_slide_out' ) === array_keys( $changed['widget'] ), 'Keep the two slider controls separate from the page fields.' );
		$assert( 'Show slide' === $changed['widget']['animation_event']['options']['slide_display'] && ! isset( $normal['widget']['animation_event']['options']['slide_display'] ), 'Use the registered options only within a slide.' );
		$assert( 1 === count( $events ) && $id === $events[0][1] && 'widget' === $events[0][2]['section'] && 'layout_slider_builder' === $events[0][2]['builderType'] && $context['builderSupports'] === $events[0][2]['builderSupports'], 'Fetch the affected scope once with its own builder type and the existing document context.' );
	} finally {
		remove_filter( 'siteorigin_panels_general_style_fields', $frames, 1000 );
		$wp_widget_factory->widgets = $factory;
	}

	$events   = array();
	$original = array( get_post_field( 'post_modified_gmt', $id ), get_post_meta( $id, 'panels_data', true ) );
	$response = $call(
		array(
			'style' => array(
				'tide'       => 0,
				'coast_note' => 'Bay',
				'custom'     => 'so_tide',
			),
		)
	);
	$assert( 200 === $response->get_status(), 'Load additional fields.' );
	$assert( 'private, no-store' === ( $response->get_headers()['Cache-Control'] ?? null ), 'Keep the editor response private.' );
	$data = $response->get_data();
	$assert( is_object( $data['fields'] ), 'Return a map, including when it is empty.' );
	$map = (array) $data['fields'];
	$assert( '<input name="style[tide]" value="0">' === $map['tide'], 'A saved zero takes precedence over a default.' );
	$assert( '<input name="style[coast_wind]" value="7">' === $map['coast_wind'], 'A missing child uses the toggle field default.' );
	$assert( '<span>style[coast_note]</span>' === $map['coast_note'], 'Collect printed markup without a control string.' );
	$assert( ! isset( $map['standard'] ) && ! isset( $map['custom'] ) && ! isset( $map['unavailable'] ), 'Only registered custom definitions generate controls.' );
	$assert( array( 'general', 'row', 'definitions', 'control', 'control' ) === array_column( $events, 0 ), 'Migrate values before rendering.' );
	$assert( $events[0][1] === $id && $events[1][1] === $id && 'row' === $events[0][2], 'Supply the current post and scope.' );
	$assert( array( 'control', 'tide', 0, 'bay/north', 'so_tide' ) === $events[3], 'Preserve the complete filter contract.' );
	$assert( isset( $events[2][2]['builderType'], $events[2][2]['builderSupports'] ), 'Include the same builder context as the editor.' );

	$events   = array();
	$response = $call(
		array(
			'scope'       => 'widget',
			'widgetClass' => 'Demo\Weather',
			'style'       => array( 'tide' => 'A & B' ),
		)
	);
	$assert( 'Demo\Weather' === $events[0][3]['widget'] && 'Demo\Weather' === $events[1][2]['widget'], 'Custom widget class reaches both filters.' );
	$assert( 'bay' === $events[2][3] && false !== strpos( $response->get_data()['fields']->tide, 'A &amp; B' ), 'Do not run the row migration on a widget.' );
	$events   = array();
	$response = $call(
		array(
			'scope'     => 'cell',
			'cellIndex' => 0,
			'postId'    => 0,
		)
	);
	$assert( 200 === $response->get_status() && 0 === $events[1][2]['index'] && 0 === $events[0][1], 'Pass column zero in a detached editor.' );

	$events = array();
	foreach ( array(
		array( 'scope' => 'page' ),
		array( 'style' => 'tide' ),
		array(
			'scope'     => 'cell',
			'cellIndex' => -1,
		),
		array(
			'scope'       => 'widget',
			'widgetClass' => array(),
		),
	) as $bad ) {
		$assert( 400 === $call( $bad )->get_status(), 'Reject malformed field requests.' );
	}
	wp_set_current_user( 0 );
	$assert( 401 === $call( array() )->get_status(), 'Require access to the post.' );
	wp_set_current_user( $admin );
	$assert( ! $events, 'Rejected requests render no forms.' );

	$level = ob_get_level();
	add_filter( 'siteorigin_panels_style_field_so_tide', $fault, 90 );
	try {
		$failed = $call( array() );
		$assert( 500 === $failed->get_status() && $level === ob_get_level(), 'Restore output buffers when an extension throws.' );
		$assert( false === strpos( wp_json_encode( $failed->get_data() ), 'third-party' ), 'No exception details in the response.' );
	} finally {
		remove_filter( 'siteorigin_panels_style_field_so_tide', $fault, 90 );
	}
	$assert( $original === array( get_post_field( 'post_modified_gmt', $id ), get_post_meta( $id, 'panels_data', true ) ), 'Opening a form cannot change the saved layout.' );
} finally {
	wp_set_current_user( $admin );
	foreach ( $hooks as $hook ) {
		remove_filter( $hook[0], $hook[1], $hook[2] );
	}
	wp_delete_post( $id, true );
}
WP_CLI::success( $checks . ' extension style form checks.' );
