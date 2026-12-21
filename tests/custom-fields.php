<?php
/**
 * Exercise the real ACF extension if installed and its dormant data otherwise.
 */
use SiteOrigin\Panels\AdvancedFields;
use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Routes;
use SiteOrigin\Panels\Widgets;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a disposable local site with an administrator.' );
}
$checks   = 0;
$expect   = static function ( $condition, $reason ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( $reason );
	}
	++$checks;
};
$class    = 'WP_Widget_Custom_HTML';
$metadata = array(
	'field_panels_guide'  => 'Table Mountain',
	'field_panels_colors' => array( '0', 'blue' ),
	'field_panels_number' => '0',
);
$settings = array(
	'title'       => 'Nature',
	'content'     => '<p>Mountain trail</p>',
	'acf'         => $metadata,
	'_acf_fields' => array( 'temporary' ),
);
$updates  = 0;
$save     = static function ( $target ) use ( &$updates ) {
	if ( is_string( $target ) && strpos( $target, 'widget_' ) === 0 ) {
		++$updates;
	}
};
$present  = AdvancedFields::available();
if ( $present ) {
	acf_add_local_field_group(
		array(
			'key'      => 'group_panels_test',
			'title'    => 'Mountain walk',
			'location' => array(
				array(
					array(
						'param'    => 'widget',
						'operator' => '==',
						'value'    => 'custom_html',
					),
				),
				array(
					array(
						'param'    => 'widget',
						'operator' => '==',
						'value'    => 'siteorigin-panels-builder',
					),
				),
			),
			'fields'   => array(
				array(
					'key'   => 'field_panels_guide',
					'name'  => 'panels_guide',
					'label' => 'Hiking guide',
					'type'  => 'text',
				),
				array(
					'key'     => 'field_panels_colors',
					'name'    => 'panels_colors',
					'label'   => 'Colors',
					'type'    => 'checkbox',
					'choices' => array(
						'0'      => 'Green',
						'blue'   => 'Blue',
						'yellow' => 'Yellow',
					),
				),
				array(
					'key'   => 'field_panels_number',
					'name'  => 'panels_number',
					'label' => 'Grade',
					'type'  => 'number',
					'min'   => 0,
				),
			),
		)
	);
	add_action( 'acf/save_post', $save, 1 );
}
$id = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_title'  => 'Custom fields',
		'post_status' => 'draft',
	)
);
try {
	$catalog = Editor::widgets();
	$expect( $catalog[ $class ]['acf'] === $present, 'Widget catalog does not match ACF groups.' );
	$expect( ! $catalog['WP_Widget_Calendar']['acf'], 'An unrelated widget claimed fields.' );
	$normal = Widgets::update( $class, $settings, array(), true );
	$expect( $normal['acf'] === $metadata && ! isset( $normal['_acf_fields'] ), 'Core widget update lost ACF data or stored a field list.' );
	$expect( Widgets::update( $class, array( 'content' => 'Later' ), $normal, true )['acf'] === $metadata, 'An older form erased dormant custom fields.' );
	$doc               = array(
		'grids'      => array( array( 'cells' => 1 ) ),
		'grid_cells' => array(
			array(
				'grid'   => 0,
				'weight' => 1,
			),
		),
		'widgets'    => array(
			$settings + array(
				'panels_info' => array(
					'class' => $class,
					'grid'  => 0,
					'cell'  => 0,
				),
			),
		),
	);
	$layout            = $doc;
	$layout['widgets'] = array(
		array(
			'panels_info' => array(
				'class' => 'SiteOrigin_Panels_Widgets_Layout',
				'grid'  => 0,
				'cell'  => 0,
			),
			'panels_data' => $doc,
			'acf'         => $metadata,
			'_acf_fields' => 'temporary',
		),
	);
	Admin::single()->save( $id, $layout );
	$saved  = get_post_meta( $id, 'panels_data', true );
	$parent = $saved['widgets'][0];
	$child  = $parent['panels_data']['widgets'][0];
	$expect( $parent['acf'] === $metadata && $child['acf'] === $metadata, 'Nested layout changed field values.' );
	$expect( ! isset( $parent['_acf_fields'] ) && ! isset( $child['_acf_fields'] ), 'Nested layout saved form state.' );
	$expect( strpos( get_post_field( 'post_content', $id ), 'Table Mountain' ) === false, 'Private custom fields were added to the portable copy.' );
	if ( $present ) {
		$form                   = new WP_REST_Request( 'POST', '/' . Routes::API . '/form' );
		$form['postId']         = $id;
		$form['widgetClass']    = $class;
		$form['instance']       = $settings;
		$form['extensionsOnly'] = true;
		$loaded                 = rest_do_request( $form )->get_data();
		$html                   = $loaded['html'] ?? '';
		$expect( strpos( $html, $loaded['prefix'] . '[acf][field_panels_guide]' ) !== false && strpos( $html, 'value="Table Mountain"' ) !== false, 'Saved ACF value unavailable to the form.' );
		$expect( strpos( $html, $loaded['prefix'] . '[content]' ) === false, 'Extension-only request rendered the native form too.' );
		$expect( preg_match( '/field_panels_colors\]\[\]" value="0" checked/', $html ) && preg_match( '/field_panels_colors\]\[\]" value="blue" checked/', $html ), 'First or second checkbox value missing.' );
		$expect( strpos( $html, 'field_panels_number]" value="0"' ) !== false, 'Saved numeric zero was lost.' );
		$expect( strpos( Widgets::form( $class, array() )['html'], 'Table Mountain' ) === false, 'Field value leaked to another form of the same type.' );
		$input                              = $settings;
		$input['acf']['field_neighbour']    = 'Belongs to a different widget';
		$input['acf']['field_panels_guide'] = 'New name';
		$edited                             = Widgets::update( $class, $input, $normal, true );
		$expect( ! isset( $edited['acf']['field_neighbour'] ) && $edited['acf']['field_panels_guide'] === 'New name', 'Field scope did not match the widget.' );
		$input['acf']['field_panels_number'] = '-10';
		try {
			Widgets::update( $class, $input, $normal, true );
			throw new RuntimeException( 'The field minimum was ignored.' );
		} catch ( InvalidArgumentException $exception ) {
			++$checks;
		}
		$expect( $updates === 0, 'A transient widget edit attempted to save a sidebar option.' );
	} else {
		$settings['acf']['field_repeater'] = array(
			0               => array( 'field_panels_number' => 0 ),
			'acfcloneindex' => array(),
		);
		$values                            = Widgets::update( $class, $settings, array(), true );
		$expect( $values['acf']['field_repeater'] === array( array( 'field_panels_number' => 0 ) ), 'Template row or zero index mishandled.' );
	}
	WP_CLI::success( "$checks custom field checks passed " . ( $present ? 'with ACF.' : 'with ACF disabled.' ) );
} finally {
	remove_action( 'acf/save_post', $save, 1 );
	wp_delete_post( $id, true );
}
