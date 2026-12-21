<?php
namespace SiteOrigin\Panels;

/**
 * Classic rows size the columns first and distribute the space left over.
 * Keep the stored weights, even when splitters have rounded them. Themes
 * and add-ons also use these column IDs to override individual widths.
 */
final class ClassicGrid {
	private $sheet;
	private $options;

	public function __construct( Css $sheet, string $base, array $options, string $widgetGap, string $lastGap ) {
		$this->sheet   = $sheet;
		$this->options = $options;
		if ( ! $options['inline-styles'] ) {
			$sheet->add_css( "$base .so-panel", array( 'margin-bottom' => $widgetGap ) );
			$sheet->add_css( "$base .so-panel:last-of-type", array( 'margin-bottom' => $lastGap ) );
		}
		if ( $options['responsive'] ) {
			$phone = Css::maximum( Settings::width( 'mobile' ) );
			$sheet->add_css( "$base .panel-grid-cell", array( 'padding' => 0 ), $phone );
			$sheet->add_css( "$base .panel-grid .panel-grid-cell-mobile-last", array( 'margin-bottom' => 0 ), $phone );
		}
	}

	private static function width( float $fraction, string $gutter ): array {
		$percent = number_format( $fraction * 100, 4, '.', '' );
		$width   = rtrim( rtrim( $percent, '0' ), '.' ) . '%';
		$values  = array( $width );
		if ( (int) $gutter !== 0 && $fraction !== 1.0 ) {
			$rest     = rtrim( rtrim( number_format( 1 - $fraction, 12, '.', '' ), '0' ), '.' );
			$values[] = "calc($width - $gutter * $rest)";
		}
		return $values;
	}

	public function row( string $key, array $weights, string $gutter, string $margin, string $align, bool $reverse, int $collapse, bool $pairs, bool $full ) {
		$sheet     = $this->sheet;
		$row       = "#pg-$key";
		$wrapper   = $full ? "$row>.panel-row-style>.so-panels-full-wrapper" : "$row>.panel-row-style";
		$container = "$row.panel-no-style,$wrapper";
		$direct    = "$row>.panel-grid-cell";
		$styled    = "$wrapper>.panel-grid-cell";
		$columns   = "$direct,$styled";
		$sheet->add_css( $container, array( 'align-items' => $align ) );
		foreach ( $weights as $ci => $weight ) {
			$cell = "#pgc-$key-" . Layout::identifier( $ci );
			$sheet->add_css( $cell, array( 'width' => self::width( $weight, $gutter ) ) );
		}
		if ( $this->options['responsive'] && ! $this->options['display-empty-rows-with-background'] ) {
			$sheet->add_css( "$row .panel-grid-cell-empty", array( 'display' => 'none' ), Css::maximum( Settings::width( 'mobile' ) ) );
		}
		if ( ! $collapse ) {
			return;
		}
		if ( $pairs && count( $weights ) > 2 && ! $full ) {
			$tablet = Settings::width( 'tablet' ) . ':' . ( $collapse + 1 );
			$sheet->add_css( $container, array( 'flex-wrap' => $reverse ? 'wrap-reverse' : 'wrap' ), $tablet );
			$sheet->add_css(
				$columns,
				array(
					'flex'          => '0 1 50%',
					'margin-right'  => 0,
					'margin-bottom' => $margin,
				),
				$tablet
			);
			if ( (float) $gutter > 0 ) {
				// Unwrapped columns historically got padding on both sides.
				$half = "calc($gutter / 2)";
				$sheet->add_css( "$direct,$styled:nth-child(odd)", array( 'padding-right' => $half ), $tablet );
				$sheet->add_css( "$direct,$styled:nth-child(even)", array( 'padding-left' => $half ), $tablet );
			}
		}
		$phone = Css::maximum( $collapse );
		$sheet->add_css( $container, array( 'flex-direction' => $reverse ? 'column-reverse' : 'column' ), $phone );
		$sheet->add_css(
			$columns,
			array(
				'width'        => '100%',
				'margin-right' => 0,
			),
			$phone
		);
	}

	public function widgetMargin( $margin ): string {
		$value = empty( $margin ) ? '' : Styles::responsiveLength( $margin );
		if ( $value !== '' || empty( $this->options['widget-mobile-margin-bottom'] ) ) {
			return $value;
		}
		$bottom = Styles::length( $this->options['widget-mobile-margin-bottom'] );
		return $bottom === '' ? '' : Styles::responsiveLength( '0 0 ' . $bottom );
	}
}
