<?php
namespace SiteOrigin\Panels;

/** Spacing callbacks are public so themes can replace, remove or reorder them. */
trait Spacing {
	private function registerSpacing() {
		add_filter( 'siteorigin_panels_css_row_gutter', array( $this, 'filter_row_gutter' ), 10, 2 );
		add_filter( 'siteorigin_panels_css_row_margin_bottom', array( $this, 'filter_row_bottom_margin' ), 10, 2 );
		add_filter( 'siteorigin_panels_css_row_mobile_margin_bottom', array( $this, 'filter_row_mobile_bottom_margin' ), 10, 2 );
		add_filter( 'siteorigin_panels_css_cell_mobile_margin_bottom', array( $this, 'filter_row_cell_bottom_margin' ), 10, 5 );
		add_filter( 'siteorigin_panels_css_widget_css', array( $this, 'filter_widget_style_css' ), 10, 2 );
		add_filter( 'siteorigin_panels_css_tablet_mobile_margin', array( $this, 'filter_widget_tablet_margin' ), 10, 5 );
		// A separate unprefixed hook shipped with the first tablet margin control.
		add_filter( 'filter_widget_tablet_margin', array( $this, 'filter_widget_tablet_margin' ), 10, 5 );
		add_filter( 'siteorigin_panels_css_widget_mobile_margin', array( $this, 'filter_widget_mobile_margin' ), 10, 5 );
	}

	/** Old controls used a bare zero for inheritance, but accepted a zero with a unit. */
	private static function overrideLength( $value, $default = '' ) {
		if ( ( $value === '0' || $value === 0 || $value === 0.0 ) && CssMode::current() === 'legacy' ) {
			return $default;
		}
		return self::length( $value, $default );
	}

	public static function filter_row_gutter( $gutter, $grid ) {
		return self::overrideLength( $grid['style']['gutter'] ?? null, $gutter );
	}

	public static function filter_row_bottom_margin( $margin, $grid ) {
		return self::overrideLength( $grid['style']['bottom_margin'] ?? null, $margin );
	}

	public static function filter_row_mobile_bottom_margin( $margin, $grid ) {
		return self::overrideLength( $grid['style']['mobile_bottom_margin'] ?? null, $margin );
	}

	public static function filter_row_cell_bottom_margin( $margin, $cell, $ci, $row, $ri ) {
		return self::overrideLength( $row['style']['mobile_cell_margin'] ?? null, $margin );
	}

	public static function filter_widget_tablet_margin( $margin, $widget, $wi, $panels_data, $post_id ) {
		$value = self::length( $widget['style']['tablet_margin'] ?? null );
		return $value === '' ? $margin : $value;
	}

	public static function filter_widget_mobile_margin( $margin, $widget, $wi, $panels_data, $post_id ) {
		$value = self::length( $widget['style']['mobile_margin'] ?? null );
		return $value === '' ? $margin : $value;
	}

	public static function filter_widget_style_css( $widget_css, $widget_style_data ) {
		$space = self::overrideLength( $widget_style_data['margin'] ?? null );
		if ( $space !== '' && ! siteorigin_panels_setting( 'inline-styles' ) ) {
			$widget_css['margin'] = $space;
		}
		return $widget_css;
	}

	/** An explicit zero must reset the desktop value, unlike an empty control. */
	public static function responsiveLength( $value ): string {
		$space = self::length( $value );
		return $space !== '' && siteorigin_panels_setting( 'inline-styles' ) ? $space . ' !important' : $space;
	}

	public static function rowMargin( $row, $ri, $data, $id, $last ): string {
		$default = $last && ! siteorigin_panels_setting( 'margin-bottom-last-row' ) ? '' : self::length( siteorigin_panels_setting( 'margin-bottom' ), '30px' );
		return self::length( apply_filters( 'siteorigin_panels_css_row_margin_bottom', $default, $row, $ri, $data, $id ) );
	}
}
