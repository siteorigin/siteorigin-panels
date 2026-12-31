<?php
namespace SiteOrigin\Panels;

/** A product archive can borrow two fields from the shop independently. */
final class CatalogFallbacks {
	public static function filter( array $groups, $context ): array {
		if ( ! did_action( 'init' ) || ! function_exists( 'wc_get_page_id' ) || ! function_exists( 'wc_trim_string' ) ) {
			return $groups;
		}
		$term = null;
		if ( is_search() && is_post_type_archive( 'product' ) ) {
			// Search providers can pass a product post type, a page or no object.
			// Don't inspect an unrelated card generated on the same request.
			$queried = get_queried_object();
			if ( ! ( $queried instanceof \WP_Post || $queried instanceof \WP_Term || $queried instanceof \WP_Post_Type ) ) {
				$queried = null;
			}
			if ( $context !== $queried ) {
				return $groups;
			}
		} elseif ( ! is_search() && $context instanceof \WP_Term && is_tax( array( 'product_cat', 'product_tag', 'product_brand' ) ) &&
			is_tax( $context->taxonomy, $context->term_id ) ) {
			$term = $context;
		} else {
			return $groups;
		}

		$id   = (int) wc_get_page_id( 'shop' );
		$shop = $id > 0 ? get_post( $id ) : null;
		if ( ! $shop || 'publish' !== $shop->post_status || '' !== $shop->post_password || ! Sources::owns( $shop ) ) {
			return $groups;
		}
		$limited = ! DocumentAccess::visible( $shop, true );
		$summary = self::withheldSummary( $term, $shop->post_excerpt, $limited );
		$image   = self::withheldImage( $term, get_post_thumbnail_id( $shop ), $limited );
		return '' !== $summary || '' !== $image ? self::without( $groups, $summary, $image ) : $groups;
	}

	/** A term's own choice can refer to the same file, including an upload
	 * attached to the shop. Only an audience rule on that file follows it. */
	private static function withheldImage( $term, $thumbnail, bool $limited ): string {
		$selected = $term ? get_term_meta( $term->term_id, 'thumbnail_id', true ) : 0;
		if ( is_numeric( $selected ) && (int) $selected > 0 ) {
			$local = wp_get_attachment_image_src( (int) $selected, 'full' );
			if ( $local ) {
				return Audience::document( (int) $selected ) ? $local[0] : '';
			}
		}
		if ( ! $thumbnail || ( ! $limited && ! PortableMedia::restricted( $thumbnail ) ) ) {
			return '';
		}
		$source = wp_get_attachment_image_src( $thumbnail, 'full' );
		return $source[0] ?? '';
	}

	private static function withheldSummary( $term, string $manual, bool $limited ): string {
		// WooCommerce falls back only when no text remains after removing
		// registered shortcodes and markup. It never renders the shop body.
		$selection = $term ? trim( wp_strip_all_tags( strip_shortcodes( $term->description ) ) ) : '';
		if ( '' !== $selection ) {
			if ( ! Audience::contains( $term->description ) ) {
				return '';
			}
		} elseif ( $limited || Audience::contains( $manual ) ) {
			$selection = wp_strip_all_tags( strip_shortcodes( $manual ) );
		}
		return '' === $selection ? '' : wc_trim_string( trim( (string) preg_replace( '/\s+/u', ' ', $selection ) ) );
	}

	/** Keep third-party replacements, including a second independent image. */
	private static function without( array $groups, string $summary, string $image ): array {
		$removed = false;
		$other   = false;
		foreach ( $groups as $key => $fields ) {
			if ( ! is_array( $fields ) ) {
				continue;
			}
			if ( '' !== $summary && ( $fields['og:description'] ?? null ) === $summary ) {
				unset( $groups[ $key ]['og:description'] );
			}
			if ( '' !== $image && ( $fields['og:image'] ?? null ) === $image ) {
				$removed = true;
				foreach ( array_keys( $fields ) as $property ) {
					if ( 'og:image' === $property || 0 === strpos( (string) $property, 'og:image:' ) ) {
						unset( $groups[ $key ][ $property ] );
					}
				}
			}
			if ( $fields && empty( $groups[ $key ] ) ) {
				unset( $groups[ $key ] );
			} elseif ( ! empty( $groups[ $key ]['og:image'] ) || ! empty( $groups[ $key ]['og:image:url'] ) ) {
				$other = true;
			}
		}
		if ( $removed && ! $other ) {
			foreach ( $groups as $key => $fields ) {
				if ( is_array( $fields ) && ( $fields['twitter:card'] ?? null ) === 'summary_large_image' ) {
					$groups[ $key ]['twitter:card'] = 'summary';
				}
			}
		}
		return $groups;
	}
}
