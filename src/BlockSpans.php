<?php
namespace SiteOrigin\Panels;

/**
 * WordPress normalizes delimiters and re-encodes JSON during serialize_blocks().
 * Rewrite only complete Layout block byte ranges, including inside a Group.
 * Siblings can contain other plugins' deliberately formatted source.
 */
final class BlockSpans {
	private static function plan( array $before, array $after, array &$queue ) {
		foreach ( $before as $index => $block ) {
			$next = $after[ $index ] ?? null;
			if ( $block['blockName'] === Editor::BLOCK ) {
				if ( ! $next || $next['blockName'] !== Editor::BLOCK ) {
					throw new \InvalidArgumentException( __( 'The structure of the page changed during the save.', 'siteorigin-panels' ) );
				}
				$queue[] = $next === $block ? null : $next;
			} elseif ( ! empty( $block['innerBlocks'] ) ) {
				self::plan( $block['innerBlocks'], $next['innerBlocks'] ?? array(), $queue );
			}
		}
	}

	/** Yields kind, offset, size and block name. A null filter includes native blocks. */
	public static function delimiters( string $body, $only = Editor::BLOCK ): \Generator {
		if ( class_exists( 'WP_Block_Processor' ) ) {
			$scanner = new \WP_Block_Processor( $body );
			// In WordPress 6.9 the name-filtered scan can include inner HTML.
			// Scan real delimiters first so one saved copy occupies one slot.
			while ( $scanner->next_delimiter() ) {
				$name = $scanner->get_block_type();
				if ( ! $name || ( null !== $only && $name !== $only ) ) {
					continue;
				}
				$range = $scanner->get_span();
				yield array( $scanner->get_delimiter_type(), $range->start, $range->length, $name );
			}
			return;
		}
		// Older core versions expose the byte ranges through the block parser.
		$parser           = new \WP_Block_Parser();
		$parser->document = $body;
		$parser->offset   = 0;
		while ( $parser->offset < strlen( $body ) ) {
			list( $type, $name, , $offset, $length ) = $parser->next_token();
			if ( $type === 'no-more-tokens' || $length <= 0 ) {
				break;
			}
			$parser->offset = $offset + $length;
			if ( null === $only || $name === $only ) {
				yield array( str_replace( array( 'block-', '-block' ), '', $type ), $offset, $length, $name );
			}
		}
	}

	public static function rewrite( string $body, array $before, array $after ): string {
		if ( $before === $after ) {
			return $body;
		}
		$queue = array();
		self::plan( $before, $after, $queue );
		return self::replace( $body, $queue );
	}

	/** Drop only the known portable HTML. Retain the original JSON bytes, including {}. */
	public static function collapse( string $body, array $flags ): string {
		return self::replace( $body, $flags );
	}

	/**
	 * Core's parser returns associative arrays, so {} and {"0":...} otherwise
	 * become lists. Recover only container types from the submitted delimiter.
	 * All keys and values come from the validated result, including removals.
	 */
	private static function containers( $clean, $source, int $depth = 0, &$changed = null ) {
		if ( $depth > 256 || ( ! is_array( $source ) && ! ( $source instanceof \stdClass ) ) ) {
			return $clean;
		}
		// Before PHP 7.2, casting a JSON object to an array can create numeric
		// string keys that neither isset() nor array_key_exists() can read.
		$object = $clean instanceof \stdClass;
		$clean  = $object ? get_object_vars( $clean ) : $clean;
		$keys   = $source instanceof \stdClass ? get_object_vars( $source ) : $source;
		foreach ( $clean as $name => $value ) {
			if ( ( is_array( $value ) || $value instanceof \stdClass ) && isset( $keys[ $name ] ) ) {
				$clean[ $name ] = self::containers( $value, $keys[ $name ], $depth + 1, $changed );
			}
		}
		if ( $object ) {
			return LayoutValues::objectFrom( $clean );
		}
		if ( $depth && $source instanceof \stdClass && ( ! $clean || array_key_exists( 0, $keys ) ) &&
			array_keys( $clean ) === array_keys( $keys ) ) {
			$changed = true;
			return LayoutValues::objectFrom( $clean );
		}
		return $clean;
	}

	/** Keep surviving empty and numeric-keyed maps when importing a JSON document. */
	public static function restoreContainers( array $clean, $source ): array {
		return self::containers( $clean, $source );
	}

