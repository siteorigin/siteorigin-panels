<?php
namespace SiteOrigin\Panels;

/**
 * WordPress extensions read and modify the public declaration map. The compact
 * renderer also records rule positions so theme overrides retain their order.
 */
class Css {
	public $css;
	private $order = array();
	private $compact;
	private $classic;

	public function __construct( bool $compact = false, bool $classic = false ) {
		$this->css     = $this->css ?? array();
		$this->compact = $compact;
		$this->classic = $classic;
	}

	public function compact(): bool {
		return $this->compact;
	}

	public static function declarations( array $properties ): string {
		$pairs = array();
		foreach ( $properties as $property => $values ) {
			if ( $values === '' || $values === null || $values === false ) {
				continue;
			}
			if ( ! preg_match( '/^[-a-zA-Z][a-zA-Z0-9_-]*\z/', (string) $property ) ) {
				continue;
			}
			foreach ( (array) $values as $value ) {
				if ( ! is_scalar( $value ) ) {
					continue;
				}
				$value = trim( (string) $value );
				if ( $value === '' || $value === 'px' || preg_match( '/[<>{};\x00-\x08]/', $value ) ) {
					continue;
				}
				$pairs[] = $property . ':' . $value;
			}
		}
		return implode( ';', $pairs );
	}

	private static function selector( $value ): bool {
		return is_string( $value ) && trim( $value ) !== '' && ! preg_match( '/[<{};\x00]/', $value );
	}

	public function add_css( $selector, $attributes, $resolution = 1920 ) {
		if ( $attributes === array() ) {
			return;
		}
		$body = self::declarations( (array) $attributes );
		if ( $body === '' || ! self::selector( $selector ) ) {
			return;
		}
		$screen = (string) $resolution;
		if ( ! preg_match( '/^(?:\d+|\d*:\d+)\z/', $screen ) ) {
			return;
		}
		if ( $this->compact ) {
			$this->order[ $screen ][] = array( $body, count( $this->css[ $screen ][ $body ] ?? array() ) );
		}
		$this->css[ $screen ][ $body ][] = $selector;
	}

	/**
	 * For generated pages, group adjacent declarations only. Continue to honor
	 * selectors added, edited or removed by a siteorigin_panels_css_object hook.
	 */
	private function rules( $screen, array $groups ): \Generator {
		$last  = '';
		$names = array();
		foreach ( $this->order[ $screen ] ?? array() as $item ) {
			list( $body, $index ) = $item;
			$name                 = $groups[ $body ][ $index ] ?? null;
			if ( ! self::selector( $name ) ) {
				continue;
			}
			unset( $groups[ $body ][ $index ] );
			if ( $names && $last !== $body ) {
				yield $last => array_keys( $names );
				$names = array();
			}
			$last           = $body;
			$names[ $name ] = true;
		}
		if ( $names ) {
			yield $last => array_keys( $names );
		}
		foreach ( $groups as $body => $selectors ) {
			if ( is_array( $selectors ) && $selectors && is_string( $body ) && ! preg_match( '/[<>{}\x00]/', $body ) ) {
				$selectors = array_filter( $selectors, array( self::class, 'selector' ) );
				if ( $selectors ) {
					yield $body => array_unique( $selectors );
				}
			}
		}
	}

	/** The PHP API reserves plain 1920 for unconditional declarations. A configured breakpoint can be the same width. */
	public static function maximum( int $width ) {
		return $width === 1920 ? '1920:0' : $width;
	}

	/** Media keys may name a maximum, a maximum and minimum, or only a minimum. */
	private function media( $width, string $body ): string {
		$bounds = explode( ':', (string) $width, 2 );
		$max    = (int) $bounds[0];
		$min    = (int) ( $bounds[1] ?? 0 );
		$query  = array();
		if ( $max && (string) $width !== '1920' ) {
			$query[] = '(max-width:' . $max . 'px)';
		}
		if ( $min ) {
			$query[] = '(min-width:' . $min . 'px)';
		}
		if ( ! $query || $body === '' ) {
			return $body;
		}
		return ( $this->compact ? '@media' : '@media ' ) . implode( ' and ', $query ) . ( $this->compact ? '{' : '{ ' ) . $body . ( $this->compact ? '}' : '} ' );
	}

