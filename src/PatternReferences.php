<?php
namespace SiteOrigin\Panels;

/** Locate only the literal ID in a synced pattern block. Leave override JSON and siblings intact. */
final class PatternReferences {
	public static function possible( string $body ): bool {
		return ( false !== strpos( $body, 'wp:block' ) || false !== strpos( $body, 'wp:core/block' ) ) &&
			preg_match( '~<!--\s+wp:(?:core/)?block\s~', $body );
	}

	/** Return byte offsets in source order. Opaque widget copies and code examples are data. */
	public static function scan( string $body, &$owned = false ): array {
		$stack  = array();
		$owned  = false;
		$opaque = 0;
		$refs   = array();
		$found  = false;
		foreach ( BlockSpans::delimiters( $body, null ) as $entry ) {
			list( $kind, $start, $length, $name ) = $entry;
			if ( 'closer' === $kind ) {
				if ( array_pop( $stack ) !== $name ) {
					return array();
				}
				if ( $opaque ) {
					--$opaque;
				}
				continue;
			}
			$widget = 0 === strpos( $name, 'sowb/' );
			$layout = Editor::BLOCK === $name;
			if ( ! $opaque && ( $layout || $widget || 'core/block' === $name ) ) {
				$token = substr( $body, $start, $length );
				$first = strpos( $token, '{' );
				$last  = strrpos( $token, '}' );
				if ( false !== $first && $last > $first ) {
					$json  = substr( $token, $first, $last - $first + 1 );
					$attrs = json_decode( $json, true, 256, JSON_BIGINT_AS_STRING );
					if ( $layout ) {
						$found = $found || Layout::validate( Layout::decode( $attrs['panelsData'] ?? null ), true );
					} elseif ( $widget ) {
						$found = $found || is_array( $attrs['widgetData'] ?? null ) && ( 'sowb/widget-block' !== $name || ! empty( $attrs['widgetClass'] ) );
					} elseif ( 'void' === $kind ) {
						$id = $attrs['ref'] ?? null;
						$at = self::offset( $json, $id );
						if ( null !== $at ) {
							$refs[ $start + $first + $at ] = $id;
						}
					}
				}
			}
			if ( 'opener' === $kind ) {
				if ( count( $stack ) >= Layout::MAX_DEPTH ) {
					return array();
				}
				$stack[] = $name;
				if ( $opaque || $widget || $layout || in_array( $name, array( 'core/html', 'core/code', 'core/preformatted', 'core/shortcode', 'core/block' ), true ) ) {
					++$opaque;
				}
			}
		}
		$owned = ! $stack && $found;
		return $stack ? array() : $refs;
	}

	/** The candidate digits must belong to the top-level ref, never a nested field. */
	private static function offset( string $json, $id ) {
		if ( ! is_int( $id ) || $id <= 0 ||
			1 !== preg_match_all( '/"ref"\s*:/', $json ) ||
			! preg_match( '/"ref"\s*:\s*([1-9][0-9]*)\s*[,}]/', $json, $match, PREG_OFFSET_CAPTURE ) ||
			$match[1][0] !== (string) $id ) {
			return null;
		}
		$offset = $match[1][1];
		$probe  = json_decode( substr_replace( $json, '0', $offset, strlen( (string) $id ) ), true, 256 );
		return 0 === ( $probe['ref'] ?? null ) ? $offset : null;
	}

	public static function replace( string $body, array $refs, array $ids ): string {
		$next   = '';
		$cursor = 0;
		foreach ( $refs as $at => $old ) {
			if ( isset( $ids[ $old ] ) ) {
				$next  .= substr( $body, $cursor, $at - $cursor ) . $ids[ $old ];
				$cursor = $at + strlen( (string) $old );
			}
		}
		return $cursor ? $next . substr( $body, $cursor ) : $body;
	}
}