	/** Object form of Layout::decode for preserving JSON container types. */
	public static function layoutObject( $value ) {
		for ( $pass = 0; is_string( $value ) && $pass < 3; ++$pass ) {
			$value = json_decode( $value, false, 512, JSON_BIGINT_AS_STRING );
		}
		return $value instanceof \stdClass ? $value : null;
	}

	/** A single Classic document has no unique source in a multi-layout post. */
	public static function layoutSource( string $body ) {
		$ranges = self::attributes( $body );
		if ( count( $ranges ) !== 1 ) {
			return null;
		}
		$attrs = json_decode( $ranges[0][1], false, 512, JSON_BIGINT_AS_STRING );
		return self::layoutObject( $attrs->panelsData ?? null );
	}

	/** Match the parser's top-level keys to raw opening comments. Nested and
	 * incomplete Layout blocks occupy a position even when the library skips them. */
	public static function topLevelSources( string $body, array $blocks ): array {
		if ( ! self::hasMaps( $body ) ) {
			return array();
		}
		$ranges  = self::attributes( $body );
		$sources = array();
		$index   = 0;
		foreach ( $blocks as $key => $block ) {
			if ( ( $block['blockName'] ?? null ) === Editor::BLOCK ) {
				$json = $ranges[ $index++ ][1] ?? '';
				$data = $block['attrs']['panelsData'] ?? null;
				if ( is_array( $data ) && self::hasMaps( $json ) &&
					( json_decode( $json, true )['panelsData'] ?? null ) === $data ) {
					$sources[ $key ] = json_decode( $json, false, 512, JSON_BIGINT_AS_STRING )->panelsData ?? null;
				}
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$index += self::layoutCount( $block['innerBlocks'] );
			}
		}
		return $index === count( $ranges ) ? $sources : array();
	}

	private static function layoutCount( array $blocks ): int {
		$count = 0;
		foreach ( $blocks as $block ) {
			if ( ( $block['blockName'] ?? null ) === Editor::BLOCK ) {
				++$count;
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$count += self::layoutCount( $block['innerBlocks'] );
			}
		}
		return $count;
	}

	private static function hasMaps( string $opening ): bool {
		return (bool) preg_match( '/\{\s*(?:\}|"(?:0|\\\\u0030)"\s*:)/', $opening );
	}

	private static function encode( array $block, string $opening ): string {
		$first = strpos( $opening, '{' );
		$last  = strrpos( $opening, '}' );
		if ( $first !== false && $last > $first && ( self::hasMaps( $opening ) || preg_match( '/"panelsData"\s*:\s*"/', $opening ) ) ) {
			$json  = substr( $opening, $first, $last - $first + 1 );
			$input = json_decode( $json, false, 512, JSON_BIGINT_AS_STRING );
			if ( $input instanceof \stdClass ) {
				if ( is_array( $block['attrs']['panelsData'] ?? null ) && is_string( $input->panelsData ?? null ) ) {
					$input->panelsData = self::layoutObject( $input->panelsData );
				}
				$block['attrs'] = self::containers( $block['attrs'], $input );
			}
		}
		return ThemeGalleries::protect( serialize_block( $block ) );
	}

