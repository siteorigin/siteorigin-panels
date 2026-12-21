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

	/** Oversized IDs from other platforms must never select PHP_INT_MAX.
	 * Check digits and native range before casting, including on 32-bit PHP. */
	public static function positiveInt( $value, bool $padded = false ): int {
		if ( is_int( $value ) ) {
			return max( 0, $value );
		}
		if ( ! is_string( $value ) ) {
			return 0;
		}
		$digits = $padded ? ltrim( $value, '0' ) : $value;
		$limit  = (string) PHP_INT_MAX;
		$size   = strlen( $digits );
		if ( $size > strlen( $limit ) || ( $size === strlen( $limit ) && strcmp( $digits, $limit ) > 0 ) ) {
			return 0;
		}
		return preg_match( '/^[1-9][0-9]*\z/', $digits ) ? (int) $digits : 0;
	}

	public static function identifier( $value ): string {
		if ( is_int( $value ) ) {
			return (string) $value;
		}
		if ( ! is_string( $value ) ) {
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

	/** The shape of a saved layout must be readable before widgets_init. */
	public static function isBuilderWidget( $name ): bool {
		if ( ! is_string( $name ) || $name === '' ) {
			return false;
		}
		if ( $name[0] === '\\' || $name[0] === '&' ) {
			$name = self::widgetClass( $name );
		}
		return strcasecmp( $name, 'SiteOrigin_Panels_Widgets_Layout' ) === 0;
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

	/** Compare numeric strings before indexing. A corrupt column can exceed PHP_INT_MAX. */
	public static function placed( array $widget, array $counts, bool $historical ): bool {
		$info   = self::info( $widget );
		$row    = $info['grid'] ?? null;
		$column = $info['cell'] ?? null;
		return self::reference( $row, $historical ) && self::reference( $column, false ) &&
			isset( $counts[ $row ] ) && $column < $counts[ $row ] && self::widgetClass( $info['class'] ?? '' ) !== '';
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
			if ( ! self::placed( $widget, $counts, $historical ) ) {
				return null;
			}
		}
		return $document;
	}

	/**
	 * A readable parent can contain an unreadable Layout Builder. Check the
	 * entire source before offering to replace HTML, without normalizing any
	 * inner strings, sparse keys or extension data in the returned document.
	 */
	public static function complete( $document, int $depth = 0 ) {
		if ( $depth > self::MAX_DEPTH ) {
			return null;
		}
		$layout = self::validate( $document, true );
		if ( ! $layout ) {
			return null;
		}
		foreach ( $layout['widgets'] as $widget ) {
			if ( ! self::isBuilderWidget( self::info( $widget )['class'] ) ) {
				continue;
			}
			$child = self::nested( $widget['panels_data'] ?? null );
			if ( ! self::complete( $child, $depth + 1 ) ) {
				return null;
			}
		}
		return $layout;
	}

	/**
	 * Some PHP providers use json_decode without the associative flag or
	 * cast only the root. Leave ordinary arrays and opaque widget fields
	 * alone. Convert a JSON object tree before position and style filters.
	 */
	public static function displaySource( $source ) {
		if ( is_object( $source ) ) {
			return LayoutValues::arrays( $source );
		}
		if ( ! is_array( $source ) ) {
			return self::decode( $source );
		}
		foreach ( array( 'grids', 'grid_cells', 'widgets' ) as $key ) {
			$list = $source[ $key ] ?? null;
			if ( is_object( $list ) ) {
				return LayoutValues::arrays( $source );
			}
			if ( ! is_array( $list ) ) {
				continue;
			}
			foreach ( $list as $entry ) {
				if ( is_array( $entry ) && $key === 'widgets' ) {
					$entry = $entry['panels_info'] ?? $entry['info'] ?? null;
				}
				if ( is_object( $entry ) || ( is_array( $entry ) && is_object( $entry['style'] ?? null ) ) ) {
					return LayoutValues::arrays( $source );
				}
			}
		}
		return $source;
	}

	/**
	 * Read-only projection for a legacy document with broken references.
	 * Never use this projection for a save, export, migration or public copy.
	 * A damaged cell must not move a widget across a visibility boundary.
	 */
	public static function forDisplay( $source ) {
		$doc   = self::displaySource( $source );
		$valid = self::validate( $doc, true );
		if ( $valid || ! is_array( $doc['grids'] ?? null ) || ! $doc['grids'] ||
			! is_array( $doc['grid_cells'] ?? null ) || ! is_array( $doc['widgets'] ?? null ) ||
			Audience::contains( $doc ) ) {
			return $valid;
		}

		// Older renderers appended rows in storage order, even when their
		// array keys were sparse. Use ordinals only if the whole map agrees.
		$rows = $doc['grids'];
		if ( $rows !== array_values( $rows ) ) {
			$ordinal          = $doc;
			$ordinal['grids'] = array_values( $rows );
			if ( self::validate( $ordinal, true ) ) {
				return $ordinal;
			}
		}
		foreach ( $rows as $key => $row ) {
			if ( ! self::reference( $key, true ) || ! is_array( $row ) ) {
				return null;
			}
		}
		$counts    = array_fill_keys( array_keys( $rows ), 0 );
		$cells     = array();
		$names     = array();
		$positions = self::cellPositions( $rows, $doc['grid_cells'] );
		foreach ( $doc['grid_cells'] as $key => $cell ) {
			if ( ! is_array( $cell ) ) {
				continue;
			}
			$grid = $cell['grid'] ?? null;
			if ( ! self::reference( $grid, true ) || ! isset( $counts[ $grid ] ) ) {
				if ( ! isset( $positions[ $key ] ) ) {
					continue;
				}
				if ( is_string( $grid ) && self::reference( $grid, true ) && ! is_numeric( $grid ) ) {
					$names[ $grid ][] = $positions[ $key ];
				}
				$grid         = $positions[ $key ];
				$cell['grid'] = $grid;
			}
			++$counts[ $grid ];
			$cells[] = $cell;
		}
		// Some exports lost only the keys of the row map. A name that
		// covers one complete row still identifies its widgets exactly.
		$aliases = array();
		foreach ( $names as $name => $matches ) {
			$target = $matches[0];
			if ( count( $matches ) === $counts[ $target ] && count( array_unique( $matches, SORT_STRING ) ) === 1 ) {
				$aliases[ $name ] = $target;
			}
		}
		$widgets = array();
		foreach ( $doc['widgets'] as $key => $item ) {
			if ( ! is_array( $item ) || ! self::reference( $key, true ) ) {
				continue;
			}
			$name = self::info( $item )['grid'] ?? null;
			if ( is_string( $name ) && isset( $aliases[ $name ] ) ) {
				$field                  = isset( $item['panels_info'] ) ? 'panels_info' : 'info';
				$item[ $field ]['grid'] = $aliases[ $name ];
			}
			if ( self::placed( $item, $counts, true ) ) {
				$widgets[ $key ] = $item;
			}
		}
		if ( ! $widgets ) {
			return null;
		}
		$doc['grid_cells'] = $cells;
		$doc['widgets']    = $widgets;
		return self::validate( $doc, true );
	}

	/** Recover a missing grid reference only if every row size and cell index agrees. */
	public static function cellPositions( array $rows, array $cells ): array {
		$keys      = array_keys( $cells );
		$positions = array();
		foreach ( $rows as $id => $row ) {
			$size = $row['cells'] ?? null;
			if ( ! self::reference( $size, false ) || $size > count( $cells ) - count( $positions ) ) {
				return array();
			}
			for ( $i = 0; $i < $size; ++$i ) {
				$key  = $keys[ count( $positions ) ];
				$cell = $cells[ $key ];
				if ( ! is_array( $cell ) || ! in_array( $cell['index'] ?? null, array( $i, (string) $i ), true ) ) {
					return array();
				}
				$grid = $cell['grid'] ?? null;
				if ( self::reference( $grid, true ) && isset( $rows[ $grid ] ) && (string) $grid !== (string) $id ) {
					return array();
				}
				$positions[ $key ] = $id;
			}
		}
		return count( $positions ) === count( $cells ) ? $positions : array();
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
			if ( $indexes === array_keys( $stored[ $key ] ) ) {
				continue;
			}
			if ( count( $stored[ $key ] ) === count( $indexes ) && ! array_diff_key( $stored[ $key ], $valid[ $key ] ) ) {
				// JavaScript enumerates integer keys before names, including on a
				// label-only edit. Preserve the saved order of the complete map.
				$valid[ $key ] = array_replace( $stored[ $key ], $valid[ $key ] );
			} elseif ( $indexes !== array_keys( $indexes ) ) {
				return null;
			}
		}
		return $valid;
	}

	/**
	 * Page Builder 2 visited rows by position but appended cells and widgets
	 * in storage order. Only a complete set of numbered rows is positional.
	 * Keep labels, styles and restrictions on the row with that number.
	 */
	public static function displayRows( array $rows ): array {
		if ( function_exists( 'array_is_list' ) && array_is_list( $rows ) ) {
			return $rows;
		}
		$size    = count( $rows );
		$next    = 0;
		$ordered = true;
		foreach ( $rows as $key => $row ) {
			if ( ! is_int( $key ) || $key < 0 || $key >= $size ) {
				return $rows;
			}
			$ordered = $ordered && $key === $next;
			++$next;
		}
		if ( ! $ordered ) {
			ksort( $rows, SORT_NUMERIC );
		}
		return $rows;
	}

	/** Supply order separately because numeric keys move during JSON.parse. */
	public static function order( $input, int $depth = 0 ): array {
		$doc = self::decode( $input );
		if ( ! $doc || $depth > self::MAX_DEPTH ) {
			return array();
		}
		$order = array();
		foreach ( array( 'grids', 'grid_cells', 'widgets' ) as $key ) {
			$keys = array_keys( (array) ( $doc[ $key ] ?? array() ) );
			if ( $keys !== array_keys( $keys ) ) {
				if ( $key === 'grids' ) {
					$keys = array_keys( self::displayRows( (array) $doc[ $key ] ) );
				}
				$order[ $key ] = array_map( 'strval', $keys );
			}
		}
		$nested = array();
		foreach ( (array) ( $doc['widgets'] ?? array() ) as $key => $item ) {
			if ( is_array( $item ) && isset( $item['panels_data'] ) && self::isBuilderWidget( self::info( $item )['class'] ?? '' ) ) {
				$child = self::order( $item['panels_data'], $depth + 1 );
				if ( $child ) {
					$nested[ $key ] = $child;
				}
			}
		}
		if ( $nested ) {
			$order['nested'] = (object) $nested;
		}
		return $order;
	}

	/** Resolve positions in three linear passes, preserving the flat widget index. */
	public static function tree( array $data ): array {
		$rows = array();
		foreach ( self::displayRows( $data['grids'] ) as $id => $row ) {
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
		$value = self::displaySource( $value );
		if ( $value === null ) {
			return null;
		}
		return self::forDisplay( apply_filters( 'siteorigin_panels_data', $value, $id ) );
	}
}
