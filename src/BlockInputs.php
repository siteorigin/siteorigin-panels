<?php
namespace SiteOrigin\Panels;

/** WordPress filters conventional markup and encoded block attributes at different stages. */
final class BlockInputs {
	/**
	 * WordPress escapes ampersands in attributes before some layout writes.
	 * Only reverse that one operation, in plain fields in our own documents.
	 */
	public static function repair( $value, $original = null, int $level = 0 ) {
		if ( $level > 96 ) {
			throw new \InvalidArgumentException( __( 'A widget has too many nested fields.', 'siteorigin-panels' ) );
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $child ) {
				$value[ $key ] = self::repair( $child, is_array( $original ) ? ( $original[ $key ] ?? null ) : null, $level + 1 );
			}
		} elseif ( is_string( $value ) && strpos( $value, '&amp;' ) !== false && strpbrk( $value, '<>' ) === false ) {
			if ( is_string( $original ) && ( $value === $original || $value === wp_kses_post( $original ) ) && strpbrk( $original, '<>' ) === false ) {
				// With an exact input available, preserve literal entities in authored text.
				return wp_kses_no_null( $original );
			}
			return str_replace( '&amp;', '&', $value );
		}
		return $value;
	}

	public static function author( $setting ): bool {
		$manager = $setting->manager ?? ( $GLOBALS['wp_customize'] ?? null );
		$id      = $setting->id ?? null;
		if ( ! is_string( $id ) || ! is_callable( array( $manager, 'unsanitized_post_values' ) ) ) {
			return false;
		}
		$submitted = $manager->unsanitized_post_values( array( 'exclude_changeset' => true ) );
		if ( is_array( $submitted ) && array_key_exists( $id, $submitted ) ) {
			return current_user_can( 'unfiltered_html' );
		}
		if ( ! is_callable( array( $manager, 'changeset_data' ) ) ) {
			return false;
		}
		$changes = $manager->changeset_data();
		$user    = $changes[ $id ]['user_id'] ?? null;
		return is_numeric( $user ) && (int) $user > 0 && user_can( (int) $user, 'unfiltered_html' );
	}

	/** Read-only Customizer previews must never run widget update or write filters. */
	public static function preview( array $blocks, bool $repair ): array {
		foreach ( $blocks as $i => $node ) {
			if ( ( $node['blockName'] ?? '' ) === Editor::BLOCK ) {
				$node         = Blocks::normalize( $node );
				$blocks[ $i ] = $node;
				$fields       = $node['attrs']['panelsData']['widgets'] ?? null;
				if ( is_array( $fields ) ) {
					$blocks[ $i ]['attrs']['panelsData']['widgets'] = Widgets::clean( $repair ? self::repair( $fields ) : $fields );
				}
			} elseif ( ! empty( $node['innerBlocks'] ) ) {
				$blocks[ $i ]['innerBlocks'] = self::preview( $node['innerBlocks'], $repair );
			}
		}
		return $blocks;
	}
}
