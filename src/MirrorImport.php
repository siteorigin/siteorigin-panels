<?php
namespace SiteOrigin\Panels;

/**
 * Recover a layout only when the entire fragment is a recognized builder
 * mirror. Read literal metadata. No shortcodes, provider code or assets run.
 */
final class MirrorImport {
	private $warnings = array();

	public static function read( string $html ): array {
		$reader = new self();
		$layout = null;
		if ( class_exists( 'DOMDocument' ) && ! Sources::hasBlocks( $html ) &&
			( strpos( $html, 'panel-layout' ) !== false || strpos( $html, 'so-content' ) !== false ) ) {
			try {
				$layout = $reader->parse( $html );
			} catch ( \InvalidArgumentException $error ) {
				$reader->warnings[] = $error->getMessage();
			}
		}
		return array(
			'panelsData' => $layout,
			'warnings'   => array_values( array_unique( $reader->warnings ) ),
		);
	}

	private function reject() {
		throw new \InvalidArgumentException( __( 'Some content lies outside the recognized layout or has lost its original settings. Keep this page as HTML.', 'siteorigin-panels' ) );
	}

	private function parse( string $html ): array {
		if ( preg_match( '/<!(?:DOCTYPE|ENTITY)|<\\/?(?:body|head|html)\\b/i', $html ) ) {
			$this->reject();
		}
		$tree  = new \DOMDocument( '1.0', 'UTF-8' );
		$input = '<html><head><meta http-equiv="Content-Type" content="text/html; charset=UTF-8"></head><body>' . $html . '</body></html>';
		if ( ! $tree->loadHTML( $input, LIBXML_NONET | LIBXML_COMPACT | LIBXML_NOERROR | LIBXML_NOWARNING ) ) {
			$this->reject();
		}
		$body = $tree->getElementsByTagName( 'body' )->item( 0 );
		$root = $this->children( $body );
		if ( count( $root ) === 2 && $root[1]->tagName === 'style' && self::has( $root[1], 'panels-style' ) ) {
			array_pop( $root );
		}
		if ( count( $root ) !== 1 ) {
			$this->reject();
		}
		return Widgets::clean( $this->layout( $root[0], 0 ) );
	}

	private static function has( $node, string $name ): bool {
		return $node instanceof \DOMElement && in_array( $name, preg_split( '/\s+/', $node->getAttribute( 'class' ) ), true );
	}

	/** Inspect direct children so that nested layouts cannot leak into outer rows. */
	private function children( $node, string $wrapper = '' ): array {
		if ( ! $node instanceof \DOMElement ) {
			$this->reject();
		}
		$items = array();
		foreach ( $node->childNodes as $child ) {
			if ( $child instanceof \DOMElement ) {
				$items[] = $child;
			} elseif ( ! ( $child instanceof \DOMText ) || trim( $child->nodeValue ) !== '' ) {
				$this->reject();
			}
		}
		if ( count( $items ) === 1 && $wrapper !== '' && self::has( $items[0], $wrapper ) ) {
			return $this->children( $items[0] );
		}
		return $items;
	}

	private function annotations( $node, array $names, bool $portable ): array {
		$attributes = array();
		$style      = $node->getAttribute( 'data-style' );
		if ( $style !== '' ) {
			$fields = Layout::decode( $style );
			if ( ! is_array( $fields ) ) {
				$this->reject();
			}
			$attributes['style'] = $fields;
		}
		// A live layout also has generated IDs on wrappers. Only the static
		// format uses the wrapper ID for an author's named section.
		if ( $portable && ! isset( $attributes['style']['id'] ) ) {
			$anchor = Layout::identifier( $node->getAttribute( 'id' ) );
			if ( '' !== $anchor ) {
				$attributes['style']['id'] = $anchor;
			}
		}
		foreach ( $names as $name ) {
			$value = $node->getAttribute( 'data-' . str_replace( '_', '-', $name ) );
			if ( $value === '' ) {
				continue;
			}
			if ( $name === 'ratio' || $name === 'weight' ) {
				if ( ! is_numeric( $value ) || ! is_finite( (float) $value ) || $value <= 0 ) {
					$this->reject();
				}
				$value = (float) $value;
			} elseif ( $name === 'color_label' && is_numeric( $value ) ) {
				$value = (int) $value;
			}
			$attributes[ $name ] = $value;
		}
		return $attributes;
	}

