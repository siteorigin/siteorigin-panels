<?php
namespace SiteOrigin\Panels;

use WordPress\DataLiberation\BlockMarkup\BlockMarkupUrlProcessor;

/** WordPress Importer can change the site address first and rename the file later. */
final class ImportLinks {
	/** Use the importer's own URL reader only when it has already run on this content. */
	public static function rewritten( $original, $processed ): array {
		if ( ! is_string( $original ) || ! is_string( $processed ) || ! class_exists( BlockMarkupUrlProcessor::class, false ) ||
			! method_exists( BlockMarkupUrlProcessor::class, 'next_url' ) || ! method_exists( BlockMarkupUrlProcessor::class, 'get_raw_url' ) ) {
			return array();
		}
		$processed = wp_unslash( $processed );
		if ( $original === $processed ) {
			return array();
		}
		$base     = trailingslashit( get_site_url() );
		$observed = array();
		try {
			$left  = new BlockMarkupUrlProcessor( $original, $base );
			$right = new BlockMarkupUrlProcessor( $processed, $base );
			while ( $left->next_url() ) {
				if ( ! $right->next_url() ) {
					return array();
				}
				$from = $left->get_raw_url();
				$to   = $right->get_raw_url();
				if ( ! is_string( $from ) || ! is_string( $to ) || $from === $to ||
					! preg_match( '~^https?://~i', $from ) || 0 !== strpos( $to, $base ) ) {
					continue;
				}
				if ( isset( $observed[ $from ] ) && $observed[ $from ] !== $to ) {
					return array();
				}
				$observed[ $from ] = $to;
			}
			return $right->next_url() ? array() : $observed;
		} catch ( \Throwable $error ) {
			// A different importer or an incomplete fragment may not support the same token stream.
			return array();
		}
	}

	/** Include adjacent native images in the comparison even when no widget selected them. */
	public static function mentioned( array $links, array $record ): bool {
		foreach ( $links as $link ) {
			if ( ! is_string( $link ) || ! preg_match( '~^https?://~i', $link ) ) {
				continue;
			}
			if ( isset( $record['rewritten'][ $link ] ) || false !== strpos( $record['body'], preg_replace( '~\.[a-z0-9]+$~iD', '', $link ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** Accept only the precise replacements for verified files, applied in importer order. */
	public static function matches( string $current, array $record, array $files ): bool {
		if ( $current === $record['body'] ) {
			return true;
		}
		$changes = array();
		foreach ( $files as $old => $to ) {
			$from = $record['rewritten'][ $old ] ?? $old;
			if ( isset( $changes[ $from ] ) && $changes[ $from ] !== $to ) {
				return false;
			}
			$changes[ $from ] = $to;
		}
		uksort(
			$changes,
			static function ( $a, $b ) {
				return strlen( $b ) <=> strlen( $a );
			}
		);
		return str_replace( array_keys( $changes ), array_values( $changes ), $record['body'] ) === $current;
	}
}
