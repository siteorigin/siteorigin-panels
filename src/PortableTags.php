<?php
namespace SiteOrigin\Panels;

/**
 * Gutenberg compares saved block tokens with the browser's parsed HTML.
 * An omitted list end tag or table section is legal HTML, but fails that
 * comparison. Only insert the missing tags. Do not re-encode text, URLs,
 * shortcode escapes or attributes when preparing the inactive copy.
 */
final class PortableTags {
	/** Optional end tags and the start tags that imply their end. */
	const CLOSE = array(
		'p'        => 'address article aside blockquote details dialog div dl dt dd fieldset figcaption figure footer form h1 h2 h3 h4 h5 h6 header hgroup hr li main menu nav ol p pre search section table ul',
		'li'       => 'li',
		'dt'       => 'dt dd',
		'dd'       => 'dt dd',
		'rt'       => 'rt rp',
		'rp'       => 'rt rp',
		'colgroup' => 'colgroup thead tbody tfoot tr',
		'thead'    => 'tbody tfoot',
		'tbody'    => 'tbody tfoot',
		'tfoot'    => '',
		'tr'       => 'tr tbody tfoot',
		'td'       => 'td th tr tbody tfoot',
		'th'       => 'td th tr tbody tfoot',
	);

	const VOID = 'area base br col embed hr img input link meta param source track wbr';

	/** Input is already filtered for post content. */
	public static function complete( string $html ): string {
		if ( ! preg_match( '~<(?:p|li|dt|dd|rt|rp|table)(?:\s|>)~i', $html ) ) {
			return $html;
		}
		$tokens = wp_html_split( $html );
		if ( ! $tokens ) {
			return $html;
		}
		$out   = '';
		$stack = array();
		foreach ( $tokens as $token ) {
			if ( ! preg_match( '~^<(/?)([a-z][a-z0-9:-]*)(?=[\s/>])~i', $token, $tag ) ) {
				$out .= $token;
				continue;
			}
			$closing = $tag[1] !== '';
			$name    = strtolower( $tag[2] );
			while ( $stack && self::impliedEnd( end( $stack ), $name, $closing ) ) {
				$out .= '</' . array_pop( $stack ) . '>';
			}
			if ( $closing ) {
				if ( end( $stack ) === $name ) {
					array_pop( $stack );
				}
			} else {
				if ( end( $stack ) === 'table' && ( $name === 'tr' || $name === 'col' ) ) {
					$section = $name === 'tr' ? 'tbody' : 'colgroup';
					$stack[] = $section;
					$out    .= '<' . $section . '>';
				}
				if ( ! self::contains( self::VOID, $name ) ) {
					$stack[] = $name;
				}
			}
			$out .= $token;
		}
		while ( $stack && isset( self::CLOSE[ end( $stack ) ] ) ) {
			$out .= '</' . array_pop( $stack ) . '>';
		}
		return $out;
	}

	private static function impliedEnd( string $parent, string $next, bool $closing ): bool {
		if ( ! isset( self::CLOSE[ $parent ] ) ) {
			return false;
		}
		return $closing ? $parent !== $next : self::contains( self::CLOSE[ $parent ], $next );
	}

	private static function contains( string $names, string $name ): bool {
		return strpos( ' ' . $names . ' ', ' ' . $name . ' ' ) !== false;
	}
}
