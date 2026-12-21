<?php
namespace SiteOrigin\Panels;

final class Grid {
	public static function compile( $id, array $data, array $rows, $theme = null ): string {
		$sheet     = new Css( true );
		$options   = Settings::single()->get();
		$base      = '#pl-' . $id;
		$margin    = Styles::length( $options['margin-bottom'], '30px' );
		$widgetGap = apply_filters( 'siteorigin_panels_css_cell_margin_bottom', $margin, false, false, $data, $id );
		$sheet->add_css( $base, array( '--so-widget-gap' => Styles::length( $widgetGap, $margin ) ) );
		$mobile = Settings::width( 'mobile' );
		$tablet = Settings::width( 'tablet' );
		if ( $options['responsive'] ) {
			$sheet->add_css( $base, array( '--so-widget-gap' => Styles::length( $options['widget-mobile-margin-bottom'] ) ), $mobile );
		}
		$count = count( $rows );
		foreach ( $rows as $ri => $row ) {
			$last     = --$count === 0;
			$selector = '#pg-' . $id . '-' . Layout::identifier( $ri );
			$style    = (array) ( $row['style'] ?? array() );
			$cells    = (array) ( $row['cells'] ?? array() );
			$gap      = apply_filters( 'siteorigin_panels_css_row_gutter', Styles::length( $style['gutter'] ?? '', Styles::length( $options['margin-sides'], '30px' ) ), $row, $ri, $data );
			$gap      = Styles::length( $gap, '30px' );
			$space    = Styles::length( $style['bottom_margin'] ?? '', $last && ! $options['margin-bottom-last-row'] ? '' : $margin );
			$space    = apply_filters( 'siteorigin_panels_css_row_margin_bottom', $space, $row, $ri, $data, $id );
			$weights  = array();
			foreach ( $cells as $ci => $cell ) {
				$weight    = apply_filters( 'siteorigin_panels_css_cell_weight', $cell['weight'] ?? 1, $row, $ri, $cell, $ci, $data, $id );
				$weights[] = is_numeric( $weight ) && is_finite( (float) $weight ) && $weight > 0 ? min( 1000000, (float) $weight ) : 1;
			}
			$rules = array(
				'--so-tracks'   => self::tracks( $weights, $gap ),
				'--so-gap'      => count( $weights ) > 1 ? $gap : '',
				'--so-align'    => self::alignment( $style['cell_alignment'] ?? '' ),
				'margin-bottom' => Styles::length( $space ),
			);
			$sheet->add_css( $selector, $rules );
			Styles::add( $sheet, $selector, 'row', $style );
			$stack = ( $style['collapse_behaviour'] ?? '' ) !== 'no_collapse';
			if ( $options['responsive'] && $options['tablet-layout'] ) {
				$rules = array( 'margin-bottom' => Styles::length( $style['tablet_bottom_margin'] ?? '' ) );
				if ( $stack && count( $cells ) > 2 ) {
					$rules['--so-tracks']  = 'repeat(2,minmax(0,1fr))';
					$rules['--so-row-gap'] = $gap;
				}
				$sheet->add_css( $selector, $rules, $tablet );
			}
			if ( $options['responsive'] ) {
				$break       = apply_filters( 'siteorigin_panels_css_row_collapse_point', '', $row, $ri, $data );
				$break       = is_numeric( $break ) && (int) $break > 0 ? (int) $break : $mobile;
				$mobileSpace = $style['mobile_bottom_margin'] ?? ( $last && ! $options['margin-bottom-last-row'] ? '' : $options['row-mobile-margin-bottom'] );
				$mobileSpace = apply_filters( 'siteorigin_panels_css_row_mobile_margin_bottom', $mobileSpace, $row, $ri, $data, $id );
				$rules       = array( 'margin-bottom' => Styles::length( $mobileSpace ) );
				if ( $stack && count( $cells ) > 1 ) {
					$rules['--so-tracks']  = 'minmax(0,1fr)';
					$rules['--so-row-gap'] = Styles::length( $style['mobile_cell_margin'] ?? $options['mobile-cell-margin'], '30px' );
					$rules['--so-empty']   = 'none';
					$rules['--so-align']   = 'stretch';
				}
				$sheet->add_css( $selector, $rules, $break );
			}
			foreach ( $cells as $ci => $cell ) {
				$key       = $id . '-' . Layout::identifier( $ri ) . '-' . Layout::identifier( $ci );
				$cellId    = '#pgc-' . $key;
				$cellStyle = (array) ( $cell['style'] ?? array() );
				$sheet->add_css( $cellId, array( 'align-self' => self::alignment( $cellStyle['vertical_alignment'] ?? '' ) ) );
				Styles::add( $sheet, $cellId, 'cell', $cellStyle );
				$reverse = ( $style['collapse_order'] ?? '' ) === 'right-top';
				if ( $options['responsive'] && $stack && $reverse && count( $cells ) > 1 ) {
					$sheet->add_css( $cellId, array( 'order' => count( $cells ) - $ci ), $break );
				}
				foreach ( ( $cell['widgets'] ?? array() ) as $wi => $widget ) {
					$target      = '#panel-' . $key . '-' . Layout::identifier( $wi );
					$widgetStyle = (array) ( Layout::info( $widget )['style'] ?? array() );
					Styles::add( $sheet, $target, 'widget', $widgetStyle );
					if ( isset( $widgetStyle['margin'] ) ) {
						$sheet->add_css( $target, array( 'margin-bottom' => '0' ) );
					}
				}
			}
		}
		if ( $theme ) {
			$theme->add( $sheet, $base );
		}
		$sheet  = apply_filters( 'siteorigin_panels_css_object', $sheet, $data, $id, $rows );
		$result = $sheet instanceof Css ? $sheet->get_css() : '';
		return (string) apply_filters( 'siteorigin_panels_generated_css', $result, $id, $data );
	}

	/**
	 * Original widths are weight * (row width + gutter) - gutter. Using fr
	 * units for unequal tracks would move the divider, especially on narrow rows.
	 */
	public static function tracks( array $weights, string $gap ): string {
		if ( count( $weights ) < 2 ) {
			return 'minmax(0,1fr)';
		}
		if ( max( $weights ) === min( $weights ) ) {
			return 'repeat(' . count( $weights ) . ',minmax(0,1fr))';
		}
		$total = array_sum( $weights );
		if ( ! is_finite( $total ) || $total <= 0 ) {
			return 'repeat(' . count( $weights ) . ',minmax(0,1fr))';
		}
		$tracks = array();
		foreach ( $weights as $weight ) {
			$part     = $weight / $total;
			$percent  = self::decimal( $part * 100 );
			$offset   = self::decimal( 1 - $part );
			$tracks[] = "minmax(0,calc($percent% - $gap * $offset))";
		}
		return implode( ' ', $tracks );
	}

	private static function decimal( float $value ): string {
		return rtrim( rtrim( number_format( $value, 8, '.', '' ), '0' ), '.' );
	}

	private static function alignment( $mode ): string {
		return in_array( $mode, array( 'flex-start', 'flex-end', 'center', 'stretch', 'auto', 'start', 'end' ), true ) ? $mode : '';
	}
}
