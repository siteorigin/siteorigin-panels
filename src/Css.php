<?php
namespace SiteOrigin\Panels;

/** A small ordered declaration writer, shared with the public CSS filter. */
class Css {
	public $css = array();

	public static function declarations( array $properties ): string {
		$pairs = array();
		foreach ( $properties as $property => $values ) {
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

	public function add_css( $selector, $attributes, $resolution = 1920 ) {
		$body = self::declarations( (array) $attributes );
		if ( ! is_string( $selector ) || trim( $selector ) === '' || ! $body || preg_match( '/[<{};\x00]/', $selector ) ) {
			return;
		}
		$screen = max( 1, (int) $resolution );
		$rules  = $this->css[ $screen ] ?? array();
		// Merge adjacent rules only. Reordering equal rules can change the cascade.
		$last = count( $rules ) - 1;
		if ( $last >= 0 && $rules[ $last ]['body'] === $body ) {
			$this->css[ $screen ][ $last ]['selectors'][ $selector ] = true;
		} else {
			$this->css[ $screen ][] = array(
				'body'      => $body,
				'selectors' => array( $selector => true ),
			);
		}
	}

	public function get_css(): string {
		$groups = $this->css;
		krsort( $groups, SORT_NUMERIC );
		$output = '';
		foreach ( $groups as $width => $rules ) {
			$css = '';
			foreach ( $rules as $rule ) {
				$css .= implode( ',', array_keys( $rule['selectors'] ) ) . '{' . $rule['body'] . '}';
			}
			if ( $width === 1920 ) {
				$output = $css . $output;
			} else {
				$output .= '@media(max-width:' . (int) $width . 'px){' . $css . '}';
			}
		}
		return $output;
	}

	public static function id( $part ): string {
		return Layout::identifier( $part );
	}

	private function scope( $li, $ri, $ci, $wi, $kind, $full ): string {
		$layout = self::id( $li );
		$row    = self::id( $ri );
		$cell   = self::id( $ci );
		$prefix = $full || $ri === false ? '#pl-' . $layout . ' ' : '';
		$rowId  = is_string( $ri ) && ! is_numeric( $ri ) ? '#' . $row : "#pg-$layout-$row";
		if ( $kind === 'row' ) {
			return $prefix . ( $ri === false ? '.panel-grid' : $rowId );
		}
		if ( $kind === 'cell' ) {
			if ( $ri === false ) {
				return $prefix . '.panel-grid-cell';
			}
			return $prefix . ( $ci === false ? $rowId . ' .panel-grid-cell' : "#pgc-$layout-$row-$cell" );
		}
		if ( $ri === false ) {
			return $prefix . '.so-panel';
		}
		if ( $ci === false ) {
			return $prefix . $rowId . ' .so-panel';
		}
		if ( $wi === false ) {
			return $prefix . "#pgc-$layout-$row-$cell .so-panel";
		}
		return $prefix . "#panel-$layout-$row-$cell-" . self::id( $wi );
	}

	private function addTarget( $kind, $li, $ri, $ci, $wi, $sub, $values, $width, $full ) {
		$selector = $this->scope( $li, $ri, $ci, $wi, $kind, $full );
		if ( $sub ) {
			$targets = array();
			foreach ( (array) $sub as $item ) {
				foreach ( explode( ',', $item ) as $part ) {
					$part      = trim( $part );
					$targets[] = strpos( $part, '&' ) !== false ? str_replace( '&', $selector, $part ) :
						$selector . ( isset( $part[0] ) && in_array( $part[0], array( ':', '>', '+', '~' ), true ) ? '' : ' ' ) . $part;
				}
			}
			$selector = implode( ',', $targets );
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
