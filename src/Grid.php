<?php
namespace SiteOrigin\Panels;

final class Grid {
	public static function reverse( array $style ): bool {
		$order = $style['collapse_order'] ?? '';
		return $order === 'right-top' || ( $order === '' && is_rtl() );
	}

	public static function compile( $id, array $data, array $rows, $theme = null, bool $legacy = false ): string {
		$preserve  = CssMode::current() === 'legacy';
		$useFlex   = ! $legacy && $preserve;
		$oldFloats = $legacy && $preserve;
		$sheet     = new Css( true, $preserve );
		$options   = siteorigin_panels_setting() + Settings::defaults();
		$base      = '#pl-' . $id;
		$margin    = Styles::length( $options['margin-bottom'], '30px' );
		$filtered  = apply_filters( 'siteorigin_panels_css_cell_margin_bottom', $margin, false, false, $data, $id );
		// WooCommerce templates let the theme space their widgets. Classic
		// omits the declaration. Modern also needs to cancel its base 30px gap.
		$widgetGap = in_array( $filtered, array( false, null, '', 'px' ), true )
			? ( $preserve ? '' : '0px' )
			: Styles::length( $filtered, $margin );
		$lastGap   = Styles::length( apply_filters( 'siteorigin_panels_css_cell_last_margin_bottom', '0px', false, false, $data, $id ) );
		$classic   = null;
		if ( $oldFloats ) {
			LegacyGrid::defaults( $sheet, $base, $options, $widgetGap, $lastGap );
		} elseif ( $useFlex ) {
			$classic = new ClassicGrid( $sheet, $base, $options, $widgetGap, $lastGap );
		}
		$grid = ! $legacy && ! $classic;
		if ( $grid ) {
			$sheet->add_css(
				$base,
				array(
					'--so-widget-gap' => $widgetGap,
					'--so-last-gap'   => $lastGap !== '0px' ? $lastGap : '',
				)
			);
		}
		$mobile = Settings::width( 'mobile' );
		$tablet = Settings::width( 'tablet' );
		if ( $grid && $options['responsive'] ) {
			$sheet->add_css( $base, array( '--so-widget-gap' => Styles::length( $options['widget-mobile-margin-bottom'] ) ), Css::maximum( $mobile ) );
		}
		$defaultGap = Styles::length( $options['margin-sides'], '30px' );
		$count      = count( $rows );
		foreach ( $rows as $ri => $row ) {
			$last     = --$count === 0;
			$rowKey   = $id . '-' . Layout::identifier( $ri );
			$selector = '#pg-' . $rowKey;
			$style    = (array) ( $row['style'] ?? array() );
			$cells    = (array) ( $row['cells'] ?? array() );
			$gap      = apply_filters( 'siteorigin_panels_css_row_gutter', $defaultGap, $row, $ri, $data );
			if ( $gap !== $defaultGap ) {
				$gap = Styles::length( $gap, '30px' );
			}
			$gap     = is_numeric( $gap ) ? '0px' : $gap;
			$space   = Styles::rowMargin( $row, $ri, $data, $id, $last && ! $classic );
			$weights = array();
			foreach ( $cells as $ci => $cell ) {
				// These two historical CSS callbacks receive the preceding column index.
				$weight         = apply_filters( 'siteorigin_panels_css_cell_weight', $cell['weight'] ?? 1, $row, $ri, $cell, (int) $ci - 1, $data, $id );
				$weights[ $ci ] = is_numeric( $weight ) && is_finite( (float) $weight ) && $weight > 0 ? min( 1000000, (float) $weight ) : 1;
			}
			if ( $oldFloats ) {
				LegacyGrid::classic( $sheet, $rowKey, $weights, $gap, $style, $space, $margin, $options );
				continue;
			}
			$rules                  = ! $grid ? array() : array(
				'--so-tracks' => self::tracks( $weights, $gap ),
				'--so-gap'    => count( $weights ) > 1 ? $gap : '',
				'--so-align'  => self::alignment( $style['cell_alignment'] ?? '' ),
			);
			$omit                   = $classic && $last && ! $options['margin-bottom-last-row'] && empty( $style['bottom_margin'] );
			$rules['margin-bottom'] = $options['inline-styles'] || $omit ? '' : $space;
			$sheet->add_css( $selector, $rules );
			$stack   = $classic ? empty( $style['collapse_behaviour'] ) : ( $style['collapse_behaviour'] ?? '' ) !== 'no_collapse';
			$reverse = self::reverse( $style );
			$break   = $mobile;
			$point   = '';
			if ( $options['responsive'] ) {
				$point = apply_filters( 'siteorigin_panels_css_row_collapse_point', '', $row, $ri, $data );
				$break = is_numeric( $point ) && (int) $point > 0 ? (int) $point : $mobile;
			}
			$pairs = $options['responsive'] && $options['tablet-layout'] && $tablet > $break;
			if ( $legacy ) {
				LegacyGrid::row( $sheet, $id, $ri, $row, $weights, $gap, $reverse, $options['responsive'] && $stack ? $break : 0 );
			} elseif ( $classic ) {
				$classic->row(
					$rowKey,
					$weights,
					$gap,
					$space,
					self::alignment( $style['cell_alignment'] ?? '' ),
					$reverse,
					$options['responsive'] && $stack ? $break : 0,
					$pairs && empty( $point ),
					$theme && ( $style['row_stretch'] ?? '' ) === 'full'
				);
			}
			if ( $pairs && ( ! $classic || $stack ) ) {
				$tabletSpace = $style['tablet_bottom_margin'] ?? '';
				$rules       = array( 'margin-bottom' => $classic && empty( $tabletSpace ) ? '' : Styles::responsiveLength( $tabletSpace ) );
				if ( $grid && $stack && count( $cells ) > 2 ) {
					$rules['--so-tracks']  = 'repeat(2,minmax(0,1fr))';
					$rules['--so-row-gap'] = $space !== '' ? $space : $margin;
				}
				$sheet->add_css( $selector, $rules, $tablet . ':' . ( $classic ? $break : $break + 1 ) );
			}
			if ( $options['responsive'] && ( ! $classic || $stack ) ) {
				$mobileSpace = ! $classic && $last && ! $options['margin-bottom-last-row'] ? '' : Styles::length( $options['row-mobile-margin-bottom'] );
				$mobileSpace = apply_filters( 'siteorigin_panels_css_row_mobile_margin_bottom', $mobileSpace, $row, $ri, $data, $id );
				$rules       = array( 'margin-bottom' => $classic && empty( $style['mobile_bottom_margin'] ) ? Styles::length( $mobileSpace ) : Styles::responsiveLength( $mobileSpace ) );
				if ( $stack && count( $cells ) > 1 ) {
					$rowGap = self::mobileGap( $sheet, $options, $row, $ri, $reverse, $data, $id, $break, $grid, (bool) $classic );
					if ( $grid ) {
						$rules['--so-tracks']  = 'minmax(0,1fr)';
						$rules['--so-row-gap'] = $rowGap;
						$rules['--so-empty']   = 'none';
						$rules['--so-align']   = 'stretch';
					}
				}
				$sheet->add_css( $selector, $rules, Css::maximum( $break ) );
			}
			foreach ( $cells as $ci => $cell ) {
				$key       = $rowKey . '-' . Layout::identifier( $ci );
				$cellId    = '#pgc-' . $key;
				$cellStyle = (array) ( $cell['style'] ?? array() );
				if ( ! $legacy && isset( $cellStyle['vertical_alignment'] ) ) {
					$sheet->add_css( $cellId, array( 'align-self' => self::alignment( $cellStyle['vertical_alignment'] ) ) );
				}
				if ( $grid && $pairs && $stack && $reverse && count( $cells ) > 2 ) {
					// Keep the original pairs together if the leading line has one item.
					$sheet->add_css(
						$cellId,
						array(
							'order'             => -intdiv( (int) $ci, 2 ),
							'grid-column-start' => (int) $ci % 2 === 0 ? 1 : 2,
						),
						$tablet . ':' . ( $break + 1 )
					);
				}
				if ( $grid && $options['responsive'] && $stack && $reverse && count( $cells ) > 1 ) {
					$sheet->add_css( $cellId, array( 'order' => count( $cells ) - (int) $ci ), Css::maximum( $break ) );
				}
				$remaining = count( $cell['widgets'] ?? array() );
				foreach ( ( $cell['widgets'] ?? array() ) as $wi => $widget ) {
					--$remaining;
					$target      = ( $classic ? $base . ' ' : '' ) . '#panel-' . $key . '-' . Layout::identifier( $wi );
					$widgetStyle = (array) ( Layout::info( $widget )['style'] ?? array() );
					$rules       = (array) apply_filters( 'siteorigin_panels_css_widget_css', array(), $widgetStyle, $row, $ri, $cell, (int) $ci - 1, $widget, $wi, $data, $id );
					if ( $legacy && ! isset( $rules['margin'] ) && ! isset( $rules['margin-bottom'] ) ) {
						$rules['margin-bottom'] = $remaining ? $widgetGap : $lastGap;
					}
					$sheet->add_css( $target, $rules );
					if ( $classic || $options['responsive'] ) {
						if ( ( $classic || $options['tablet-layout'] ) && $tablet > $mobile ) {
							$tabletMargin = apply_filters( 'siteorigin_panels_css_tablet_mobile_margin', $widgetStyle['tablet_margin'] ?? false, $widget, $wi, $data, $id );
							$sheet->add_css( $target, array( 'margin' => $classic && empty( $tabletMargin ) ? '' : Styles::responsiveLength( $tabletMargin ) ), $tablet . ':' . ( $mobile + 1 ) );
						}
						$phoneMargin = apply_filters( 'siteorigin_panels_css_widget_mobile_margin', $widgetStyle['mobile_margin'] ?? false, $widget, $wi, $data, $id );
						$sheet->add_css( $target, array( 'margin' => $classic ? $classic->widgetMargin( $phoneMargin ) : Styles::responsiveLength( $phoneMargin ) ), Css::maximum( $mobile ) );
						if ( $legacy && $remaining && Styles::length( $phoneMargin ) === '' ) {
							$sheet->add_css( $target, array( 'margin-bottom' => Styles::responsiveLength( $options['widget-mobile-margin-bottom'] ) ), Css::maximum( $mobile ) );
						}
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

	/** Keep one grid gap for a uniform stack. Extensions can vary it between individual columns. */
	private static function mobileGap( Css $sheet, $options, $row, $ri, $reverse, $data, $id, $break, $grid, $classic ): string {
		$visible = $classic ? $row['cells'] : array_filter(
			$row['cells'],
			static function ( $column ) {
				return ! empty( $column['widgets'] );
			}
		);
		if ( $reverse ) {
			$visible = array_reverse( $visible, true );
		}
		$visible = array_slice( $visible, 0, -1, true );
		$default = Styles::length( $options['mobile-cell-margin'], '30px' );
		$spaces  = array();
		foreach ( $visible as $ci => $cell ) {
			$value         = apply_filters( 'siteorigin_panels_css_cell_mobile_margin_bottom', $default, $cell, $ci, $row, $ri, $data, $id );
			$spaces[ $ci ] = $value === $default ? $default : Styles::length( $value, $default );
		}
		if ( ! $spaces ) {
			return '';
		}
		$first = reset( $spaces );
		if ( $grid && count( array_unique( $spaces ) ) === 1 && strpos( $first, '-' ) !== 0 && $first !== 'auto' ) {
			return $first;
		}
		foreach ( $spaces as $ci => $space ) {
			$sheet->add_cell_css( $id, $ri, $ci, '', array( 'margin-bottom' => $space ), Css::maximum( $break ) );
		}
		return '0';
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
