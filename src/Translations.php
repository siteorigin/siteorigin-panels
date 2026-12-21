<?php
namespace SiteOrigin\Panels;

/** A translated page has independent metadata unless its author joined a sync group. */
final class Translations {
	public static function single(): self {
		static $instance;
		if ( ! $instance ) {
			$instance = new self();
		}
		return $instance;
	}

	public function __construct() {
		// Polylang reads wpml-config.xml at 20. The explicit group decision comes last.
		add_filter( 'pll_copy_post_metas', array( $this, 'copy_panels_data' ), 22, 5 );
	}

	public function copy_panels_data( $keys, $sync = false, $from = 0, $to = 0, $lang = '' ) {
		$out = array();
		foreach ( (array) $keys as $key => $field ) {
			if ( ! in_array( $field, array( 'panels_data', Documents::BACKUP, Sources::ARCHIVED, Rollback::BACKUP, '_so_layout_revision' ), true ) ) {
				$out[ $key ] = $field;
			}
		}
		if ( $from && $to && $this->linked( (int) $from, (int) $to ) ) {
			$out[] = 'panels_data';
		}
		return $out;
	}

	/** Read the same term Polylang uses. The cache can be cold for programmatic copies. */
	private function linked( int $source, int $target ): bool {
		if ( $source <= 0 || $target <= 0 || $target === $source ) {
			return false;
		}
		$terms = get_object_term_cache( $source, 'post_translations' );
		if ( $terms === false && taxonomy_exists( 'post_translations' ) ) {
			$terms = wp_get_object_terms( $source, 'post_translations' );
		}
		if ( ! is_array( $terms ) || ! $terms ) {
			return false;
		}
		$value = reset( $terms )->description ?? null;
		if ( is_string( $value ) && is_serialized( $value ) ) {
			// Editable term data is never allowed to load PHP classes.
			$value = @unserialize( trim( $value ), array( 'allowed_classes' => false ) );
		}
		if ( ! is_array( $value ) || ! is_array( $value['sync'] ?? null ) ) {
			return false;
		}
		$groups = array();
		foreach ( $value['sync'] as $locale => $group ) {
			$id = $value[ $locale ] ?? null;
			if ( ! ( is_int( $id ) || ( is_string( $id ) && preg_match( '/^[0-9]+\z/', $id ) ) ) ) {
				continue;
			}
			if ( ! empty( $group ) && is_scalar( $group ) ) {
				$groups[ (int) $id ] = $group;
			}
		}
		return isset( $groups[ $source ], $groups[ $target ] ) && $groups[ $source ] === $groups[ $target ];
	}

	/** Strip just the URL segment selected by WPML. The directory can differ from the language code. */
	public static function path( string $path ): string {
		$language = apply_filters( 'wpml_current_language', null );
		if ( ! is_string( $language ) || $language === '' ) {
			return $path;
		}
		$map     = apply_filters( 'wpml_language_codes_map', array( $language => $language ) );
		$prefix  = is_array( $map ) ? ( $map[ $language ] ?? null ) : null;
		$segment = is_string( $prefix ) && $prefix !== '' ? $prefix : $language;
		$parts   = explode( '/', ltrim( $path, '/' ), 2 );
		if ( rawurldecode( $parts[0] ) === $segment ) {
			return '/' . ( $parts[1] ?? '' );
		}
		return $path;
	}
}
