<?php
/** Run on a local WordPress installation with WooCommerce activated. */
use SiteOrigin\Panels\Html;
use SiteOrigin\Panels\Plugin;
use SiteOrigin\Panels\Renderer;
use SiteOrigin\Panels\Shop;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) || ! function_exists( 'wc_get_page_id' ) ) {
	throw new RuntimeException( 'This test requires a local shop and an administrator.' );
}
$checks = 0;
$expect = static function ( $condition, $details ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( $details );
	}
	++$checks;
};
$shop   = wp_insert_post(
	array(
		'post_title'   => 'Local shop layout test',
		'post_content' => 'Static store description',
		'post_type'    => 'page',
		'post_status'  => 'publish',
	),
	true
);
$expect( ! is_wp_error( $shop ), 'Could not create a local shop page.' );
$source   = static function () use ( $shop ) {
	return $shop;
};
$theme    = static function () {
	return '.shop-page > .inside';
};
$width    = static function () {
	return '1000px';
};
$previous = $GLOBALS['wp_query'];
$loop     = $GLOBALS['post'] ?? null;
$body     = static function () {
	return Html::capture(
		static function () {
			do_action( 'woocommerce_archive_description' );
		}
	);
};
add_filter( 'woocommerce_get_shop_page_id', $source );
add_filter( 'siteorigin_panels_theme_container_selector', $theme );
add_filter( 'siteorigin_panels_theme_container_width', $width );
try {
	update_post_meta(
		$shop,
		'panels_data',
		array(
			'grids'      => array(
				array(
					'cells' => 1,
					'style' => array( 'row_stretch' => 'full' ),
				),
			),
			'grid_cells' => array(
				array(
					'grid'   => 0,
					'weight' => 1,
				),
			),
			'widgets'    => array(
				array(
					'panels_info' => array(
						'class' => 'WP_Widget_Text',
						'grid'  => 0,
						'cell'  => 0,
					),
					'text'        => 'The coastal market',
				),
			),
		)
	);
	$query               = new WP_Query();
	$GLOBALS['wp_query'] = $query;
	// WooCommerce's product loop moves the current post independently of the archive.
	$GLOBALS['post'] = get_post( wc_get_page_id( 'checkout' ) );
	$checkout        = $GLOBALS['post'];
	$expect( $checkout && $checkout->ID !== $shop, 'Use the automatically generated checkout page as a separate loop post.' );
	$expect( ! Shop::should_use_shop_page_id(), 'An unrelated query looked like a store.' );
	$expect( false === strpos( siteorigin_panels_render( false, false ), 'The coastal market' ), 'An unrelated loop inherited the shop page.' );
	$query->is_page           = true;
	$query->queried_object    = get_post( $shop );
	$query->queried_object_id = $shop;
	$expect( Shop::should_use_shop_page_id() && false !== strpos( siteorigin_panels_render( false, false ), 'The coastal market' ), 'The configured shop page lost its own layout.' );
	$query->queried_object    = $checkout;
	$query->queried_object_id = $checkout->ID;
	$expect( ! Shop::should_use_shop_page_id(), 'An ordinary page query inherited the shop ID.' );
	$query->is_page              = false;
	$query->is_archive           = true;
	$query->is_post_type_archive = true;
	$query->set( 'post_type', 'product' );
	$query->set( 'paged', 0 );
	$expect( Shop::should_use_shop_page_id() && Plugin::single()->get_post_id() === $shop, 'Archive lost the configured shop ID.' );
	foreach ( array( false, null, '', 0, '0' ) as $implicit ) {
		$html = siteorigin_panels_render( $implicit, false );
		$expect( false !== strpos( $html, 'The coastal market' ) && false !== strpos( $html, 'id="pl-' . $shop . '"' ), 'An implicit render used the loop post instead of the store.' );
	}
	$expect( false === strpos( siteorigin_panels_render( $checkout->ID, false ), 'The coastal market' ), 'An explicit post was replaced by the shop.' );
	$embedded = siteorigin_panels_render( 'sale-block', false, get_post_meta( $shop, 'panels_data', true ) );
	$expect( false !== strpos( $embedded, 'id="pl-sale-block"' ) && $GLOBALS['post'] === $checkout, 'An embedded layout lost its own identity in the archive.' );
	$expect( ! Shop::is_shop_description_context(), 'Outside the archive hook, formatting terms must work normally.' );
	$unsetShop = static function () {
		return 0;
	};
	add_filter( 'woocommerce_get_shop_page_id', $unsetShop, 20 );
	try {
		$expect( ! Shop::should_use_shop_page_id() && Plugin::single()->get_post_id() === $checkout->ID, 'An unassigned store must not substitute an invalid ID.' );
	} finally {
		remove_filter( 'woocommerce_get_shop_page_id', $unsetShop, 20 );
	}
	$expect( strpos( wc_format_content( 'Shipping terms' ), 'Shipping terms' ) !== false, 'Checkout terms disappeared.' );
	$first = $body();
	$expect( strpos( $first, 'The coastal market' ) !== false && strpos( $first, 'Static store description' ) === false, 'WooCommerce did not render the shop layout.' );
	$expect( $GLOBALS['post'] === $checkout, 'Store description changed the current post.' );
	$card   = '';
	$inside = static function () use ( &$card, $expect ) {
		$card = wc_format_content( 'A product card in the same archive section' );
		$expect( strpos( Shop::single()->generate_shop_content( 'Old archive hook' ), 'The coastal market' ) !== false, 'Keep the original one-argument shop callback.' );
		$expect( Shop::single()->generate_shop_content( '', '' ) === '', 'An explicit empty product field must stay empty.' );
	};
	add_action( 'woocommerce_archive_description', $inside, 12 );
	try {
		$expect( strpos( $body(), 'The coastal market' ) !== false, 'A second formatting pass lost the store.' );
		$expect( strpos( $card, 'A product card' ) !== false && strpos( $card, 'The coastal market' ) === false, 'An unrelated product card inherited the shop layout.' );
	} finally {
		remove_action( 'woocommerce_archive_description', $inside, 12 );
	}
	$expect( strpos( Renderer::single()->pending_css(), '.shop-page > .inside{width:auto;' ) !== false, 'Store lost its full-width style.' );
	$styles = require __DIR__ . '/shop/styles.php';
	$styles( $shop, $query, $body, $expect );
	$query->set( 'paged', 1 );
	$expect( strpos( $body(), 'The coastal market' ) !== false, 'Explicit first page lost the layout.' );
	$query->set( 'paged', 2 );
	$expect( strpos( $body(), 'The coastal market' ) === false, 'A second shop page showed the layout again.' );
	$query->set( 'paged', 0 );
	$query->is_search = true;
	$expect( strpos( $body(), 'The coastal market' ) === false, 'Search results inherited the shop layout.' );
	$query->is_search = false;
	$locked           = wp_update_post(
		array(
			'ID'            => $shop,
			'post_password' => 'local-fixture',
		)
	);
	$expect( $locked === $shop && post_password_required( $shop ), 'Password protection was not set.' );
	$expect( '' === Plugin::renderer()->render() && false === strpos( $body(), 'The coastal market' ), 'A shop description must respect the page password.' );
	$expect( strpos( $body(), 'Static store description' ) === false, 'Do not fall back to the saved text of the protected shop.' );
	$calls = 0;
	add_shortcode(
		'so_local_market',
		static function () use ( &$calls ) {
			++$calls;
			return 'Market hours';
		}
	);
	$reader = get_current_user_id();
	try {
		foreach ( array( 'password', 'zero', 'page', 'content' ) as $case ) {
			wp_set_current_user( $reader );
			wp_update_post(
				array(
					'ID'            => $shop,
					'post_content'  => '<form><p>Private market [so_local_market]</p></form>',
					'post_password' => $case === 'password' ? 'market' : ( $case === 'zero' ? '0' : '' ),
				)
			);
			if ( in_array( $case, array( 'page', 'content' ), true ) ) {
				update_post_meta(
					$shop,
					'siteorigin_premium_meta',
					array(
						'toggle_visibility' => array(
							'target' => $case,
							'action' => 'disable_logged_out',
						),
					)
				);
			}
			wp_set_current_user( 0 );
			$calls  = 0;
			$output = $body();
			$expect( strpos( $output, 'The coastal market' ) === false && strpos( $output, 'Private market' ) === false && strpos( $output, 'Market hours' ) === false, "Check the hidden archive and its fallback at $case." );
			$expect( $calls === 0, "A shortcode ran before the $case check." );
			$expect( strpos( wc_format_content( 'Ordinary [so_local_market]' ), 'Market hours' ) !== false && $calls === 1, 'Do not disable a product shortcode outside the description.' );
			$expect( $GLOBALS['post'] === $checkout, "Keep the active loop post at $case." );
		}
	} finally {
		wp_set_current_user( $reader );
		remove_shortcode( 'so_local_market' );
		delete_post_meta( $shop, 'siteorigin_premium_meta' );
	}
	wp_update_post(
		array(
			'ID'            => $shop,
			'post_content'  => 'Static store description',
			'post_password' => '',
		)
	);
	$expect( false !== strpos( Plugin::renderer()->render( null, false ), 'The coastal market' ) && $GLOBALS['post'] === $checkout, 'An unlocked shop failed to render or replaced the current post.' );
	$fail = static function () {
		throw new RuntimeException( 'Intentional stop in shop rendering.' );
	};
	add_filter( 'siteorigin_panels_render', $fail );
	try {
		$body();
		throw new RuntimeException( 'The stop hook was not reached.' );
	} catch ( RuntimeException $e ) {
		$expect( $e->getMessage() === 'Intentional stop in shop rendering.' && $GLOBALS['post'] === $checkout, 'Failed rendering left the shop post in the loop.' );
	} finally {
		remove_filter( 'siteorigin_panels_render', $fail );
	}
	$sharing = require __DIR__ . '/shop/sharing.php';
	$sharing( $shop, $query, $checkout, $expect );
	$templates = require __DIR__ . '/shop/templates.php';
	$templates( $shop, $expect );
	WP_CLI::success( "$checks WooCommerce archive checks passed." );
} finally {
	remove_filter( 'woocommerce_get_shop_page_id', $source );
	remove_filter( 'siteorigin_panels_theme_container_selector', $theme );
	remove_filter( 'siteorigin_panels_theme_container_width', $width );
	$GLOBALS['wp_query'] = $previous;
	$GLOBALS['post']     = $loop;
	wp_delete_post( $shop, true );
}
