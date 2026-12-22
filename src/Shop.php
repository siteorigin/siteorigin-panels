<?php
namespace SiteOrigin\Panels;

/** WooCommerce formats archive descriptions and ordinary checkout text with the same filter. */
class Shop {
	public static function single() {
		static $instance;
		if ( ! isset( $instance ) ) {
			$instance = new self();
		}
		return $instance;
	}

	public function __construct() {
		add_filter( 'woocommerce_short_description', array( $this, 'beforeDescription' ), 0 );
		add_filter( 'woocommerce_format_content', array( $this, 'generate_shop_content' ), 10, 2 );
	}

	public static function is_shop_description_context() {
		if ( ! class_exists( 'WooCommerce' ) || ! doing_action( 'woocommerce_archive_description' ) ) {
			return false;
		}
		return is_post_type_archive( 'product' ) && ! is_search() && absint( get_query_var( 'paged' ) ) <= 1;
	}

	public static function should_use_shop_page_id() {
		return self::archiveId() > 0;
	}

	/** The product loop can replace the global post while the shop is still the main query. */
	public static function archiveId(): int {
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'is_shop' ) || ! is_shop() || ! function_exists( 'wc_get_page_id' ) ) {
			return 0;
		}
		$id = (int) wc_get_page_id( 'shop' );
		return $id > 0 && ( is_post_type_archive( 'product' ) || $id === (int) get_queried_object_id() ) ? $id : 0;
	}

	public static function readablePage( int $id ) {
		$page = $id > 0 ? get_post( $id ) : null;
		if ( ! $page || ! DocumentAccess::visible( $page ) ) {
			return null;
		}
		return is_post_publicly_viewable( $page ) || current_user_can( 'read_post', $id ) ? $page : null;
	}

	/** A product card may format its own text inside the archive action. */
	private static function source( $raw ) {
		if ( ! self::is_shop_description_context() || ! function_exists( 'wc_get_page_id' ) ) {
			return null;
		}
		$id   = (int) wc_get_page_id( 'shop' );
		$page = $id > 0 ? get_post( $id ) : null;
		if ( ! $page || null === $raw ) {
			return $page;
		}
		// WooCommerce filters the page before passing it to wc_format_content.
		// Its allowlist includes form controls in addition to ordinary post HTML.
		if ( ! is_string( $raw ) || ( $raw !== $page->post_content && wp_kses_post( $raw ) !== wp_kses_post( $page->post_content ) ) ) {
			return null;
		}
		return $page;
	}

	/** wc_format_content runs block and shortcode callbacks before the final filter. */
	public function beforeDescription( $raw ) {
		$page = self::source( $raw );
		return $page && ! self::readablePage( $page->ID ) ? '' : $raw;
	}

	public function generate_shop_content( $content, $_raw_content = '' ) {
		// A one-argument caller has no source to match. An explicit empty
		// string from WooCommerce can belong to a different product.
		$source = self::source( func_num_args() === 1 ? null : $_raw_content );
		if ( ! $source ) {
			return $content;
		}
		$page = self::readablePage( $source->ID );
		if ( ! $page ) {
			return '';
		}
		$previous = $GLOBALS['post'] ?? null;
		try {
			$GLOBALS['post'] = $page;
			return Plugin::single()->generate_post_content( $content );
		} finally {
			$GLOBALS['post'] = $previous;
		}
	}
}
