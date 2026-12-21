<?php
namespace SiteOrigin\Panels;

/** Supply the annotations requested by older callers of the mirror renderer. */
final class PostContentFilters {
	private static $active     = 0;
	private static $shortcodes = 0;

	public static function add_filters( $is_block_editor = false ) {
		if ( self::$active++ === 0 ) {
			foreach ( array( 'row', 'cell', 'widget' ) as $name ) {
				add_filter( "siteorigin_panels_{$name}_attributes", array( self::class, $name . '_attributes' ), 99, 2 );
			}
		}
		if ( ! $is_block_editor && self::$shortcodes++ === 0 ) {
			WidgetShortcode::add_filters();
		}
	}

	public static function remove_filters( $is_block_editor = false ) {
		if ( ! $is_block_editor && self::$shortcodes > 0 && --self::$shortcodes === 0 ) {
			WidgetShortcode::remove_filters();
		}
		if ( self::$active > 0 && --self::$active === 0 ) {
			foreach ( array( 'row', 'cell', 'widget' ) as $name ) {
				remove_filter( "siteorigin_panels_{$name}_attributes", array( self::class, $name . '_attributes' ), 99 );
			}
		}
	}

	private static function annotate( $attributes, $spec, array $fields ) {
		if ( ! empty( $spec['style'] ) ) {
			// esc_attr preserves named HTML entities. A literal &quot; in JSON must
			// survive the browser's entity decoding before the importer reads it.
			$attributes['data-style'] = wp_json_encode( $spec['style'], JSON_HEX_AMP | JSON_HEX_TAG );
		}
		foreach ( $fields as $key ) {
			if ( ! isset( $spec[ $key ] ) || ! is_scalar( $spec[ $key ] ) || $spec[ $key ] === '' ) {
				continue;
			}
			$value = $spec[ $key ];
			if ( $key === 'color_label' && is_numeric( $value ) ) {
				$value = (int) $value;
			} elseif ( $key === 'ratio' ) {
				$value = (float) $value;
			}
			$attributes[ 'data-' . str_replace( '_', '-', $key ) ] = $value;
		}
		return $attributes;
	}

	public static function widget_attributes( $attributes, $widget ) {
		return self::annotate( $attributes, $widget, array( 'label' ) );
	}

	public static function cell_attributes( $attributes, $cell ) {
		return self::annotate( $attributes, $cell, array( 'weight' ) );
	}

	public static function row_attributes( $attributes, $row ) {
		return self::annotate( $attributes, $row, array( 'ratio', 'ratio_direction', 'color_label', 'label' ) );
	}
}
