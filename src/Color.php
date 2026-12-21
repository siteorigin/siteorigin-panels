<?php
namespace SiteOrigin\Panels;

/**
 * Compatibility for theme color calculations. RGB uses 0–255, HSV uses
 * fractions, XYZ uses a D65 white point with Y=100 and Lab uses hundredths
 * of the usual CIE coordinates. Keep the matrix precision of stored presets.
 */
class Color {
	const WHITE = array( 95.047, 100.0, 108.883 );

	public static function rgb( $input ) {
		return is_array( $input ) ? $input : array_fill( 0, 3, is_float( $input ) ? $input * 255 : $input );
	}

	public static function maxmin( $i, $min, $max ) {
		return max( $min, min( $max, $i ) );
	}

	private static function channel( $number ) {
		return round( self::maxmin( $number, 0, 255 ) );
	}

	public static function hex2rgb( $hex ) {
		if ( ! is_string( $hex ) || ! preg_match( '/^#(?:[0-9a-f]{3}|[0-9a-f]{6})\z/i', $hex ) ) {
			throw new \InvalidArgumentException( 'Invalid hex color' );
		}
		$digits = substr( $hex, 1 );
		if ( strlen( $digits ) === 3 ) {
			$digits = preg_replace( '/(.)/', '$1$1', $digits );
		}
		return array_map( 'floatval', sscanf( $digits, '%02x%02x%02x' ) );
	}

	public static function rgb2hex( $rgb ) {
		return vsprintf( '#%02X%02X%02X', array_map( array( self::class, 'channel' ), self::rgb( $rgb ) ) );
	}

	public static function float2hex( $float ) {
		return self::rgb2hex( self::rgb( (float) $float ) );
	}

	public static function rgb2hsv( $rgb ) {
		$vector = array_values( self::rgb( $rgb ) );
		$peak   = max( $vector );
		$range  = $peak - min( $vector );
		$hue    = 0.0;
		if ( $range > 0 ) {
			$axis   = array_search( $peak, $vector, true );
			$offset = ( $vector[ ( $axis + 1 ) % 3 ] - $vector[ ( $axis + 2 ) % 3 ] ) / $range;
			$hue    = ( 2 * $axis + $offset ) / 6;
			$hue   -= floor( $hue );
		}
		return array( $hue, $peak ? $range / $peak : 0, $peak / 255 );
	}

	public static function hsv2rgb( $hsv ) {
		list( $hue, $saturation, $value ) = $hsv;
		$turn                             = 6 * ( $hue - floor( $hue ) );
		$result                           = array();
		foreach ( array( 5, 3, 1 ) as $offset ) {
			$phase    = fmod( $turn + $offset, 6 );
			$scale    = self::maxmin( min( $phase, 4 - $phase ), 0, 1 );
			$result[] = self::channel( 255 * $value * ( 1 - $scale * $saturation ) );
		}
		return $result;
	}

	private static function transform( array $vector, array $matrix ) {
		$output = array();
		foreach ( $matrix as $coefficients ) {
			$sum = 0;
			foreach ( $coefficients as $index => $coefficient ) {
				$sum += $vector[ $index ] * $coefficient;
			}
			$output[] = $sum;
		}
		return $output;
	}

	public static function rgb2xyz( array $rgb ) {
		$linear = array_map(
			static function ( $channel ) {
				$part = $channel / 255;
				return $part <= 0.04045 ? $part / 12.92 : ( ( $part + 0.055 ) / 1.055 ) ** 2.4;
			},
			$rgb
		);
		return self::transform(
			$linear,
			array(
				array( 41.24, 35.76, 18.05 ),
				array( 21.26, 71.52, 7.22 ),
				array( 1.93, 11.92, 95.05 ),
			)
		);
	}

	public static function xyz2rgb( $xyz ) {
		$linear = self::transform(
			$xyz,
			array(
				array( 0.032406, -0.015372, -0.004986 ),
				array( -0.009689, 0.018758, 0.000415 ),
				array( 0.000557, -0.002040, 0.010570 ),
			)
		);
		return array_map(
			static function ( $part ) {
				$encoded = $part <= 0.0031308 ? 12.92 * $part : 1.055 * ( $part ** ( 1 / 2.4 ) ) - 0.055;
				return self::channel( 255 * $encoded );
			},
			$linear
		);
	}

	public static function xyz2lab( array $xyz ) {
		list( $x, $y, $z ) = array_map(
			static function ( $component, $white ) {
				$ratio = $component / $white;
				return $ratio <= 0.008856 ? 7.787 * $ratio + ( 4 / 29 ) : $ratio ** ( 1 / 3 );
			},
			$xyz,
			self::WHITE
		);
		return array( 1.16 * $y - 0.16, 5 * ( $x - $y ), 2 * ( $y - $z ) );
	}

	public static function lab2xyz( array $lab ) {
		list( $l, $a, $b ) = $lab;
		$middle            = ( $l + 0.16 ) / 1.16;
		return array_map(
			static function ( $part, $white ) {
				$cube = $part ** 3;
				return $white * ( $cube <= 0.008856 ? ( $part - 4 / 29 ) / 7.787 : $cube );
			},
			array( $middle + $a / 5, $middle, $middle - $b / 2 ),
			self::WHITE
		);
	}

	public static function rgb2lab( $rgb ) {
		return self::xyz2lab( self::rgb2xyz( self::rgb( $rgb ) ) );
	}

	public static function lab2rgb( $lab ) {
		return self::xyz2rgb( self::lab2xyz( $lab ) );
	}

	public static function lab2hsv( $lab ) {
		return self::rgb2hsv( self::lab2rgb( $lab ) );
	}

	public static function hsv2lab( $hsv ) {
		return self::rgb2lab( self::hsv2rgb( $hsv ) );
	}
}
