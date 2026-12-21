<?php
namespace SiteOrigin\Panels;

/** Converting a translation creates an independent page in the same language. */
final class DraftLanguage {
	public static function read( \WP_Post $post ): array {
		if ( function_exists( 'pll_get_post_language' ) ) {
			$code = pll_get_post_language( $post->ID );
			return is_string( $code ) && $code !== '' ? array(
				'provider' => 'polylang',
				'code'     => $code,
			) : array();
		}
		if ( ! has_filter( 'wpml_element_language_details' ) ) {
			return array();
		}
		$details = apply_filters(
			'wpml_element_language_details',
			null,
			array(
				'element_id'   => $post->ID,
				'element_type' => $post->post_type,
			)
		);
		if ( ! is_object( $details ) || ! is_string( $details->language_code ?? null ) || $details->language_code === '' ) {
			return array();
		}
		return array(
			'provider' => 'wpml',
			'code'     => $details->language_code,
			'group'    => (int) ( $details->trid ?? 0 ),
			'original' => empty( $details->source_language_code ),
		);
	}

	/** Only a newly created conversion draft may be assigned to a new group. */
	public static function assign( int $id, array $source ): bool {
		if ( ! $source ) {
			return true;
		}
		if ( $source['provider'] === 'polylang' ) {
			if ( ! function_exists( 'pll_set_post_language' ) ) {
				return false;
			}
			pll_set_post_language( $id, $source['code'] );
		} else {
			if ( ! has_action( 'wpml_set_element_language_details' ) ) {
				return false;
			}
			$type    = get_post_type( $id );
			$element = apply_filters( 'wpml_element_type', $type );
			// A source translation's group already has a page in this language.
			// Let WPML allocate a separate ID for the new original instead.
			do_action(
				'wpml_set_element_language_details',
				array(
					'element_id'           => $id,
					'element_type'         => $element === $type ? 'post_' . $type : $element,
					'language_code'        => $source['code'],
					'source_language_code' => null,
					'trid'                 => false,
				)
			);
		}
		return self::matches( $id, $source );
	}

	public static function matches( int $id, array $source ): bool {
		if ( ! $source ) {
			return true;
		}
		$draft  = get_post( $id );
		$actual = $draft ? self::read( $draft ) : array();
		if ( ! $actual || $actual['provider'] !== $source['provider'] || $actual['code'] !== $source['code'] ) {
			return false;
		}
		if ( $actual['provider'] === 'wpml' ) {
			return $actual['original'] && $actual['group'] > 0 && $actual['group'] !== $source['group'];
		}
		if ( function_exists( 'pll_get_post_translations' ) ) {
			foreach ( (array) pll_get_post_translations( $id ) as $member ) {
				if ( (int) $member !== $id ) {
					return false;
				}
			}
		}
		return true;
	}
}
