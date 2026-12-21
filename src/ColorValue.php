<?php
namespace SiteOrigin\Panels;

/** Keep the most recently edited color space to avoid compounding rounding errors. */
class ColorValue extends Color {
	const COLOR_RGB   = 'rgb';
	const COLOR_LAB   = 'lab';
	const COLOR_HSV   = 'hsv';
	const COLOR_HEX   = 'hex';
	const COLOR_GREY  = 'grey';
	const COLOR_RGB_R = 'red';
	const COLOR_RGB_G = 'green';
	const COLOR_RGB_B = 'blue';
	const COLOR_HSV_H = 'hue';
	const COLOR_HSV_S = 'sat';
	const COLOR_HSV_V = 'val';
	const COLOR_LAB_L = 'lum';
	const COLOR_LAB_A = 'a';
	const COLOR_LAB_B = 'b';

	const CHANNELS = array(
		'rgb' => array( self::COLOR_RGB_R, self::COLOR_RGB_G, self::COLOR_RGB_B ),
		'hsv' => array( self::COLOR_HSV_H, self::COLOR_HSV_S, self::COLOR_HSV_V ),
		'lab' => array( self::COLOR_LAB_L, self::COLOR_LAB_A, self::COLOR_LAB_B ),
	);
	private $space;
	private $values;
	private $history = array();

	public function __construct( $color, $type = self::COLOR_HEX ) {
		$this->replace( $type, $color );
	}

	private function replace( $format, $input ) {
		if ( $format === self::COLOR_HEX ) {
			$input  = self::hex2rgb( $input );
			$format = self::COLOR_RGB;
		} elseif ( $format === self::COLOR_GREY && is_numeric( $input ) ) {
			$input  = array( 1, 0, self::maxmin( (float) $input, 0, 1 ) );
			$format = self::COLOR_HSV;
		}
		if ( ! isset( self::CHANNELS[ $format ] ) || ! is_array( $input ) || count( $input ) !== 3 || count( array_filter( $input, 'is_numeric' ) ) !== 3 ) {
			throw new \InvalidArgumentException( 'Expected three numeric color components.' );
		}
		$this->space  = $format;
		$this->values = array_values( $input );
	}

	private function components( $format ) {
		if ( $format === $this->space ) {
			return $this->values;
		}
		// Both format names come from the fixed channel table.
		$method = $this->space . '2' . $format;
		return self::$method( $this->values );
	}

	public function __get( $name ) {
		if ( $name === self::COLOR_HEX ) {
			return (string) $this;
		}
		if ( isset( self::CHANNELS[ $name ] ) ) {
			return $this->components( $name );
		}
		foreach ( self::CHANNELS as $format => $keys ) {
			$index = array_search( $name, $keys, true );
			if ( $index !== false ) {
				return $this->components( $format )[ $index ];
			}
		}
		return null;
	}

	public function __set( $name, $value ) {
		if ( isset( self::CHANNELS[ $name ] ) || $name === self::COLOR_HEX || $name === self::COLOR_GREY ) {
			$this->replace( $name, $value );
		} else {
			foreach ( self::CHANNELS as $format => $keys ) {
				$index = array_search( $name, $keys, true );
				if ( $index !== false ) {
					$parts           = $this->components( $format );
					$parts[ $index ] = $value;
					$this->replace( $format, $parts );
					break;
				}
			}
		}
		$this->history[] = $name;
	}

	public function get_changed() {
		return $this->history;
	}

	public function __toString() {
		return self::rgb2hex( $this->components( self::COLOR_RGB ) );
	}

	public static function distance( self $c1, self $c2 ) {
		$delta = 0;
		$other = $c2->lab;
		foreach ( $c1->lab as $key => $part ) {
			$delta += ( $other[ $key ] - $part ) ** 2;
		}
		return sqrt( $delta );
	}
}
