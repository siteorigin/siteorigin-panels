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
		add_filter( 'woocommerce_enable_open_graph', array( $this, 'enableSharing' ), 20 );
		add_filter( 'woocommerce_open_graph_tags', array( $this, 'sharingTags' ), PHP_INT_MAX, 2 );
	}

	/** Search and paginated results can use the same queried page as the shop. */
	public static function catalogPageId(): int {
		if ( ! did_action( 'init' ) || ! function_exists( 'is_shop' ) || is_search() || is_paged() || absint( get_query_var( 'paged' ) ) > 1 ||
			( isset( $_GET['product-page'] ) && 1 !== absint( $_GET['product-page'] ) ) ) {
			return 0;
		}
		return self::archiveId();
	}

	/** A card can be cached and shown to someone other than the current reader. */
	private static function shareable( int $id ): bool {
		$page = get_post( $id );
		if ( ! $page || ! DocumentAccess::visible( $page, true ) || PortableMedia::restricted( get_post_thumbnail_id( $id ) ) ) {
			return false;
		}
		if ( trim( $page->post_excerpt ) !== '' ) {
			return ! Audience::contains( $page->post_excerpt );
		}
		return ! Audience::contains( Sources::classic( $id ) ) && ! IndexPatterns::conditional( $page->post_content );
	}

	/** Stop before WooCommerce asks WordPress to run the excerpt filters. */
	public function enableSharing( $enabled ) {
		$id = $enabled ? self::catalogPageId() : 0;
		return $id && ! self::shareable( $id ) ? false : $enabled;
	}

	/** A provider may supply its own tags or re-enable a disabled card. */
	public function sharingTags( $tags, $context = null ) {
		if ( ! $tags || ! is_array( $tags ) ) {
			return $tags;
		}
		if ( $context instanceof \WP_Post && (int) $context->ID === self::catalogPageId() ) {
			return self::shareable( (int) $context->ID ) ? $tags : array();
		}
		return CatalogFallbacks::filter( $tags, $context );
	}

	public static function is_shop_description_context() {
		if ( ! class_exists( 'WooCommerce' ) || ! doing_action( 'woocommerce_archive_description' ) ) {
			return false;
		}
		return is_post_type_archive( 'product' ) && self::firstPage();
	}

	private static function firstPage(): bool {
		return ! is_search() && absint( get_query_var( 'paged' ) ) <= 1;
	}

	/** WooCommerce 11 can report a shop page even when it will not print
	 * its description. Only skip speculative styles for that exact page.
	 * Themes rendering an explicit layout still enqueue its styles normally. */
	public static function skipsDescription( int $id ): bool {
		return class_exists( 'WooCommerce', false ) && did_action( 'init' ) && is_post_type_archive( 'product' ) &&
			! self::firstPage() && $id > 0 && $id === self::archiveId();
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

	/** WooCommerce supplies the catalog archive on a single-key lookup.
	 * A separate draft is an ordinary page and needs the author's choice. */
	public static function draftTemplate( int $id ): string {
		$name = get_page_template_slug( $id );
		if ( $name === 'archive-product' && function_exists( 'wc_get_page_id' ) && (int) wc_get_page_id( 'shop' ) === $id ) {
			$name = get_post_meta( $id )['_wp_page_template'][0] ?? '';
		}
		return is_string( $name ) && $name !== 'default' ? $name : '';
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
