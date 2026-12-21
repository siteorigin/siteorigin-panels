<?php
/** Temporary controls for the isolated editor test. */
namespace SiteOrigin\Panels\Tests\StyleFixture;

if ( ! defined( 'ABSPATH' ) || wp_get_environment_type() !== 'local' ) {
	return;
}

add_filter(
	'siteorigin_panels_general_style_fields',
	static function ( $fields, $post_id, $args ) {
		$control                = array(
			'type'    => 'so_test_marker',
			'context' => $args['widget'] ?? $args['index'] ?? $args['type'] ?? '',
		);
		$fields['guide_marker'] = array(
			'name'    => 'Trail marker',
			'default' => 'Harbour',
		) + $control;
		$fields['guide_plan']   = array(
			'name'   => 'Trail plan',
			'type'   => 'toggle',
			'fields' => array(
				'route' => array( 'name' => 'Trail route' ) + $control,
			),
		);
		return $fields;
	},
	20,
	3
);
add_filter(
	'siteorigin_panels_style_field_so_test_marker',
	static function ( $field, $name, $value, $key, $style ) {
		$detail = $key . '_detail';
		return sprintf(
			'<label>Stop<input name="%1$s" value="%2$s" data-context="%3$s" /></label>
			<label>Detail<input name="style[%4$s]" value="%5$s" /></label>
			<input type="hidden" name="style[another_field]" value="placeholder" />',
			esc_attr( $name ),
			esc_attr( $value ),
			esc_attr( $field['context'] ),
			esc_attr( $detail ),
			esc_attr( $style[ $detail ] ?? '' )
		);
	},
	10,
	5
);