	private function layout( $node, int $depth ): array {
		$portable = self::has( $node, 'so-content' );
		if ( $depth > Layout::MAX_DEPTH || ( ! $portable && ! self::has( $node, 'panel-layout' ) ) ) {
			$this->reject();
		}
		if ( $portable ) {
			$this->warnings[] = __( 'This static copy retains visible HTML. Review the widget types and any dynamic content before publishing.', 'siteorigin-panels' );
		}
		$doc       = Layout::emptyLayout();
		$positions = array();
		foreach ( $this->children( $node ) as $grid => $row ) {
			if ( ! self::has( $row, $portable ? 'so-content-row' : 'panel-grid' ) ) {
				$this->reject();
			}
			$columns = $this->children( $row, 'panel-row-style' );
			if ( ! $columns ) {
				$this->reject();
			}
			$doc['grids'][] = array( 'cells' => count( $columns ) ) + $this->annotations( $row, array( 'label', 'color_label', 'ratio', 'ratio_direction' ), $portable );
			foreach ( $columns as $cell => $column ) {
				if ( ! self::has( $column, $portable ? 'so-content-column' : 'panel-grid-cell' ) ) {
					$this->reject();
				}
				$props = $this->annotations( $column, array( 'weight' ), $portable );
				if ( $portable && ! isset( $props['weight'] ) && preg_match( '/(?:^|;)\s*flex:\s*([0-9.]+)\s/i', $column->getAttribute( 'style' ), $matches ) && is_numeric( $matches[1] ) && $matches[1] > 0 ) {
					$props['weight'] = (float) $matches[1];
				}
				$doc['grid_cells'][] = $props + array(
					'grid'   => $grid,
					'weight' => 1 / count( $columns ),
				);
				foreach ( $this->children( $column, 'panel-cell-style' ) as $place => $item ) {
					if ( ! self::has( $item, $portable ? 'so-content-item' : 'so-panel' ) ) {
						$this->reject();
					}
					$info                    = $this->annotations( $item, array( 'label' ), $portable );
					$positions[]             = $item->getAttribute( 'data-index' );
					list( $class, $options ) = $this->widget( $item, $depth, $portable );
					unset( $options['panels_info'], $options['so_sidebar_emulator_id'], $options['option_name'] );
					$options['panels_info'] = $info + array(
						'class' => $class,
						'grid'  => $grid,
						'cell'  => $cell,
						'id'    => $place,
					);
					$doc['widgets'][]       = $options;
				}
			}
		}
		// Only trust an intact, complete permutation of the old flat indices.
		if ( ! $doc['grids'] || ! Layout::validate( $doc ) ) {
			$this->reject();
		}
		if ( $positions && count( array_filter( $positions, 'ctype_digit' ) ) === count( $positions ) ) {
			$sorted = array_map( 'intval', $positions );
			sort( $sorted );
			if ( $sorted === array_keys( $positions ) ) {
				$indexed = array_combine( $positions, $doc['widgets'] );
				ksort( $indexed, SORT_NUMERIC );
				$doc['widgets'] = array_values( $indexed );
			}
		}
		return $doc;
	}

	private static function inner( $node ): string {
		$html = '';
		foreach ( $node->childNodes as $member ) {
			$html .= $node->ownerDocument->saveHTML( $member );
		}
		return trim( $html );
	}
	private function widget( $item, int $depth, bool $portable ): array {
		$body     = $item;
		$children = array();
		$words    = '';
		foreach ( $body->childNodes as $node ) {
			if ( $node instanceof \DOMElement ) {
				$children[] = $node;
			} else {
				$words .= trim( $node->textContent );
			}
		}
		if ( ! $portable && $words === '' && count( $children ) === 1 && self::has( $children[0], 'panel-widget-style' ) ) {
			if ( $depth >= Layout::MAX_DEPTH ) {
				$this->reject();
			}
			return $this->widget( $children[0], $depth + 1, false );
		}
		if ( ! $portable && strpos( $words, '[siteorigin_widget' ) !== false ) {
			if ( count( $children ) !== 1 || $children[0]->tagName !== 'input' ||
				$children[0]->getAttribute( 'type' ) !== 'hidden' ||
				! preg_match( '~^\[siteorigin_widget\s+class=(["\x27])([^"\x27]+)\1\s*\]\[/siteorigin_widget\]$~', $words, $parts ) ) {
				$this->reject();
			}
			$class   = Layout::widgetClass( $parts[2] );
			$value   = $children[0]->getAttribute( 'value' );
			$payload = WidgetShortcode::payload( $value, $class );
			if ( ! $class || ! is_array( $payload['instance'] ?? null ) ) {
				$this->reject();
			}
			if ( ! isset( $payload['args'] ) ) {
				$this->warnings[] = __( 'The saved widget wrapper was incomplete. Its settings were recovered separately. Check links, quotes and formatting.', 'siteorigin-panels' );
			}
			return array( $class, $payload['instance'] );
		}
		if ( ! $portable && $words === '' && count( $children ) === 1 && self::has( $children[0], 'panel-layout' ) ) {
			return array( 'SiteOrigin_Panels_Widgets_Layout', array( 'panels_data' => $this->layout( $children[0], $depth + 1 ) ) );
		}
		if ( ! $portable && $words === '' && $children ) {
			$title = '';
			if ( self::has( $children[0], 'widget-title' ) ) {
				$title = array_shift( $children )->textContent;
			}
			if ( count( $children ) === 1 && self::has( $children[0], 'textwidget' ) ) {
				$text = self::inner( $children[0] );
				if ( self::has( $children[0], 'siteorigin-widget-tinymce' ) ) {
					return array(
						'SiteOrigin_Widget_Editor_Widget',
						array(
							'title' => $title,
							'text'  => $text,
							'autop' => false,
						),
					);
				}
				return array(
					'WP_Widget_Text',
					array(
						'title'  => $title,
						'text'   => $text,
						'filter' => false,
					),
				);
			}
		}
		$html = self::inner( $body );
		if ( strpos( $html, '[siteorigin_widget' ) !== false || $html === '' ) {
			$this->reject();
		}
		if ( ! $portable ) {
			$this->warnings[] = __( 'Some widgets only retain rendered HTML. Check those items before publishing.', 'siteorigin-panels' );
		}
		return array(
			'WP_Widget_Custom_HTML',
			array(
				'content' => $html,
				'title'   => '',
			),
		);
	}
}
