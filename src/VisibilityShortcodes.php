<?php
namespace SiteOrigin\Panels;

/**
 * WordPress chooses an article page and the portion above More before it
 * processes shortcodes. Keep each visible portion independently readable
 * without asking a visibility callback to run on unpublished fragments.
 */
final class VisibilityShortcodes {
	const CLOSE = '[/toggle_visibility]';

	private $live;
	private $opening = '';
	private $depth   = 0;
	private $example = 0;

	private function __construct( bool $live ) {
		$this->live = $live;
	}

	/** Decode only a quote at the edge. Never decode a role name or body. */
	private static function delimiters( string $value ): string {
		$mark = '(?:&[a-zA-Z0-9#]{2,12};|[“”‘’])';
		return (string) preg_replace_callback(
			'~^' . $mark . '|' . $mark . '$~uD',
			static function ( $match ) {
				$quote = html_entity_decode( $match[0], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				if ( in_array( $quote, array( '"', '“', '”' ), true ) ) {
					return '"';
				}
				return in_array( $quote, array( "'", '‘', '’' ), true ) ? "'" : $match[0];
			},
			$value
		);
	}

	/**
	 * Core escapes widget titles before expanding their shortcodes. Premium 1
	 * compares the login state literally, so a quoted "in" can pass as an
	 * unknown value. Only repair the original handler on a builder document.
	 */
	public static function legacyAttributes( $values, $defaults, $raw ) {
		$owner = $GLOBALS['shortcode_tags']['toggle_visibility'] ?? null;
		if ( ! is_array( $values ) || ! is_array( $raw ) || ! is_array( $owner ) || 'shortcode' !== ( $owner[1] ?? null ) ||
			! ( ( $owner[0] ?? null ) instanceof \SiteOrigin_Premium_Plugin_Toggle_Visibility ) ) {
			return $values;
		}
		$verified = false;
		foreach ( array( 'logged', 'display', 'roles' ) as $key ) {
			$value = $raw[ $key ] ?? null;
			if ( ! is_string( $value ) || $value !== ( $values[ $key ] ?? null ) || '' === $value ) {
				continue;
			}
			$value = self::delimiters( $value );
			$quote = $value[0] ?? '';
			if ( '"' !== $quote && "'" !== $quote ) {
				continue;
			}
			if ( ! $verified && ! isset( $GLOBALS['siteorigin_panels_current_post'] ) && ! Sources::owns( $GLOBALS['post'] ?? null ) ) {
				return $values;
			}
			$verified = true;
			$value    = substr( $value, 1 );
			if ( 'roles' === $key && substr( $value, -1 ) !== $quote ) {
				// shortcode_parse_atts splits an escaped, space-separated list
				// into the named first role and adjacent positional arguments.
				$start = array_search( $key, array_keys( $raw ), true );
				foreach ( array_slice( $raw, $start + 1, null, true ) as $name => $part ) {
					if ( ! is_int( $name ) || ! is_string( $part ) || ',' !== substr( $value, -1 ) ) {
						break;
					}
					$value .= ' ' . self::delimiters( $part );
					if ( substr( $value, -1 ) === $quote ) {
						break;
					}
				}
			}
			if ( substr( $value, -1 ) === $quote ) {
				$values[ $key ] = substr( $value, 0, -1 );
			}
		}
		return $values;
	}

	/** An unrelated plugin may have registered a tag with the same name. */
	private static function independent(): bool {
		$owner = $GLOBALS['shortcode_tags']['toggle_visibility'] ?? null;
		return $owner !== null && ( ! is_array( $owner ) || ( $owner[1] ?? '' ) !== 'shortcode' ||
			( ! ( ( $owner[0] ?? null ) instanceof \SiteOrigin_Premium_Plugin_Toggle_Visibility ) &&
			! ( ( $owner[0] ?? null ) instanceof \SiteOrigin\Premium\Visibility ) ) );
	}

	/** Manual excerpts and post bodies can also arrive without pagination. */
	public static function read( string $text, bool $summary ): string {
		if ( false === stripos( $text, '[toggle_visibility' ) || self::independent() ) {
			return $text;
		}
		if ( has_filter( 'siteorigin_premium_summary_source' ) ) {
			$result = apply_filters( 'siteorigin_premium_summary_source', $text, $summary ? 'summary' : 'full' );
			return is_string( $result ) ? $result : '';
		}
		return self::pages( array( $text ), $summary )[0];
	}

	/** Share the current wrapper across page boundaries, never across posts. */
	public static function pages( array $pages, bool $summary ): array {
		if ( ! self::hasOpening( $pages ) || self::independent() ) {
			return $pages;
		}
		$live   = ! $summary && shortcode_exists( 'toggle_visibility' );
		$reader = new self( $live );
		foreach ( $pages as $index => $text ) {
			if ( ! is_string( $text ) || '' === $text ) {
				continue;
			}
			if ( $live && count( $pages ) === 1 && false === strpos( $text, '<!--more' ) ) {
				continue;
			}
			$pages[ $index ] = $reader->page( $text );
		}
		return $pages;
	}

	private static function hasOpening( array $pages ): bool {
		foreach ( $pages as $text ) {
			if ( is_string( $text ) && false !== stripos( $text, '[toggle_visibility' ) ) {
				return true;
			}
		}
		return false;
	}

	/** Keep a balanced pair for a live provider. Shared copies omit the range. */
	private function page( string $text ): string {
		$out    = $this->opening;
		$offset = 0;
		// Skip block attributes, including widget settings. WordPress will
		// pass those separately to the widget that owns them.
		$token = '~<!--|</?(?:pre|code|samp|kbd|textarea|script|style)\b[^>]*+>|(?<!\[)\[/?toggle_visibility(?=[\s/\]])[^\]]*+\]~i';
		while ( preg_match( $token, $text, $match, PREG_OFFSET_CAPTURE, $offset ) ) {
			list( $tag, $start ) = $match[0];
			if ( $this->visible() ) {
				$out .= substr( $text, $offset, $start - $offset );
			}
			$offset = $start + strlen( $tag );
			if ( '<!--' === $tag ) {
				// Use a byte search for the terminator. A single block comment
				// can be larger than the regular expression backtrack limit.
				$end = strpos( $text, '-->', $offset );
				if ( false !== $end ) {
					$offset = $end + 3;
					$tag    = substr( $text, $start, $offset - $start );
				}
			}
			if ( '<' === $tag[0] && '!' !== $tag[1] ) {
				$this->example = '/' === $tag[1] ? max( 0, $this->example - 1 ) : $this->example + 1;
			}
			if ( $this->example || '<' === $tag[0] ) {
				if ( ! $this->example && $this->depth && 0 === strpos( $tag, '<!--more' ) ) {
					// A custom link label between the two tags may itself be private.
					$out .= $this->opening ? self::CLOSE . '<!--more-->' . $this->opening : '<!--more-->';
				} elseif ( $this->visible() ) {
					$out .= $tag;
				}
				continue;
			}
			if ( '/' === $tag[1] ) {
				if ( ! $this->depth ) {
					// A literal [[toggle_visibility]...[/toggle_visibility]].
					$out .= $tag;
				} elseif ( 0 === --$this->depth && $this->opening ) {
					$out          .= self::CLOSE;
					$this->opening = '';
				}
			} elseif ( '/]' !== substr( $tag, -2 ) ) {
				if ( 1 === ++$this->depth && $this->live ) {
					$this->opening = $tag;
					$out          .= $tag;
				}
			}
		}
		if ( $this->visible() ) {
			$out .= substr( $text, $offset );
		}
		return $this->opening ? $out . self::CLOSE : $out;
	}

	private function visible(): bool {
		// Core cannot pair nested occurrences of the same shortcode. Do not
		// let an inner closing tag end the outer restriction early.
		return ! $this->depth || ( 1 === $this->depth && $this->live );
	}
}
