<?php
namespace SiteOrigin\Panels;

/** Editor presets are part of the PHP extension API, including legacy slugs. */
final class EditorDefaults {
	private static function ratios() {
		$alternates = array(
			2 => array( array( 25, 75 ), array( 61.8, 38.2 ) ),
			3 => array( array( 25, 50, 25 ) ),
			4 => array( array( 10, 40, 40, 10 ) ),
			5 => array( array( 10, 15, 30, 15, 30 ) ),
		);
		foreach ( $alternates as $size => $options ) {
			array_unshift( $alternates[ $size ], array_fill( 0, $size, (int) ( 100 / $size ) ) );
		}
		$choices = array();
		foreach ( (array) apply_filters( 'siteorigin_panels_column_sizes', $alternates ) as $size => $presets ) {
			foreach ( (array) $presets as $weights ) {
				if ( ! is_array( $weights ) || count( $weights ) !== (int) $size || ! $weights ) {
					continue;
				}
				$ratio = array();
				foreach ( $weights as $weight ) {
					if ( ! is_numeric( $weight ) || ! is_finite( (float) $weight ) || round( (float) $weight, 2 ) <= 0 ) {
						continue 2;
					}
					$ratio[] = round( (float) $weight, 2 );
				}
				$choices[ $size ][] = $ratio;
			}
		}
		return $choices;
	}

	public static function options( $actions = array() ): array {
		$shortcuts   = array_map(
			static function ( $name ) {
				return "SiteOrigin_Widget_{$name}_Widget";
			},
			array( 'Editor', 'Button', 'Image' )
		);
		$shortcuts[] = 'SiteOrigin_Panels_Widgets_Layout';
		$colors      = array(
			1 => __( 'soft-blue', 'siteorigin-panels' ),
			__( 'soft-red', 'siteorigin-panels' ),
			__( 'grayish-violet', 'siteorigin-panels' ),
			__( 'lime-green', 'siteorigin-panels' ),
			__( 'desaturated-yellow', 'siteorigin-panels' ),
		);
		$swap        = apply_filters( 'siteorigin_panels_live_editor_swap_widgets', array( 'WP_Widget_Text', 'WP_Widget_Custom_HTML' ) );
		return array(
			'column_sizes'             => self::ratios(),
			'default_columns'          => apply_filters( 'siteorigin_panels_default_row_columns', array_fill( 0, 2, array( 'weight' => 0.5 ) ) ),
			'contextual'               => array(
				'actions'         => $actions,
				'default_widgets' => apply_filters( 'siteorigin_panels_contextual_default_widgets', $shortcuts ),
			),
			'wpColorPickerOptions'     => apply_filters( 'siteorigin_panels_wpcolorpicker_options', array() ),
			'live_editor_swap_widgets' => array_values( array_filter( (array) $swap, 'is_string' ) ),
			'row_color'                => array(
				'default'    => apply_filters( 'siteorigin_panels_admin_row_colors_default', $colors[1] ),
				'migrations' => apply_filters( 'siteorigin_panels_admin_row_colors_migration', $colors ),
			),
		);
	}
}
