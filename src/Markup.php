<?php
namespace SiteOrigin\Panels;

/**
 * Signals when a layout save drops elements or attributes. No field values
 * are included in notifications, including when identity is ambiguous.
 */
final class Markup {
	const ACTION            = 'siteorigin_panels_layout_block_markup_removed';
	const RAW_TEXT_ELEMENTS = array( 'title', 'textarea', 'script', 'style', 'iframe', 'xmp', 'noembed', 'noframes' );
	// Public match groups for extensions using the earlier markup inventory API.
	const TAG_PATTERN       = '~\G<([a-z][^\s/>]*)((?:"[^"]*"|\'[^\']*\'|[^\'">]++)*)>~i';
	const ATTRIBUTE_PATTERN = '~([^<>\s/"\'=\x60]+)(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+))?~';

	public static function inventory( $value, $counts = array() ) {
		foreach ( self::fragments( $value ) as $html ) {
			foreach ( self::tokens( $html ) as $token ) {
				$counts[ $token ] = ( $counts[ $token ] ?? 0 ) + 1;
			}
		}
		return $counts;
	}

	private static function fragments( $data, int $depth = 0 ): \Generator {
		if ( $depth > 96 ) {
			return;
		}
		if ( is_object( $data ) ) {
			$data = (array) $data;
		}
		if ( is_string( $data ) && strpos( $data, '<' ) !== false ) {
			yield $data;
		} elseif ( is_array( $data ) ) {
			foreach ( $data as $key => $child ) {
				$metadata = $key === 'panels_info' || ( $depth === 0 && $key === 'info' && ! isset( $data['panels_info'] ) && is_array( $child ) );
				if ( ! $metadata ) {
					yield from self::fragments( $child, $depth + 1 );
				}
			}
		}
	}

