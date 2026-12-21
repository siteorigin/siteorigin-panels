<?php
namespace SiteOrigin\Panels;

/** Preview the translated page in its own direction, independently of the editor's account. */
final class PreviewLanguage {
	private static function valid( $locale ): bool {
		return is_string( $locale ) && preg_match( '/^[a-z]{2,3}(?:[-_][a-z0-9]{1,12}){0,4}\z/i', $locale );
	}

	private static function resolve( int $id, $choice ): array {
		if ( function_exists( 'pll_get_post_language' ) && function_exists( 'pll_languages_list' ) ) {
			// The unsaved selection is a registered slug, never an arbitrary locale.
			$slug  = is_string( $choice ) && $choice !== '' ? $choice : null;
			$slugs = (array) pll_languages_list( array( 'fields' => 'slug' ) );
			$index = $slug ? array_search( $slug, $slugs, true ) : false;
			if ( $index === false && $id ) {
				$index = array_search( pll_get_post_language( $id ), $slugs, true );
			}
			if ( $index !== false ) {
				$locales    = (array) pll_languages_list( array( 'fields' => 'locale' ) );
				$directions = (array) pll_languages_list( array( 'fields' => 'is_rtl' ) );
				if ( self::valid( $locales[ $index ] ?? null ) ) {
					return array( $locales[ $index ], isset( $directions[ $index ] ) ? (bool) $directions[ $index ] : null );
				}
			}
		}
		if ( $id && has_filter( 'wpml_post_language_details' ) ) {
			$details = apply_filters( 'wpml_post_language_details', null, $id );
			if ( is_array( $details ) ) {
				foreach ( array( 'locale', 'language_code' ) as $field ) {
					if ( self::valid( $details[ $field ] ?? null ) ) {
						return array( $details[ $field ], null );
					}
				}
			}
		}
		$locale = get_locale();
		if ( is_locale_switched() ) {
			$site   = get_option( 'WPLANG', is_multisite() ? get_site_option( 'WPLANG' ) : false );
			$locale = $site === false ? ( defined( 'WPLANG' ) ? WPLANG : ( $GLOBALS['wp_local_package'] ?? 'en_US' ) ) : $site;
		}
		return array( self::valid( $locale ) ? $locale : 'en_US', null );
	}

	/** An untranslated site may have posts in languages without WordPress language packs. */
	private static function rtl( string $language ): bool {
		if ( preg_match( '/-(?:Arab|Hebr|Thaa|Nkoo|Adlm|Syrc)(?:-|$)/i', $language ) ) {
			return true;
		}
		if ( preg_match( '/-[a-z]{4}(?:-|$)/i', $language ) ) {
			return false;
		}
		return (bool) preg_match( '/^(?:ar|arc|ary|azb|bgn|ckb|dv|fa|haz|he|khw|ks|ps|sd|ug|ur|yi)(?:-|$)/i', $language );
	}

	public static function render( int $id, $choice, callable $callback ) {
		global $wp_locale;
		list( $locale, $rtl ) = self::resolve( $id, $choice );
		$language             = str_replace( '_', '-', $locale );
		$previous             = $wp_locale;
		$switched             = false;
		try {
			if ( determine_locale() !== $locale ) {
				$switched = switch_to_locale( $locale );
			}
			if ( $rtl === null ) {
				$rtl = $switched || determine_locale() === $locale ? is_rtl() : self::rtl( $language );
			}
			if ( $rtl !== is_rtl() && $wp_locale instanceof \WP_Locale ) {
				$wp_locale                 = clone $wp_locale;
				$wp_locale->text_direction = $rtl ? 'rtl' : 'ltr';
			}
			return array(
				'previewLang' => $language,
				'previewDir'  => $rtl ? 'rtl' : 'ltr',
			) + $callback();
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
			$wp_locale = $previous;
		}
	}
}
