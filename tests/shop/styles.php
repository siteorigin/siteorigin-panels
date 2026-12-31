<?php
/** WooCommerce 11 uses the shop page as the queried object, including on product searches. */
use SiteOrigin\Panels\BlockStyles;
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\CssPreview;
use SiteOrigin\Panels\Plugin;
use SiteOrigin\Panels\Settings;

return static function ( int $id, WP_Query $query, callable $body, callable $expect ) {
	require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';
	$comparison = static function () {
		$bar = new WP_Admin_Bar();
		CssPreview::toolbar( $bar );
		return $bar->get_node( 'so-css-preview' )->href ?? '';
	};
	$original   = $query->queried_object;
	$originalId = $query->queried_object_id;
	$current    = $GLOBALS['post'];
	$renderer   = Plugin::renderer();
	$renderer->print_inline_css( true );
	$option = static function ( $options ) {
		$options['output-css-header'] = 'header';
		return $options;
	};
	add_filter( 'siteorigin_panels_settings', $option, 100 );
	Settings::single()->clear_cache();
	try {
		$shop                     = get_post( $id );
		$query->queried_object    = $shop;
		$query->queried_object_id = $id;
		$expect( is_shop() && ! is_singular() && get_queried_object_id() === $id, 'The configured Shop can be the queried object on an archive.' );
		$layout              = get_post_meta( $id, 'panels_data', true );
		$block               = clone $shop;
		$block->post_content = serialize_block( Blocks::block( $layout, array( 'builder_id' => 'market_description' ) ) );
		foreach ( array( 'page two', 'search' ) as $view ) {
			$query->set( 'paged', $view === 'page two' ? 2 : 0 );
			$query->is_search = $view === 'search';
			$expect( '' === $comparison(), 'Do not send a comparison on ' . $view . ' back to page one.' );
			$expect( strpos( $body(), 'The coastal market' ) === false, 'The product loop omits the description on ' . $view );
			Plugin::single()->generate_post_css();
			$expect( '' === $renderer->print_inline_css( true ), 'No shop page sheet when WooCommerce omits its description on ' . $view );
			BlockStyles::preload( $block );
			$expect( '' === $renderer->print_inline_css( true ), 'No Layout block sheet for an absent description on ' . $view );
		}
		$query->is_search = false;
		$query->set( 'paged', 1 );
		$link = $comparison();
		$expect( $link && get_post_type_archive_link( 'product' ) === remove_query_arg( array( CssPreview::KEY, CssPreview::NONCE ), $link ), 'The style comparison must address the product archive even after the loop has selected another post.' );
		$external = static function () {
			return 'https://example.invalid/catalog/';
		};
		add_filter( 'post_type_archive_link', $external, 100 );
		try {
			$expect( '' === $comparison(), 'Do not add the private comparison token to an external catalog link.' );
		} finally {
			remove_filter( 'post_type_archive_link', $external, 100 );
		}
		Plugin::single()->generate_post_css();
		$expect( false !== strpos( $renderer->pending_css(), '/* Layout ' . $id . ' */' ), 'The first archive page still gets its own early layout styles.' );
		$expect( false !== strpos( $body(), 'The coastal market' ), 'The shop layout must still render with a different product in the global loop.' );
		$css = $renderer->print_inline_css( true );
		$expect( 1 === substr_count( $css, '/* Layout ' . $id . ' */' ) && false !== strpos( $css, '.shop-page > .inside' ), 'The header and archive renderer share the same rules.' );
		BlockStyles::preload( $block );
		$expect( false !== strpos( $renderer->print_inline_css( true ), 'market_description' ), 'The first page still accepts a Layout block description.' );
		$expect( $current === $GLOBALS['post'], 'The archive CSS pass keeps the loop product.' );
	} finally {
		$query->queried_object    = $original;
		$query->queried_object_id = $originalId;
		$query->is_search         = false;
		$query->set( 'paged', 0 );
		remove_filter( 'siteorigin_panels_settings', $option, 100 );
		Settings::single()->clear_cache();
	}
};
