<?php
namespace SiteOrigin\Panels;

/**
 * A theme can widen its own container and let Page Builder constrain the
 * ordinary rows. CSS is scoped to this layout except for the theme's selector.
 */
final class ThemeContainer {
	private static $claimed = false;
	private $selector;
	private $width;
	private $owns;

	public static function fromRows( array $rows, array $config, $id, bool $sidebar ) {
		if ( defined( 'siteorigin_css_override' ) && ! self::$claimed ) {
			return null;
		}
		foreach ( $rows as $row ) {
			$stretch = $row['style']['row_stretch'] ?? '';
			if ( in_array( $stretch, array( 'full', 'full-width-stretch', 'full-stretched', 'full-stretched-padded' ), true ) ) {
				return self::resolve( $config ?: Plugin::container_settings(), $id, $sidebar );
			}
		}
		return null;
	}

	private static function resolve( array $config, $id, bool $sidebar ) {
		if ( empty( $config['css_override'] ) || ! is_string( $config['selector'] ?? null ) ) {
			return null;
		}
		$selector = trim( wp_strip_all_tags( $config['selector'] ) );
		$value    = $config['width'] ?? '';
		$width    = Styles::length( $value );
		if ( is_string( $value ) && preg_match( '/^(?:min|max|calc|clamp)\([a-z0-9_.%+ ,()*\/-]+\)\z/i', $value ) ) {
			$width = $value;
		} elseif ( strpos( $width, ' ' ) !== false ) {
			$width = '';
		}
		if ( $selector === '' || preg_match( '/[<{};\x00]/', $selector ) || $width === '' ) {
			return null;
		}
		$theme           = new self();
		$theme->width    = $width;
		$theme->selector = $selector;
		$theme->owns     = $sidebar || $id === 'home' || is_singular() || Shop::is_shop_description_context();
		return $theme;
	}

	public function add( Css $css, string $base ) {
		$css->add_css( $base, array( '--so-theme-width' => $this->width ) );
		if ( ! $this->owns ) {
			return;
		}
		if ( ! defined( 'siteorigin_css_override' ) ) {
			self::$claimed = true;
			define( 'siteorigin_css_override', true ); // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ConstantNotUpperCase -- Public theme contract dating to Page Builder 2.
		}
		$css->add_css(
			$this->selector,
			array(
				'width'          => 'auto',
				'max-width'      => 'none',
				'padding-inline' => 0,
				'margin-inline'  => 0,
			)
		);
	}
}
