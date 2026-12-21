<?php
namespace SiteOrigin\Panels;

final class Html {
	public static function key( $attr ): string {
		if ( ! is_string( $attr ) || ! preg_match( '/^(?!(?:on|srcdoc|formaction|xmlns|xlink))[a-z][a-z0-9_.:-]*\z/i', $attr ) ) {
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
			$entry = trim( (string) $entry );
			if ( $entry === '' ) {
				continue;
			}
			// Most entries are already a single class. Filters can supply several.
			if ( strpbrk( $entry, " \t\n\r\v\f" ) === false ) {
				$unique[ $entry ] = true;
				continue;
			}
			foreach ( preg_split( '/\s+/', $entry, -1, PREG_SPLIT_NO_EMPTY ) as $name ) {
				$unique[ $name ] = true;
			}
		}
		return implode( ' ', array_keys( $unique ) );
	}

	public static function attributes( array $map ): string {
		$result = '';
		foreach ( $map as $name => $value ) {
			if ( $value === false || $value === null || $value === '' || ! self::key( $name ) ) {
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
		static $keys = array(
			'post'         => null,
			'wp_query'     => null,
			'wp_the_query' => null,
			'id'           => null,
			'authordata'   => null,
			'currentday'   => null,
			'currentmonth' => null,
			'page'         => null,
			'pages'        => null,
			'multipage'    => null,
			'more'         => null,
			'numpages'     => null,
		);
		// Iterate only the loop keys. Copy by value, including nulls, even if
		// the caller holds a reference to one of the globals.
		$snapshot = array_intersect_key( $keys, $GLOBALS );
		foreach ( $snapshot as $name => $unused ) {
			$snapshot[ $name ] = $GLOBALS[ $name ];
		}
		$level = ob_get_level();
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
			foreach ( $keys as $name => $unused ) {
				if ( array_key_exists( $name, $snapshot ) ) {
					$GLOBALS[ $name ] = $snapshot[ $name ];
				} else {
					unset( $GLOBALS[ $name ] );
				}
			}
		}
	}
}
