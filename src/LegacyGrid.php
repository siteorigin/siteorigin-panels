<?php
namespace SiteOrigin\Panels;

/**
 * Float mode works without grid, flex or custom properties. Put half of the
 * gutter inside each column and offset the outside of the row by that amount.
 */
final class LegacyGrid {
	private static function half( string $length ): string {
		if ( preg_match( '/^([0-9]*\.?[0-9]+)([a-z%]+)$/iD', $length, $parts ) ) {
			return (float) $parts[1] / 2 . $parts[2];
		}
		return '0px';
	}

	/** Older floats had a single mobile breakpoint for the entire layout. */
	public static function defaults( Css $sheet, string $base, array $settings, string $between, string $last ) {
		$sheet->add_css( "$base .so-panel", array( 'margin-bottom' => $between ) );
		$sheet->add_css( "$base .so-panel:last-child", array( 'margin-bottom' => $last ) );
		if ( ! $settings['responsive'] ) {
			return;
		}
		$phone = Css::maximum( Settings::width( 'mobile' ) );
		$sheet->add_css(
			"$base .panel-grid",
			array(
				'margin-left'  => 0,
				'margin-right' => 0,
			),
			$phone
		);
		$sheet->add_css(
			"$base .panel-grid-cell",
			array(
				'float'   => 'none',
				'width'   => 'auto',
				'padding' => 0,
			),
			$phone
		);
		$sheet->add_css( "$base .panel-grid .panel-grid-cell-mobile-last", array( 'margin-bottom' => 0 ), $phone );
		if ( ! $settings['display-empty-rows-with-background'] ) {
			$sheet->add_css( "$base .panel-grid-cell-empty", array( 'display' => 'none' ), $phone );
		}
	}

	/** Match the cascade used by sites that forced float layouts before 3.0. */
	public static function classic( Css $sheet, string $key, array $weights, string $gap, array $style, string $space, string $margin, array $options ) {
		$row    = '#pg-' . $key;
		$half   = self::half( $gap );
		$offset = (float) $half ? '-' . $half : '0';
		$sheet->add_css(
			$row,
			array(
				'margin-bottom' => $space,
				'margin-left'   => $offset,
				'margin-right'  => $offset,
			)
		);
		$wrapped = "$row>.panel-row-style>.panel-grid-cell";
		$columns = "$row>.panel-grid-cell,$wrapped";
		$sheet->add_css(
			$columns,
			array(
				'padding-left'  => $half,
				'padding-right' => $half,
			)
		);
		$right = ( $style['collapse_order'] ?? '' ) === 'right-top';
		foreach ( $weights as $i => $weight ) {
			$width = round( $weight * 100, 4 );
			$sheet->add_css(
				'#pgc-' . $key . '-' . Layout::identifier( $i ),
				array(
					'width' => $width . '%',
					'float' => $right ? 'right' : 'left',
				)
			);
		}
		if ( $options['responsive'] ) {
			// Unwrapped rows kept their trailing phone gap. Decorated rows
			// dropped it after their final cell and retained the inner gutter.
			$phone = Css::maximum( Settings::width( 'mobile' ) );
			$sheet->add_css( $columns, array( 'margin-bottom' => $margin ), $phone );
			$sheet->add_css( $wrapped . ':last-child', array( 'margin-bottom' => 0 ), $phone );
		}
	}

	public static function row( Css $sheet, $id, $ri, array $row, array $weights, string $gap, bool $reverse, int $break ) {
		$count = count( $weights );
		if ( ! $count ) {
			return;
		}
		$total    = array_sum( $weights );
		$key      = Layout::identifier( $id ) . '-' . Layout::identifier( $ri );
		$half     = $count > 1 ? self::half( $gap ) : '0px';
		$selector = '#pg-' . $key;
		$right    = is_rtl() !== $reverse;
		if ( $half !== '0px' ) {
			$sheet->add_css(
				$selector,
				array(
					'margin-left'  => '-' . $half,
					'margin-right' => '-' . $half,
				)
			);
			if ( $break ) {
				$sheet->add_css(
					$selector,
					array(
						'margin-left'  => 0,
						'margin-right' => 0,
					),
					Css::maximum( $break )
				);
			}
		}
		foreach ( $weights as $ci => $weight ) {
			$cell    = '#pgc-' . $key . '-' . Layout::identifier( $ci );
			$percent = floor( 100000000 * $weight / $total ) / 1000000;
			$sheet->add_css(
				$cell,
				array(
					'float'         => $right ? 'right' : 'left',
					'width'         => $percent . '%',
					'padding-left'  => $half,
					'padding-right' => $half,
				)
			);
			if ( $break ) {
				$sheet->add_css(
					$cell,
					array(
						'width'         => '100%',
						'float'         => 'none',
						'padding-left'  => 0,
						'padding-right' => 0,
						'display'       => $count > 1 && empty( $row['cells'][ $ci ]['widgets'] ) ? 'none' : '',
					),
					Css::maximum( $break )
				);
			}
		}
	}

	public static function headings( Css $sheet, string $target, string $scope, array $style ) {
		$ink = Styles::color( $style['heading_color'] ?? null );
		if ( $ink === '' ) {
			return;
		}
		$names = array();
		$links = array();
		for ( $i = 1; $i <= 6; ++$i ) {
			$heading = $target . '>.panel-' . $scope . '-style h' . $i;
			$names[] = $heading;
			$links[] = $heading . ' a';
		}
		$sheet->add_css( implode( ',', $names ), array( 'color' => $ink ) );
		$sheet->add_css( implode( ',', $links ), array( 'color' => 'inherit' ) );
	}
}
