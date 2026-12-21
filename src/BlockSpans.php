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
				$queue[] = $next === $block ? null : serialize_block( $next );
			} elseif ( ! empty( $block['innerBlocks'] ) ) {
				self::plan( $block['innerBlocks'], $next['innerBlocks'] ?? array(), $queue );
			}
		}
	}

	private static function delimiters( string $body ): \Generator {
		if ( class_exists( 'WP_Block_Processor' ) ) {
			$scanner = new \WP_Block_Processor( $body );
			while ( $scanner->next_delimiter( Editor::BLOCK ) ) {
				$range = $scanner->get_span();
				yield array( $scanner->get_delimiter_type(), $range->start, $range->length );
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
			if ( $name === Editor::BLOCK ) {
				yield array( str_replace( array( 'block-', '-block' ), '', $type ), $offset, $length );
			}
		}
	}

	public static function rewrite( string $body, array $before, array $after ): string {
		if ( $before === $after ) {
			return $body;
		}
		$queue = array();
		self::plan( $before, $after, $queue );
		$text   = '';
		$cursor = 0;
		$index  = 0;
		$open   = null;
		foreach ( self::delimiters( $body ) as $token ) {
			list( $type, $at, $length ) = $token;
			if ( ( $open !== null ) !== ( $type === 'closer' ) ) {
				throw new \InvalidArgumentException( __( 'An incomplete Layout block prevented this save.', 'siteorigin-panels' ) );
			}
			if ( $type === 'opener' ) {
				$open = $at;
				continue;
			}
			$start = $open ?? $at;
			$open  = null;
			if ( isset( $queue[ $index ] ) ) {
				$text  .= substr( $body, $cursor, $start - $cursor ) . $queue[ $index ];
				$cursor = $at + $length;
			}
			++$index;
		}
		if ( $open !== null || $index !== count( $queue ) ) {
			throw new \InvalidArgumentException( __( 'Unable to identify all Layout blocks. The original page was kept.', 'siteorigin-panels' ) );
		}
		return $text . substr( $body, $cursor );
	}
}
