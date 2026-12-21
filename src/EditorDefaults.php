<?php
namespace SiteOrigin\Panels;

/** Editor presets are part of the PHP extension API, including legacy slugs. */
final class EditorDefaults {
	/** Use the registered widgets' own defaults, ranges and choices, including theme image sizes. */
	public static function mediaWidgets(): array {
		$media = array();
		foreach ( array( 'Image', 'Gallery', 'Audio', 'Video' ) as $kind ) {
			$class  = 'WP_Widget_Media_' . $kind;
			$widget = Widgets::registered( $class );
			if ( ! $widget instanceof $class || ! $widget instanceof \WP_Widget_Media ) {
				continue;
			}
			foreach ( (array) $widget->get_instance_schema() as $name => $field ) {
				if ( ! is_string( $name ) || ! is_array( $field ) ) {
					continue;
				}
				$default = $field['default'] ?? null;
				if ( is_scalar( $default ) && ( ! is_float( $default ) || is_finite( $default ) ) ) {
					$media[ $class ][ $name ]['default'] = $default;
				} elseif ( $name === 'ids' && is_array( $default ) ) {
					$media[ $class ][ $name ]['default'] = array_values( array_filter( $default, 'is_numeric' ) );
				}
				if ( is_array( $field['enum'] ?? null ) ) {
					$media[ $class ][ $name ]['enum'] = array_values( array_filter( $field['enum'], 'is_string' ) );
				}
				foreach ( array( 'minimum', 'maximum' ) as $bound ) {
					if ( is_numeric( $field[ $bound ] ?? null ) && is_finite( (float) $field[ $bound ] ) ) {
						$media[ $class ][ $name ][ $bound ] = $field[ $bound ] + 0;
					}
				}
			}
		}
		return $media;
	}

	/** Translate filtered template attributes into constraints for the React controls. */
	public static function columnCount(): array {
		if ( ! has_filter( 'siteorigin_panels_row_column_count_input' ) ) {
			return array();
		}
		$defaults   = array(
			'type'  => 'number',
			'min'   => 1,
			'max'   => 12,
			'name'  => 'cells',
			'id'    => 'so-row-count-input',
			'class' => 'so-row-field',
			'value' => 2,
		);
		$field      = apply_filters( 'siteorigin_panels_row_column_count_input', '<input' . Html::attributes( $defaults ) . ' />' );
		$input      = is_string( $field ) && preg_match( '/<input\b([^>]*)>/i', $field, $match );
		$attributes = $input ? array_change_key_case( wp_kses_hair( trim( $match[1] ), array() ) ) : array();
		$number     = static function ( $key, $fallback ) use ( $attributes ) {
			$value = $attributes[ $key ]['value'] ?? '';
			return preg_match( '/^[1-9][0-9]*\z/', $value ) ? min( 32, (int) $value ) : $fallback;
		};
		$minimum    = $number( 'min', 1 );
		return array(
			'columnCount' => array(
				'min'      => $minimum,
				'max'      => max( $minimum, $number( 'max', 12 ) ),
				'step'     => $number( 'step', 1 ),
				'disabled' => ! $input || isset( $attributes['disabled'] ) || isset( $attributes['readonly'] ) || strtolower( $attributes['type']['value'] ?? '' ) === 'hidden',
			),
		);
	}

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
