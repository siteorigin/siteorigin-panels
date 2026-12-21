<?php
namespace SiteOrigin\Panels;

/** WooCommerce formats archive descriptions and ordinary checkout text with the same filter. */
final class Shop {
	public static function single(): self {
		static $instance;
		if ( ! isset( $instance ) ) {
			$instance = new self();
		}
		return $instance;
	}

	public function __construct() {
		add_filter( 'woocommerce_format_content', array( $this, 'generate_shop_content' ), 10, 2 );
	}

	public static function is_shop_description_context() {
		if ( ! class_exists( 'WooCommerce' ) || ! doing_action( 'woocommerce_archive_description' ) ) {
			return false;
		}
		return is_post_type_archive( 'product' ) && ! is_search() && absint( get_query_var( 'paged' ) ) <= 1;
	}

	public static function should_use_shop_page_id() {
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'is_shop' ) || ! is_shop() || ! function_exists( 'wc_get_page_id' ) ) {
			return false;
		}
		$id = (int) wc_get_page_id( 'shop' );
		return $id > 0 && ( is_post_type_archive( 'product' ) || $id === (int) get_queried_object_id() );
	}

	public function generate_shop_content( $content, $raw = '' ) {
		if ( ! self::is_shop_description_context() || ! function_exists( 'wc_get_page_id' ) ) {
			return $content;
		}
		$id   = (int) wc_get_page_id( 'shop' );
		$page = $id > 0 ? get_post( $id ) : null;
		if ( ! $page || post_password_required( $page ) ) {
			return $content;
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
