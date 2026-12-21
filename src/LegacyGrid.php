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