	public function get_css() {
		$screens = array_keys( $this->css );
		if ( $this->classic ) {
			// Mixed integer and range keys determined which rules won on upgraded sites.
			// In particular 960:601 and 1024:601 used to fall on opposite sides of 1920.
			rsort( $screens, SORT_REGULAR );
		} else {
			usort(
				$screens,
				static function ( $a, $b ) {
					$a = (string) $a === '1920' ? PHP_INT_MAX : ( (int) $a ?: PHP_INT_MAX - 1 );
					$b = (string) $b === '1920' ? PHP_INT_MAX : ( (int) $b ?: PHP_INT_MAX - 1 );
					return $b <=> $a;
				}
			);
		}
		$output = '';
		foreach ( $screens as $width ) {
			if ( ! is_array( $this->css[ $width ] ) ) {
				continue;
			}
			$css = '';
			foreach ( $this->rules( $width, $this->css[ $width ] ) as $body => $selectors ) {
				$css .= $this->compact ? implode( ',', $selectors ) . '{' . $body . '}' :
					implode( ' , ', $selectors ) . ' { ' . $body . ' } ';
			}
			$output .= $this->media( $width, $css );
		}
		return $output;
	}

	/** CSS identifiers allow non-ASCII code points. Discard invalid byte sequences. */
	private static function safe_selector_index( $index ) {
		if ( ! is_string( $index ) || preg_match( '/^[a-zA-Z0-9_-]*\z/', $index ) ) {
			return $index;
		}
		if ( ! preg_match( '//u', $index ) ) {
			return preg_replace( '/[^a-z0-9_-]/i', '', $index );
		}
		return preg_replace( '/(?=[\x00-\x7f])[^a-zA-Z0-9_-]/', '', $index );
	}

	public static function id( $part ): string {
		if ( is_int( $part ) ) {
			return (string) $part;
		}
		return is_string( $part ) ? self::safe_selector_index( $part ) : '';
	}

	private function scope( $li, $ri, $ci, $wi, $kind, $full ): string {
		$layout = self::id( $li );
		$prefix = $full || $ri === false ? '#pl-' . $layout . ' ' : '';
		if ( $ri === false ) {
			$all = array(
				'row'    => '.panel-grid',
				'cell'   => '.panel-grid-cell',
				'widget' => '.so-panel',
			);
			return $prefix . $all[ $kind ];
		}
		$row    = self::id( $ri );
		$target = $prefix . ( is_string( $ri ) ? '#' . $row : "#pg-$layout-$row" );
		if ( $kind === 'row' ) {
			return $target;
		}
		if ( $ci === false ) {
			if ( $kind === 'widget' ) {
				return $target . ' .so-panel';
			}
			return $target . ' > .panel-grid-cell , ' . $target . ' > .panel-row-style > .panel-grid-cell';
		}
		$address = $layout . '-' . $row . '-' . self::id( $ci );
		if ( $kind === 'widget' && $wi !== false ) {
			return $prefix . '#panel-' . $address . '-' . self::id( $wi );
		}
		return $prefix . '#pgc-' . $address . ( $kind === 'widget' ? ' .so-panel' : '' );
	}

	private function addTarget( $kind, $li, $ri, $ci, $wi, $sub, $values, $width, $full ) {
		$selector = $this->scope( $li, $ri, $ci, $wi, $kind, $full );
		if ( $sub ) {
			$targets = array();
			foreach ( (array) $sub as $part ) {
				if ( is_string( $part ) ) {
					$targets[] = strpos( $part, '&' ) === false ? $selector . $part : str_replace( '&', $selector, $part );
				}
			}
			$selector = implode( $this->compact ? ',' : ', ', $targets );
		}
		$this->add_css( $selector, $values, $width );
	}

	public function add_row_css( $li, $ri = false, $sub_selector = '', $attributes = array(), $resolution = 1920, $specify_layout = false ) {
		$this->addTarget( 'row', $li, $ri, false, false, $sub_selector, $attributes, $resolution, $specify_layout );
	}

	public function add_cell_css( $li, $ri = false, $ci = false, $sub_selector = '', $attributes = array(), $resolution = 1920, $specify_layout = false ) {
		$this->addTarget( 'cell', $li, $ri, $ci, false, $sub_selector, $attributes, $resolution, $specify_layout );
	}

	public function add_widget_css( $li, $ri = false, $ci = false, $wi = false, $sub_selector = '', $attributes = array(), $resolution = 1920, $specify_layout = false ) {
		$this->addTarget( 'widget', $li, $ri, $ci, $wi, $sub_selector, $attributes, $resolution, $specify_layout );
	}

	public function element_selector( $li, $ri, $ci, $wi = false ) {
		return $this->scope( $li, $ri, $ci, $wi, $wi === false ? ( $ci === false ? 'row' : 'cell' ) : 'widget', false );
	}
}
