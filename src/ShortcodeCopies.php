<?php
namespace SiteOrigin\Panels;

/** Read-only projections of the two kinds of historical widget shortcode. */
final class ShortcodeCopies {
	const OPEN  = '(?:\[|&#(?:0*91|x0*5b);)';
	const CLOSE = '(?:\]|&#(?:0*93|x0*5d);)';
	const QUOTE = '(["\']|&(?:amp;){0,2}(?:quot|apos|#0*3[49]|#x0*2[27]);)';

	/** A pre-3.0 Page Builder mirror keeps a whole widget in a hidden form field. */
	public static function withoutInputs( string $text ): string {
		if ( stripos( $text, 'input' ) === false ) {
			return $text;
		}
		$left   = '(?:<|&(?:amp;){0,2}(?:lt|#0*60|#x0*3c);)';
		$right  = '(?:>|&(?:amp;){0,2}(?:gt|#0*62|#x0*3e);)';
		$tag    = '~' . self::OPEN . 'siteorigin_widget(?=\s|' . self::CLOSE . ')~i';
		$field  = '~\G\s*' . $left . 'input\s+type\s*=\s*' . self::QUOTE . 'hidden\1\s+value\s*=\s*' . self::QUOTE . '~i';
		$end    = '~\G\s*/?\s*' . $right . '(?:\s*' . self::OPEN . '/siteorigin_widget\s*' . self::CLOSE . ')?~i';
		$copy   = '';
		$from   = 0;
		$cursor = 0;
		while ( preg_match( $tag, $text, $match, PREG_OFFSET_CAPTURE, $cursor ) ) {
			list( $prefix, $offset ) = $match[0];
			list( $cursor )          = self::tagEnd( $text, $offset + strlen( $prefix ) );
			if ( ! preg_match( $field, $text, $input, 0, $cursor ) ) {
				continue;
			}
			$copy  .= substr( $text, $from, $offset - $from );
			$cursor = self::attributeEnd( $text, $cursor + strlen( $input[0] ), $input[2] );
			if ( ! preg_match( $end, $text, $finish, 0, $cursor ) ) {
				return $copy;
			}
			$cursor += strlen( $finish[0] );
			$from    = $cursor;
		}
		return $copy . substr( $text, $from );
	}

	/** Historical Visual Composer tags contain widget forms, not display text. */
	public static function withoutBakery( string $text ): string {
		if ( stripos( $text, 'siteorigin_widget_vc' ) === false || stripos( $text, 'so_widget_data' ) === false ) {
			return $text;
		}
		if ( is_callable( array( 'SiteOrigin_Widgets_Bundle_Visual_Composer', 'without_settings' ) ) ) {
			return \SiteOrigin_Widgets_Bundle_Visual_Composer::without_settings( $text );
		}

		// The provider can be absent or older than the page. Walk forward past
		// each complete attribute, including shortcode examples inside its JSON.
		$prefix = '~' . self::OPEN . '(/?)siteorigin_widget_vc(?=\s|' . self::CLOSE . ')~i';
		$copy   = '';
		$from   = 0;
		$cursor = 0;
		$opened = 0;
		while ( preg_match( $prefix, $text, $tag, PREG_OFFSET_CAPTURE, $cursor ) ) {
			$start  = $tag[0][1];
			$cursor = $start + strlen( $tag[0][0] );
			if ( $tag[1][0] === '/' ) {
				if ( ! $opened || ! preg_match( '~\G\s*' . self::CLOSE . '~i', $text, $end, 0, $cursor ) ) {
					continue;
				}
				--$opened;
				$cursor += strlen( $end[0] );
			} else {
				list( $cursor, $settings, $single ) = self::tagEnd( $text, $cursor );
				if ( ! $settings ) {
					continue;
				}
				if ( ! $single ) {
					++$opened;
				}
			}
			$copy .= substr( $text, $from, $start - $from );
			$from  = $cursor;
		}
		return $copy . substr( $text, $from );
	}

	/** Never treat the closing bracket in a quoted title or a JSON list as the end of a tag. */
	private static function tagEnd( string $text, int $cursor ): array {
		$fields = false;
		$tokens = '~' . self::OPEN . '|((?:/\s*)?' . self::CLOSE . ')|(?<!\s)\s+([\w:-]+)\s*=\s*' . self::QUOTE . '?~i';
		while ( preg_match( $tokens, $text, $part, PREG_OFFSET_CAPTURE, $cursor ) ) {
			list( $token, $offset ) = $part[0];
			$cursor                 = $offset + strlen( $token );
			if ( ! isset( $part[2] ) ) {
				// A second opening bracket starts a different shortcode.
				return array( isset( $part[1] ) ? $cursor : $offset, $fields, $token[0] === '/' );
			}
			if ( 0 === strcasecmp( $part[2][0], 'so_widget_data' ) ) {
				$fields = true;
				$cursor = self::attributeEnd( $text, $cursor, $part[3][0] ?? '' );
			} elseif ( isset( $part[3] ) ) {
				$quote  = $part[3][0];
				$end    = strpos( $text, $quote, $cursor );
				$cursor = $end === false ? strlen( $text ) : $end + strlen( $quote );
			}
		}
		// An incomplete field cannot provide a safe boundary for its settings.
		return array( strlen( $text ), $fields, true );
	}

	/** An HTML filter can encode the attribute and JSON quotes identically. */
	private static function attributeEnd( string $text, int $cursor, string $quote ): int {
		if ( preg_match( '~\G\s*\{\s*("|&(?:amp;){0,3}(?:quot|#0*34|#x0*22);)~i', $text, $first, 0, $cursor ) ) {
			$delimiter = preg_quote( $first[1], '~' );
			$tokens    = '~[{}]|' . $delimiter . '|\\\\|&(?:amp;){0,3}#(?:0*92|x0*5c);~i';
			$right     = '(?:\]|&(?:amp;){0,3}#(?:0*93|x0*5d);)';
			$value     = '(?:' . $delimiter . '|\{|[0-9-]|true|false|null|\[|&(?:amp;){0,3}#(?:0*91|x0*5b);)';
			$boundary  = '~\G\s*(?:[,:]\s*' . $value . '|\}|' . $right . '\s*(?:[,}]|' . $right . '))~i';
			$depth     = 0;
			$inside    = false;
			$escape    = -1;
			while ( preg_match( $tokens, $text, $part, PREG_OFFSET_CAPTURE, $cursor ) ) {
				list( $token, $position ) = $part[0];
				$cursor                   = $position + strlen( $token );
				if ( $position === $escape ) {
					continue;
				}
				if ( $token === $first[1] ) {
					// esc_html() preserves pre-existing entities. Inside a label
					// a literal &quot; can precede the encoded closing quote.
					if ( $inside && $token[0] === '&' && ! preg_match( $boundary, $text, $next, 0, $cursor ) ) {
						continue;
					}
					$inside = ! $inside;
				} elseif ( $inside ) {
					if ( $token !== '{' && $token !== '}' ) {
						$escape = $cursor;
					}
				} elseif ( $token === '{' ) {
					++$depth;
				} elseif ( $token === '}' && --$depth === 0 ) {
					break;
				}
			}
			if ( $depth ) {
				return strlen( $text );
			}
		}
		if ( $quote === '' ) {
			return $cursor;
		}
		$end = strpos( $text, $quote, $cursor );
		return $end === false ? strlen( $text ) : $end + strlen( $quote );
	}
}