	/** The core hooked-block pass on REST reads can also coerce objects to lists. */
	public static function editResponse( $response, $post, $request ) {
		if ( ! is_array( $response->data ?? null ) || ! is_array( $response->data['content'] ?? null ) ) {
			return $response;
		}
		$body = $response->data['content']['raw'] ?? null;
		if ( ! is_string( $body ) || ! ( $post instanceof \WP_Post ) ) {
			return $response;
		}
		$direct = Sources::hasLayout( $body );
		$nested = $post->post_type === 'wp_block' && preg_match( '~<!--\s+wp:(?:core/)?block\s~', $body );
		if ( ! $direct && ! $nested ) {
			return $response;
		}
		// The Site Editor loads synced patterns in view context. Only attach
		// hints to raw content core has already given this pattern's editor.
		$context = $request['context'] ?? 'view';
		$pattern = $context === 'view' && $post->post_type === 'wp_block';
		if ( ( $context !== 'edit' && ! $pattern ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return $response;
		}
		if ( $post->post_type === 'wp_block' ) {
			// Only examine nested records for a user who can edit this source.
			// A missing decision keeps the reference, including over-budget trees.
			$bounded = strlen( $body ) <= IndexPatterns::MAX_BYTES;
			if ( ! $direct && ( ! $bounded || ! IndexPatterns::hasLayout( $body ) ) ) {
				return $response;
			}
			// A protected child can appear among public paragraphs. Search
			// analysis follows only this source's own rule, then visits the
			// children separately. Detach must respect both levels at once.
			$public                                      = $post->post_status === 'publish' && $post->post_password === '' && ! Audience::document( $post->ID );
			$response->data['siteoriginPatternPublic']   = $public;
			$response->data['siteoriginCanDetachLayout'] = $public && ( ! $nested || ( $bounded && ! IndexPatterns::conditional( $body ) ) );
			if ( ! $direct ) {
				// A nested reference owns its own map shapes and key order.
				return $response;
			}
		}
		$response->data['content']['raw'] = self::restoreMaps( $post->post_content, $body );
		// A post, a reusable pattern and its host may all have a first Layout.
		// Describe only the keys present in this editor response after filtering.
		$orders = Editor::layoutOrders( $response->data['content']['raw'] );
		if ( $orders ) {
			$response->data['siteoriginLayoutOrders'] = $orders;
		}
		return $response;
	}

	/** Restore only the JSON types of surviving Layout blocks on templates and parts. */
	public static function templateItem( $item, string $type ) {
		if ( ! is_array( $item ) || ! is_array( $item['content'] ?? null ) ) {
			return $item;
		}
		$body = $item['content']['raw'] ?? null;
		if ( ! is_string( $body ) || ! Sources::hasLayout( $body ) ) {
			return $item;
		}
		$source = TemplateSource::read( $item, $type );
		if ( $source !== '' && $source !== $body ) {
			// Only look up registered patterns when WordPress has supplied
			// more layouts than the original template contains directly.
			if ( function_exists( 'resolve_pattern_blocks' ) && ( strpos( $source, 'wp:pattern' ) !== false || strpos( $source, 'wp:core/pattern' ) !== false ) &&
				count( self::attributes( $source ) ) < count( self::attributes( $body ) ) ) {
				$source = ( new TemplateSource() )->expand( $source, strlen( $body ) );
			}
			$item['content']['raw'] = self::restoreMaps( $source, $body );
		}
		return $item;
	}

	/** Reconcile core block hooks and KSES reserialization without undoing either. */
	public static function restoreMaps( string $source, string $body ): string {
		if ( $body === $source || $source === '' || ! Sources::hasLayout( $body ) || ! self::hasMaps( $source ) ) {
			return $body;
		}
		$saved   = self::attributes( $source );
		$current = self::attributes( $body );
		if ( count( $saved ) !== count( $current ) ) {
			return $body;
		}
		$out    = '';
		$cursor = 0;
		foreach ( $current as $index => $range ) {
			list( $start, $json ) = $range;
			$old                  = $saved[ $index ][1];
			if ( $old === $json || ! self::hasMaps( $old ) ) {
				continue;
			}
			$prior = json_decode( $old, true, 512, JSON_BIGINT_AS_STRING );
			$now   = json_decode( $json, true, 512, JSON_BIGINT_AS_STRING );
			if ( ! isset( $prior['panelsData'] ) || $prior['panelsData'] !== ( $now['panelsData'] ?? null ) ) {
				continue;
			}
			if ( isset( $prior['builder_id'], $now['builder_id'] ) && $prior['builder_id'] !== $now['builder_id'] ) {
				continue;
			}
			// Keep new hook metadata, removals and translated values. Never replace
			// the response with the database content or touch a sibling's bytes.
			$before = json_decode( $old );
			$attrs  = json_decode( $json );
			if ( ! ( $before instanceof \stdClass ) || ! ( $attrs instanceof \stdClass ) ) {
				continue;
			}
			$changed = false;
			$fixed   = self::containers( $attrs, $before, 0, $changed );
			if ( ! $changed ) {
				continue;
			}
			$encoded = serialize_block_attributes( (array) $fixed );
			if ( json_decode( $encoded, true, 512, JSON_BIGINT_AS_STRING ) !== $now ) {
				continue;
			}
			$out   .= substr( $body, $cursor, $start - $cursor ) . $encoded;
			$cursor = $start + strlen( $json );
		}
		return $cursor ? $out . substr( $body, $cursor ) : $body;
	}

	/** Byte offset and literal attribute JSON for each Layout in parser order. */
	public static function attributes( string $body ): array {
		$ranges = array();
		foreach ( self::delimiters( $body ) as $entry ) {
			list( $kind, $at, $length ) = $entry;
			if ( $kind === 'closer' ) {
				continue;
			}
			$token    = substr( $body, $at, $length );
			$first    = strpos( $token, '{' );
			$end      = strrpos( $token, '}' );
			$ranges[] = $first !== false && $end > $first ? array( $at + $first, substr( $token, $first, $end - $first + 1 ) ) : array( $at, '' );
		}
		return $ranges;
	}

	/** Opening offset, opening length, closing offset and end of each complete Layout. */
	public static function ranges( string $body ): \Generator {
		$open = null;
		foreach ( self::delimiters( $body ) as $token ) {
			list( $type, $at, $length ) = $token;
			if ( ( $open !== null ) !== ( $type === 'closer' ) ) {
				throw new \InvalidArgumentException( __( 'An incomplete Layout block prevented this save.', 'siteorigin-panels' ) );
			}
			if ( $type === 'opener' ) {
				$open = $at;
				$size = $length;
				continue;
			}
			yield array( $open ?? $at, $open === null ? $length : $size, $open === null ? null : $at, $at + $length );
			$open = null;
		}
		if ( $open !== null ) {
			throw new \InvalidArgumentException( __( 'An incomplete Layout block prevented this save.', 'siteorigin-panels' ) );
		}
	}

	private static function replace( string $body, array $queue ): string {
		$text   = '';
		$cursor = 0;
		$index  = 0;
		foreach ( self::ranges( $body ) as $range ) {
			list( $start, $size, $close, $end ) = $range;
			if ( isset( $queue[ $index ] ) ) {
				$swap = $queue[ $index ];
				if ( is_array( $swap ) ) {
					$swap = self::encode( $swap, substr( $body, $start, $size ) );
				} elseif ( $swap === true ) {
					if ( $close === null || substr( $body, $start + $size - 3, 3 ) !== '-->' ) {
						throw new \InvalidArgumentException( __( 'Could not verify the Layout block delimiter.', 'siteorigin-panels' ) );
					}
					$swap = rtrim( substr( $body, $start, $size - 3 ) ) . ' /-->';
				}
				$text  .= substr( $body, $cursor, $start - $cursor ) . $swap;
				$cursor = $end;
			}
			++$index;
		}
		if ( $index !== count( $queue ) ) {
			throw new \InvalidArgumentException( __( 'Unable to identify all Layout blocks. The original page was kept.', 'siteorigin-panels' ) );
		}
		return $text . substr( $body, $cursor );
	}

	/** Visit only complete saved Layout copies containing the marker. Preserve
	 * surrounding blocks and the exact JSON, including object keys and escapes. */
	public static function previewCopies( string $body, string $needle, callable $change ): string {
		$open   = null;
		$cursor = 0;
		$result = '';
		foreach ( self::delimiters( $body ) as $token ) {
			list( $type, $at, $length ) = $token;
			if ( ( $open !== null ) !== ( $type === 'closer' ) ) {
				return $body;
			}
			if ( 'opener' === $type ) {
				$open  = $at;
				$start = $at + $length;
			} elseif ( 'closer' === $type ) {
				$html = substr( $body, $start, $at - $start );
				if ( false !== stripos( $html, $needle ) && Portable::recognizes( $html ) ) {
					$block = parse_blocks( substr( $body, $open, $at + $length - $open ) )[0] ?? array();
					$attrs = $block['attrs'] ?? array();
					if ( empty( $block['innerBlocks'] ) && $html === ( $attrs['contentPreview'] ?? null ) &&
						Layout::complete( Layout::decode( $attrs['panelsData'] ?? null ) ) ) {
						$result .= substr( $body, $cursor, $start - $cursor ) . $change( $html );
						$cursor  = $at;
					}
				}
				$open = null;
			}
		}
		return $cursor && null === $open ? $result . substr( $body, $cursor ) : $body;
	}
}