	/** Only count opening tags and attribute names. Closing tags and values can change harmlessly. */
	private static function tokens( string $html ): \Generator {
		if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			yield from self::legacyTokens( $html );
			return;
		}
		$parser = new \WP_HTML_Tag_Processor( $html );
		while ( $parser->next_tag() ) {
			$element = strtolower( $parser->get_tag() );
			yield 't:' . $element;
			foreach ( (array) $parser->get_attribute_names_with_prefix( '' ) as $attribute ) {
				yield 'a:' . $element . '@' . strtolower( $attribute );
			}
		}
	}

	/** Sequential tokenizer for WordPress versions before the HTML API. */
	private static function legacyTokens( string $html ): \Generator {
		$cursor = 0;
		$length = strlen( $html );
		while ( $cursor < $length ) {
			$start = strpos( $html, '<', $cursor );
			if ( $start === false ) {
				break;
			}
			$cursor = $start + 1;
			if ( substr( $html, $start, 4 ) === '<!--' ) {
				$end    = strpos( $html, '-->', $cursor + 3 );
				$cursor = $end === false ? $length : $end + 3;
				continue;
			}
			if ( ! preg_match( '/\G[a-z][a-z0-9:-]*/i', $html, $name, 0, $cursor ) ) {
				continue;
			}
			$tag        = strtolower( $name[0] );
			$cursor    += strlen( $tag );
			$attributes = array();
			while ( $cursor < $length && $html[ $cursor ] !== '>' ) {
				$cursor += strspn( $html, " \r\n\t\f/", $cursor );
				if ( $cursor >= $length || $html[ $cursor ] === '>' ) {
					break;
				}
				$size = strcspn( $html, " \r\n\t\f/=>", $cursor );
				if ( $size ) {
					$attribute                = strtolower( substr( $html, $cursor, $size ) );
					$attributes[ $attribute ] = true;
					$cursor                  += $size;
				}
				$cursor += strspn( $html, " \r\n\t\f", $cursor );
				if ( ( $html[ $cursor ] ?? null ) !== '=' ) {
					continue;
				}
				++$cursor;
				$cursor += strspn( $html, " \r\n\t\f", $cursor );
				$quote   = $html[ $cursor ] ?? '';
				if ( $quote === '"' || $quote === "'" ) {
					$end    = strpos( $html, $quote, $cursor + 1 );
					$cursor = $end === false ? $length : $end + 1;
				} else {
					$cursor += strcspn( $html, " \r\n\t\f>", $cursor );
				}
			}
			if ( $cursor >= $length ) {
				return;
			}
			++$cursor;
			yield 't:' . $tag;
			foreach ( array_keys( $attributes ) as $attribute ) {
				yield 'a:' . $tag . '@' . $attribute;
			}
			if ( in_array( $tag, self::RAW_TEXT_ELEMENTS, true ) ) {
				if ( ! preg_match( '~</' . $tag . '(?=[\s/>])[^>]*>~i', $html, $close, PREG_OFFSET_CAPTURE, $cursor ) ) {
					return;
				}
				$cursor = $close[0][1] + strlen( $close[0][0] );
			}
		}
	}

	public static function losses( $before, $after ) {
		$missing = array();
		foreach ( $before as $key => $amount ) {
			$delta = $amount - ( $after[ $key ] ?? 0 );
			if ( $delta > 0 ) {
				$missing[ $key ] = $delta;
			}
		}
		return $missing;
	}

	private static function inspect( array $blocks ): array {
		$entries = array();
		$unique  = array();
		$all     = array();
		foreach ( $blocks as $position => $widgets ) {
			foreach ( (array) $widgets as $offset => $widget ) {
				if ( ! is_array( $widget ) && ! is_object( $widget ) ) {
					continue;
				}
				$widget     = (array) $widget;
				$meta       = (array) ( $widget['panels_info'] ?? $widget['info'] ?? array() );
				$id         = $meta['widget_id'] ?? null;
				$counts     = array();
				$signatures = array();
				foreach ( self::fragments( $widget ) as $fragment ) {
					$parts = array_count_values( iterator_to_array( self::tokens( $fragment ), false ) );
					if ( ! $parts ) {
						continue;
					}
					$fingerprint = hash( 'sha256', $fragment );
					foreach ( $parts as $key => $qty ) {
						$all[ $key ]          = ( $all[ $key ] ?? 0 ) + $qty;
						$counts[ $key ]       = ( $counts[ $key ] ?? 0 ) + $qty;
						$signatures[ $key ][] = $fingerprint;
					}
				}
				foreach ( $signatures as $token => $values ) {
					sort( $values, SORT_STRING );
					$signatures[ $token ] = $values;
				}
				if ( is_string( $id ) && $id !== '' ) {
					$unique[ $id ] = array_key_exists( $id, $unique ) ? null : count( $entries );
				} else {
					$id = null;
				}
				$entries[] = compact( 'position', 'offset', 'id', 'meta', 'counts', 'signatures' );
			}
		}
		return compact( 'entries', 'unique', 'all' );
	}

	private static function finding( $item, $source, array $ordinals, $index ): array {
		$offset   = $item['offset'] ?? null;
		$position = $item['position'] ?? null;
		if ( $position !== null && array_key_exists( $position, $ordinals ) ) {
			$position = $ordinals[ $position ];
		}
		$class = $item['meta']['class'] ?? '';
		$class = is_string( $class ) ? substr( preg_replace( '/[^\w\\\\]/', '', $class ), 0, 128 ) : '';
		$id    = substr( preg_replace( '/[^a-zA-Z0-9_-]/', '', $item['id'] ?? '' ), 0, 64 );
		return array(
			'block'       => $position,
			'block_index' => $index,
			'widget'      => is_int( $offset ) || ( is_string( $offset ) && preg_match( '/^[a-zA-Z0-9_-]{1,64}\z/', $offset ) ) ? $offset : null,
			'widget_id'   => $id === '' ? null : $id,
			'class'       => $class === '' ? null : $class,
			'source'      => $source,
		);
	}

	/**
	 * Count across the document first. A moved tag is still present. Only
	 * name a unique widget if there is no other possible recipient of the tag.
	 */
	public static function attribute( $before_blocks, $after_blocks, $source, $block_ordinals = array(), $block_index = null ) {
		if ( $before_blocks === $after_blocks ) {
			return array();
		}
		$before  = self::inspect( $before_blocks );
		$after   = self::inspect( $after_blocks );
		$pending = self::losses( $before['all'], $after['all'] );
		if ( ! $pending ) {
			return array();
		}
		$candidates = array();
		$receivers  = array();
		foreach ( $after['entries'] as $n => $row ) {
			$id    = $row['id'];
			$known = $id !== null && isset( $before['unique'][ $id ], $after['unique'][ $id ] );
			$old   = $known ? $before['entries'][ $before['unique'][ $id ] ] : array();
			foreach ( $row['signatures'] as $key => $signatures ) {
				if ( isset( $pending[ $key ] ) && $signatures !== ( $old['signatures'][ $key ] ?? null ) ) {
					$receivers[ $key ][ $n ] = true;
				}
			}
			if ( $known ) {
				$candidates[ $n ] = self::losses( $old['counts'], $row['counts'] );
			}
		}
		$result = array();
		foreach ( $candidates as $n => $losses ) {
			$found = false;
			foreach ( $losses as $key => $qty ) {
				$possible = $receivers[ $key ] ?? array();
				if ( empty( $pending[ $key ] ) || count( $possible ) > ( isset( $possible[ $n ] ) ? 1 : 0 ) ) {
					continue;
				}
				$found           = true;
				$pending[ $key ] = max( 0, $pending[ $key ] - $qty );
			}
			if ( $found ) {
				$result[] = self::finding( $after['entries'][ $n ], $source, $block_ordinals, $block_index );
			}
		}
		if ( array_filter( $pending ) ) {
			$result[] = self::finding( null, $source, $block_ordinals, $block_index );
		}
		return $result;
	}

	public static function fire( $post_id, $context, $widgets ) {
		if ( ! $widgets ) {
			return;
		}
		global $wp_current_filter, $wp_filter;
		$previous = (array) $wp_current_filter;
		try {
			do_action(
				self::ACTION,
				array(
					'post_id' => (int) $post_id,
					'context' => $context,
					'widgets' => array_values( $widgets ),
				)
			);
		} catch ( \Throwable $failure ) {
			// Core unwinds actions after normal completion. If an observer
			// interrupts a nested action, restore the interrupted dispatchers.
			$interrupted       = array_slice( (array) $wp_current_filter, count( $previous ) );
			$wp_current_filter = $previous;
			foreach ( array_unique( array_merge( $interrupted, array( 'all' ) ) ) as $name ) {
				if ( ! ( ( $wp_filter[ $name ] ?? null ) instanceof \WP_Hook ) || in_array( $name, $previous, true ) ) {
					continue;
				}
				$replacement = new \WP_Hook();
				foreach ( $wp_filter[ $name ]->callbacks as $priority => $callbacks ) {
					foreach ( $callbacks as $callback ) {
						$replacement->add_filter( $name, $callback['function'], $priority, $callback['accepted_args'] );
					}
				}
				$wp_filter[ $name ] = $replacement;
			}
			throw $failure;
		}
	}
}
