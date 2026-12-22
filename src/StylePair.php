<?php
namespace SiteOrigin\Panels;

/**
 * Match the header pass to the content pass within one request, in either
 * order. Compare only inputs to Grid's built-in rules. Never retain widget
 * content, HTML, media lookups or declarations from a theme callback.
 */
final class StylePair {
	// Large imported documents still compile with the regular renderer.
	const MAX_PENDING = 16;
	const MAX_BYTES   = 262144;
	const MAX_VALUES  = 4096;

	private $waiting = array();

	public function compile( $id, array $data, array $rows, bool $header ): string {
		$prior = $this->waiting[ $id ] ?? null;
		unset( $this->waiting[ $id ] );
		$state = Styles::single()->builtInRulesOnly() ? self::inputs( $rows ) : null;
		if ( $prior && $prior[0] !== $header && $prior[1] === $state ) {
			return $prior[2];
		}
		$css = Grid::compile( $id, $data, $rows );
		if ( $state && $css !== '' && strlen( $css ) <= self::MAX_BYTES && count( $this->waiting ) < self::MAX_PENDING ) {
			$this->waiting[ $id ] = array( $header, $state, $css );
		}
		return $css;
	}

	/** Copy scalar values out of any references a layout filter supplied. */
	private static function fields( array &$values, $style ): bool {
		if ( ! is_array( $style ) || count( $values ) >= self::MAX_VALUES || count( $style ) > 128 ||
			! empty( $style['background_image_attachment'] ) || ! empty( $style['background_image_attachment_fallback'] ) ||
			! empty( $style['row_stretch'] ) || ! empty( $style['full_height'] ) ||
			Styles::is_background_parallax( $style['background_display'] ?? '' ) ) {
			return false;
		}
		$copy = array();
		foreach ( $style as $field => $value ) {
			if ( ( $value !== null && ! is_scalar( $value ) ) || ( is_string( $value ) && strlen( $value ) > 4096 ) ||
				( $value !== '' && substr( (string) $field, -4 ) === '_css' ) ) {
				return false;
			}
			$copy[ $field ] = $value;
		}
		$values[] = $copy;
		return true;
	}

	private static function inputs( array $rows ) {
		$values  = array( get_current_blog_id(), did_action( 'switch_blog' ), did_action( 'wpml_switch_language' ), CssMode::current(), is_rtl() );
		$options = siteorigin_panels_setting();
		foreach ( array(
			'responsive',
			'tablet-layout',
			'mobile-width',
			'tablet-width',
			'inline-styles',
			'margin-bottom',
			'margin-sides',
			'margin-bottom-last-row',
			'mobile-cell-margin',
			'row-mobile-margin-bottom',
			'widget-mobile-margin-bottom',
			'display-empty-rows-with-background',
		) as $name ) {
			if ( ! isset( $options[ $name ] ) || ! is_scalar( $options[ $name ] ) ) {
				return null;
			}
			$values[] = $options[ $name ];
		}
		foreach ( $rows as $rowKey => $row ) {
			if ( ! self::fields( $values, $row['style'] ?? array() ) || ! is_array( $row['cells'] ?? null ) ) {
				return null;
			}
			$values[] = $rowKey;
			$values[] = count( $row['cells'] );
			foreach ( $row['cells'] as $column => $cell ) {
				if ( ! self::fields( $values, $cell['style'] ?? array() ) ||
					! is_scalar( $cell['weight'] ?? null ) || ! is_array( $cell['widgets'] ?? null ) ) {
					return null;
				}
				$values[] = $column;
				$values[] = $cell['weight'];
				$values[] = count( $cell['widgets'] );
				foreach ( $cell['widgets'] as $index => $widget ) {
					if ( ! self::fields( $values, Layout::info( $widget )['style'] ?? array() ) ) {
						return null;
					}
					$values[] = $index;
				}
			}
		}
		return $values;
	}
}
