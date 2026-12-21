<?php
namespace SiteOrigin\Panels;

/** A translated page has independent metadata unless its author joined a sync group. */
class Translations {
	public static function single() {
		static $instance;
		if ( ! $instance ) {
			$instance = new PolylangFilters();
		}
		return $instance;
	}

	public function __construct() {
		// Polylang reads wpml-config.xml at 20. The explicit group decision comes last.
		add_filter( 'pll_copy_post_metas', array( $this, 'copy_panels_data' ), 22, 5 );
	}

	public function copy_panels_data( $keys, $sync, $from, $to, $lang ) {
		$out = array();
		foreach ( (array) $keys as $key => $field ) {
			if ( ! in_array( $field, array( 'panels_data', Documents::BACKUP, Sources::ARCHIVED, Rollback::BACKUP, LayoutImport::BACKUP, ClassicMaps::KEY, '_so_layout_revision' ), true ) ) {
				$out[ $key ] = $field;
			}
		}
		if ( $this->linked( self::postId( $from ), self::postId( $to ) ) ) {
			$out[] = 'panels_data';
			if ( metadata_exists( 'post', (int) $from, ClassicMaps::KEY ) || metadata_exists( 'post', (int) $to, ClassicMaps::KEY ) ) {
				$out[] = ClassicMaps::KEY;
			}
		}
		return $out;
	}

	private static function postId( $value ): int {
		if ( is_int( $value ) || ( is_string( $value ) && (string) (int) $value === $value ) ) {
			return max( 0, (int) $value );
		}
		return 0;
	}

	private function linked( int $source, int $target ): bool {
		if ( $source <= 0 || $target <= 0 || $target === $source ) {
			return false;
		}
		$data = $this->get_pll_language_cache( $source );
		if ( ! isset( $data['posts'][ $source ], $data['posts'][ $target ] ) ) {
			return false;
		}
		$first  = $data['sync'][ $data['posts'][ $source ] ] ?? null;
		$second = $data['sync'][ $data['posts'][ $target ] ] ?? null;
		return ! empty( $first ) && is_scalar( $first ) && $first === $second;
	}

	/** Use WordPress's term cache so imports can change the group during the request. */
	private function get_pll_language_cache( int $source ): array {
		$terms = get_object_term_cache( $source, 'post_translations' );
		if ( $terms === false && taxonomy_exists( 'post_translations' ) ) {
			$terms = wp_get_object_terms( $source, 'post_translations' );
		}
		if ( ! is_array( $terms ) || count( $terms ) !== 1 ) {
			return array();
		}
		$value = reset( $terms )->description ?? null;
		if ( is_string( $value ) && is_serialized( $value ) ) {
			// Editable term data is never allowed to load PHP classes.
			$value = @unserialize( trim( $value ), array( 'allowed_classes' => false ) );
		}
		if ( ! is_array( $value ) || empty( $value['sync'] ) || ! is_array( $value['sync'] ) ) {
			return array();
		}
		$posts = array();
		foreach ( $value as $language => $page ) {
			$id = self::postId( $page );
			if ( ! $id || ! is_string( $language ) || $language === '' ) {
				continue;
			}
			// A page listed twice is ambiguous even if only one entry has sync enabled.
			$posts[ $id ] = array_key_exists( $id, $posts ) ? null : $language;
		}
		return array(
			'posts' => $posts,
			'sync'  => $value['sync'],
		);
	}

	/** Strip just the URL segment selected by WPML. The directory can differ from the language code. */
	public static function path( string $path, string $removedBase = '' ): string {
		$language = apply_filters( 'wpml_current_language', null );
		if ( ! is_string( $language ) || $language === '' ) {
			return $path;
		}
		$map     = apply_filters( 'wpml_language_codes_map', array( $language => $language ) );
		$prefix  = is_array( $map ) ? ( $map[ $language ] ?? null ) : null;
		$segment = is_string( $prefix ) && $prefix !== '' ? $prefix : $language;
		$parts   = explode( '/', ltrim( $path, '/' ), 2 );
		if ( rawurldecode( $parts[0] ) === $segment ) {
			// A home_url filter may already have added this language to the
			// site directory. Preserve the page slug when the names coincide.
			if ( $removedBase !== '' && rawurldecode( basename( $removedBase ) ) === $segment &&
				$removedBase !== trim( (string) wp_parse_url( get_option( 'home' ), PHP_URL_PATH ), '/' ) ) {
				return $path;
			}
			return '/' . ( $parts[1] ?? '' );
		}
		return $path;
	}
}
