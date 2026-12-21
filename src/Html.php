<?php
namespace SiteOrigin\Panels;

final class Html {
	public static function key( $attr ): string {
		if ( ! is_string( $attr ) || ! preg_match( '/^[a-z][a-z0-9_.:-]*\z/i', $attr ) ||
			preg_match( '/^(?:on|srcdoc|formaction|xmlns|xlink)/i', $attr ) ) {
			return '';
		}
		return $attr;
	}

	public static function tokens( $list ): string {
		$unique = array();
		foreach ( (array) $list as $entry ) {
			if ( ! is_scalar( $entry ) ) {
				continue;
			}
			foreach ( preg_split( '/\s+/', trim( (string) $entry ) ) as $name ) {
				if ( $name !== '' ) {
					$unique[ $name ] = true;
				}
			}
		}
		return implode( ' ', array_keys( $unique ) );
	}

	public static function attributes( array $map ): string {
		$result = '';
		foreach ( $map as $name => $value ) {
			if ( ! self::key( $name ) || $value === false || $value === null ) {
				continue;
			}
			if ( is_array( $value ) ) {
				$value = self::tokens( $value );
			}
			if ( ! is_scalar( $value ) || $value === '' ) {
				continue;
			}
			if ( $name === 'style' ) {
				$value = safecss_filter_attr( (string) $value );
				if ( $value === '' ) {
					continue;
				}
			}
			// A saved editor label is plain data. Preserve literal entity spelling.
			$encoded = $name === 'data-label' || $name === 'data-color-label'
				? _wp_specialchars( wp_check_invalid_utf8( (string) $value ), ENT_QUOTES, false, true )
				: esc_attr( (string) $value );
			$result .= ' ' . $name . '="' . $encoded . '"';
		}
		return $result;
	}

	public static function div( $attributes ): string {
		return '<div' . self::attributes( (array) $attributes ) . '>';
	}

	/** Third-party widgets can run secondary loops. Restore WordPress loop state even on failure. */
	public static function capture( callable $work ): string {
		$keys     = array(
			'post',
			'wp_query',
			'wp_the_query',
			'id',
			'authordata',
			'currentday',
			'currentmonth',
			'page',
			'pages',
			'multipage',
			'more',
			'numpages',
		);
		$snapshot = array_intersect_key( $GLOBALS, array_flip( $keys ) );
		$level    = ob_get_level();
		ob_start();
		try {
			$work();
			while ( ob_get_level() > $level + 1 ) {
				ob_end_flush();
			}
			return ob_get_level() > $level ? (string) ob_get_contents() : '';
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
			foreach ( $keys as $name ) {
				if ( array_key_exists( $name, $snapshot ) ) {
					$GLOBALS[ $name ] = $snapshot[ $name ];
				} else {
					unset( $GLOBALS[ $name ] );
				}
			}
		}
	}
}
