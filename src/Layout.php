<?php
namespace SiteOrigin\Panels;

/**
 * A layout is a flat persistent document. Never rebuild that document from
 * the rendering tree: doing so loses extension settings and opaque widget data.
 */
final class Layout {
	const MAX_DEPTH = 32;

	public static function emptyLayout(): array {
		return array(
			'grids'      => array(),
			'grid_cells' => array(),
			'widgets'    => array(),
		);
	}

	/** Accept JSON and historical doubly encoded exports, never PHP objects. */
	public static function decode( $input ) {
		for ( $pass = 0; is_string( $input ) && $pass < 3; ++$pass ) {
			$input = json_decode( $input, true, 256, JSON_BIGINT_AS_STRING );
			if ( json_last_error() !== JSON_ERROR_NONE ) {
				return null;
			}
		}
		return is_array( $input ) ? $input : null;
	}

	/** Old pane forms JSON-encoded an empty string. Only an empty inner editor may treat it as a layout. */
	public static function nested( $input, $previous = null ) {
		if ( $input === '""' ) {
			if ( $previous !== null && $previous !== '""' && $previous !== '' ) {
				$saved = self::validate( self::decode( $previous ), true );
				if ( ! $saved || $saved['grids'] || $saved['widgets'] ) {
					return null;
				}
			}
			return self::emptyLayout();
		}
		return self::decode( $input );
	}

	public static function identifier( $value ): string {
		if ( ! is_string( $value ) && ! is_int( $value ) ) {
			return '';
		}
		return preg_replace( '/[^\pL\pN\pM_-]/u', '', (string) $value ) ?? '';
	}

	public static function info( array $widget ): array {
		$value = $widget['panels_info'] ?? $widget['info'] ?? array();
		return is_array( $value ) ? $value : array();
	}

	public static function widgetClass( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = str_replace( array( '&#92;', '&#x5c;', '&#x5C;' ), '\\', $value );
		$value = ltrim( preg_replace( '/\\\\+/', '\\', $value ), '\\' );
		return preg_match( '/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\\\\\x80-\xff]*\z/', $value ) ? $value : '';
	}

	private static function reference( $ref, $historical ): bool {
		if ( is_int( $ref ) ) {
			return $ref >= 0;
		}
		return is_string( $ref ) && $ref !== '' && (
			preg_match( '/^(?:0|[1-9][0-9]*)\z/', $ref ) ||
			( $historical && self::identifier( $ref ) === $ref )
		);
	}

	/**
	 * New writes use dense lists. The reader can address rows by their original
	 * string keys. Accept that representation on save only for an existing map.
	 */
	public static function validate( $document, bool $historical = false ) {
		if ( ! is_array( $document ) || ! isset( $document['grids'], $document['grid_cells'] ) ) {
			return null;
		}
		if ( ! array_key_exists( 'widgets', $document ) ) {
			$document['widgets'] = array();
		}
		foreach ( array( 'grids', 'grid_cells', 'widgets' ) as $collection ) {
			$items = $document[ $collection ];
			if ( ! is_array( $items ) ) {
				return null;
			}
			$ordinal = 0;
			foreach ( $items as $key => $item ) {
				if ( ! is_array( $item ) || ( $key !== $ordinal && ( ! $historical || ! self::reference( $key, true ) ) ) ) {
					return null;
				}
				++$ordinal;
			}
		}
		$counts = array_fill_keys( array_keys( $document['grids'] ), 0 );
		foreach ( $document['grid_cells'] as $cell ) {
			$key = $cell['grid'] ?? null;
			if ( ! self::reference( $key, $historical ) || ! isset( $counts[ $key ] ) ) {
				return null;
			}
			++$counts[ $key ];
		}
		foreach ( $document['widgets'] as $widget ) {
			$address = self::info( $widget );
			$row     = $address['grid'] ?? null;
			$column  = $address['cell'] ?? null;
			if ( ! self::reference( $row, $historical ) || ! self::reference( $column, false ) ||
				! isset( $counts[ $row ] ) || (int) $column >= $counts[ $row ] ||
				self::widgetClass( $address['class'] ?? '' ) === '' ) {
				return null;
			}
		}
		return $document;
	}

	/**
	 * Preserve an existing keyed collection on edits. A newly submitted list
	 * with gaps might be only part of the document, so never infer its order.
	 */
	public static function forWrite( $document, $previous = null ) {
		$valid = self::validate( $document );
		if ( $valid || ! $previous ) {
			return $valid;
		}
		$stored = self::validate( self::decode( $previous ), true );
		$valid  = self::validate( $document, true );
		if ( ! $stored || ! $valid ) {
			return null;
		}
		foreach ( array( 'grids', 'grid_cells', 'widgets' ) as $key ) {
			$indexes = array_keys( $valid[ $key ] );
			if ( $indexes !== array_keys( $indexes ) && $indexes !== array_keys( $stored[ $key ] ) ) {
				return null;
			}
		}
		return $valid;
	}

	/** Resolve positions in three linear passes, preserving the flat widget index. */
	public static function tree( array $data ): array {
		$rows = array();
		foreach ( $data['grids'] as $id => $row ) {
			$row         += array(
				'label'           => '',
				'ratio'           => '',
				'ratio_direction' => '',
				'color_label'     => '',
			);
			$row['style'] = is_array( $row['style'] ?? null ) ? $row['style'] : array();
			$row['cells'] = array();
			$rows[ $id ]  = $row;
		}
		foreach ( $data['grid_cells'] as $cell ) {
			$cell['widgets']                  = array();
			$cell['style']                    = is_array( $cell['style'] ?? null ) ? $cell['style'] : array();
			$weight                           = $cell['weight'] ?? 1;
			$cell['weight']                   = is_numeric( $weight ) && is_finite( (float) $weight ) && $weight > 0 ? (float) $weight : 1;
			$rows[ $cell['grid'] ]['cells'][] = $cell;
		}
		foreach ( $data['widgets'] as $index => $widget ) {
			$position                 = self::info( $widget );
			$position['widget_index'] = $index;
			$position['class']        = self::widgetClass( $position['class'] );
			$widget['panels_info']    = $position;
			$rows[ $position['grid'] ]['cells'][ $position['cell'] ]['widgets'][] = $widget;
		}
		return $rows;
	}

	/** Read through the same access path for classic posts, nested widgets, and prebuilt layouts. */
	public static function get( $id, $value = false ) {
		if ( $value === false ) {
			if ( is_numeric( $id ) && (int) $id > 0 ) {
				$value = Sources::classic( (int) $id );
			} elseif ( $id === 'home' ) {
				$value = siteorigin_panels_get_home_page_data();
			} elseif ( is_string( $id ) ) {
				$key     = preg_replace( '/^prebuilt:/', '', $id );
				$catalog = Library::catalog( $key );
				$value   = $catalog[ $key ] ?? null;
			}
		}
		$value = self::decode( $value );
		if ( $value === null ) {
			return null;
		}
		return self::validate( apply_filters( 'siteorigin_panels_data', $value, $id ), true );
	}
}
