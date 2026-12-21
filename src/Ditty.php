<?php
namespace SiteOrigin\Panels;

/** Keep the ticker editor and the page editor from controlling each other's forms. */
class Ditty {
	public function __construct() {
		add_filter( 'siteorigin_panels_the_widget_html', array( $this, 'admin_widget_render_compat' ), 10, 3 );
		add_filter( 'siteorigin_panels_admin_conflict_excluded_screen_matchers', array( $this, 'excluded_screen_matchers' ) );
		foreach ( array( 'script', 'style' ) as $type ) {
			add_filter( "siteorigin_panels_admin_conflict_{$type}_handles", array( $this, "admin_{$type}_handles" ) );
		}
	}

	public function admin_widget_render_compat( $widget_html, $the_widget, $args ) {
		$preview = ! empty( $GLOBALS['SITEORIGIN_PANELS_PREVIEW_RENDER'] );
		$copy    = is_admin() && ! empty( $GLOBALS['SITEORIGIN_PANELS_POST_CONTENT_RENDER'] );
		if ( ( ! $preview && ! $copy ) || ! $the_widget instanceof \WP_Widget || $widget_html !== '' ) {
			return $widget_html;
		}
		$bases = apply_filters( 'siteorigin_panels_ditty_widget_bases', array( 'ditty-widget', 'mtphr-dnt-widget' ) );
		if ( ! in_array( $the_widget->id_base, (array) $bases, true ) ) {
			return $widget_html;
		}
		return '<span class="so-ditty-preview">' . esc_html__( 'View the live page to see this Ditty ticker.', 'siteorigin-panels' ) . '</span>';
	}

	private static function handles( $previous, string $type, string $suffixes ): array {
		$ids = explode( ' ', $suffixes );
		foreach ( $ids as &$id ) {
			$id = $id === 'main' ? 'ditty' : 'ditty-' . $id;
		}
		return array_merge( (array) $previous, (array) apply_filters( "siteorigin_panels_ditty_admin_{$type}_handles", $ids ) );
	}

	public function admin_style_handles( $handles ) {
		return self::handles( $handles, 'style', 'admin admin-old display-cache displays editor editor-init fontawesome news-ticker news-ticker-font settings' );
	}

	public function admin_script_handles( $handles ) {
		return self::handles( $handles, 'script', 'main admin display-cache display-editor editor editor-init fields helpers layout-editor news-ticker settings slider' );
	}

	public function excluded_screen_matchers( $matchers ) {
		return array_merge( (array) $matchers, array( 'ditty' ) );
	}
}
