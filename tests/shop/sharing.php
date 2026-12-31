<?php
/** Exercise WooCommerce's link preview as well as providers that supply cached tags. */
use Automattic\WooCommerce\Internal\StructuredData\OpenGraph;
use SiteOrigin\Panels\Blocks;

return static function ( int $shop, WP_Query $query, WP_Post $checkout, callable $expect ) {
	$actor  = get_current_user_id();
	$page   = get_post( $shop );
	$layout = get_post_meta( $shop, 'panels_data', true );
	$files  = array();
	$tags   = array(
		array( 'og:description' => 'The coastal market' ),
		array( 'og:image' => 'https://example.com/market.jpg' ),
	);
	$check  = static function ( bool $public, string $label ) use ( $shop, $checkout, $expect, $tags ) {
		$source = get_post( $shop );
		$seen   = 0;
		$count  = static function ( $excerpt, $post ) use ( $shop, &$seen ) {
			if ( $post instanceof WP_Post && $post->ID === $shop ) {
				++$seen;
			}
			return $excerpt;
		};
		if ( class_exists( OpenGraph::class ) ) {
			$provider = new OpenGraph();
			add_filter( 'get_the_excerpt', $count, -1, 2 );
			try {
				$provider->handle_template_redirect();
				$expect( $seen === (int) $public, "Check access before WooCommerce reads the excerpt at $label." );
				$installed = has_filter( 'wp_template_enhancement_output_buffer', array( $provider, 'handle_wp_template_enhancement_output_buffer' ) );
				$expect( ( false !== $installed ) === $public, "Only generate a public card at $label." );
			} finally {
				remove_filter( 'get_the_excerpt', $count, -1 );
				remove_filter( 'wp_template_enhancement_output_buffer', array( $provider, 'handle_wp_template_enhancement_output_buffer' ), PHP_INT_MAX );
				remove_action( 'template_redirect', array( $provider, 'handle_template_redirect' ) );
			}
		}
		$expect( apply_filters( 'woocommerce_enable_open_graph', true ) === $public, "Check automatic cards at $label." );
		$expect( apply_filters( 'woocommerce_enable_open_graph', false ) === false, "Do not enable a disabled provider at $label." );
		$expect( apply_filters( 'woocommerce_open_graph_tags', $tags, $source ) === ( $public ? $tags : array() ), "Review cached tags for $label." );
		$expect( apply_filters( 'woocommerce_open_graph_tags', $tags, $checkout ) === $tags, "Do not replace unrelated page tags at $label." );
		$expect( apply_filters( 'woocommerce_open_graph_tags', $tags, null ) === $tags, "Keep unrelated provider tags at $label." );
		$expect( $GLOBALS['post'] === $checkout, "Restore the active loop at $label." );
	};
	$save   = static function ( array $fields ) use ( $shop, $expect ) {
		// The block theme reports the virtual catalog template as post metadata.
		// This fixture updates only the named fields, never the template.
		$id = wp_update_post(
			wp_slash(
				array(
					'ID'            => $shop,
					'page_template' => '',
				) + $fields
			),
			true
		);
		$expect( $id === $shop, is_wp_error( $id ) ? $id->get_error_message() : 'Update the sample shop.' );
	};
	try {
		$check( true, 'public shop' );
		$catalog = require __DIR__ . '/catalog.php';
		$catalog( $shop, $save, $expect );
		foreach ( array( 'page', 'content' ) as $target ) {
			$rule = array(
				'target'   => $target,
				'action'   => 'disable_logged_out',
				'advanced' => array(),
			);
			update_post_meta( $shop, 'siteorigin_premium_meta', array( 'toggle_visibility' => $rule ) );
			$check( false, "signed in $target" );
			wp_set_current_user( 0 );
			$check( false, "visitor $target" );
			wp_set_current_user( $actor );
		}
		$query->is_search = true;
		$expect( apply_filters( 'woocommerce_enable_open_graph', true ) && apply_filters( 'woocommerce_open_graph_tags', $tags, $page ) === $tags, 'Search cards can have the shop page as their context.' );
		$query->is_search = false;
		$query->is_paged  = true;
		$expect( apply_filters( 'woocommerce_enable_open_graph', true ) && apply_filters( 'woocommerce_open_graph_tags', $tags, $page ) === $tags, 'A paged archive is independent of the shop card.' );
		$query->is_paged = false;
		$query->set( 'paged', 3 );
		$expect( apply_filters( 'woocommerce_enable_open_graph', true ) && apply_filters( 'woocommerce_open_graph_tags', $tags, $page ) === $tags, 'Keep paged previews when a provider sets only the query variable.' );
		$query->set( 'paged', 0 );
		$previous             = $_GET['product-page'] ?? null;
		$_GET['product-page'] = '3';
		try {
			$expect( apply_filters( 'woocommerce_enable_open_graph', true ) && apply_filters( 'woocommerce_open_graph_tags', $tags, $page ) === $tags, 'Secondary product grids retain their own metadata.' );
		} finally {
			if ( $previous === null ) {
				unset( $_GET['product-page'] );
			} else {
				$_GET['product-page'] = $previous;
			}
		}
		delete_post_meta( $shop, 'siteorigin_premium_meta' );
		foreach ( array( '0', 'guest' ) as $password ) {
			$save( array( 'post_password' => $password ) );
			$check( false, 'protected shop' );
		}
		$save(
			array(
				'post_password' => '',
				'post_status'   => 'private',
			)
		);
		$check( false, 'private shop' );
		$save( array( 'post_status' => 'publish' ) );

		$photo = wp_insert_attachment(
			array(
				'post_title'     => 'Weekend market',
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
			),
			false,
			$shop
		);
		$expect( $photo > 0, 'Create the shop attachment.' );
		$files[] = $photo;
		update_post_meta( $shop, '_thumbnail_id', $photo );
		update_post_meta( $photo, 'siteorigin_premium_meta', array( 'toggle_visibility' => $rule ) );
		$check( false, 'restricted thumbnail' );
		delete_post_meta( $shop, '_thumbnail_id' );

		$layout['grids'][0]['style']['disable_logged_out'] = true;
		update_post_meta( $shop, 'panels_data', $layout );
		$check( false, 'conditional row with an old readable copy' );
		delete_post_meta( $shop, 'panels_data' );
		$content = serialize_block( Blocks::block( $layout ) );
		$save( array( 'post_content' => $content ) );
		$check( false, 'conditional Layout block' );
		$pattern = wp_insert_post(
			wp_slash(
				array(
					'post_status'  => 'publish',
					'post_title'   => 'Opening times',
					'post_type'    => 'wp_block',
					'post_content' => $content,
				)
			)
		);
		$expect( $pattern > 0, 'Create a synced pattern.' );
		$files[] = $pattern;
		$save( array( 'post_content' => '<!-- wp:block {"ref":' . $pattern . '} /-->' ) );
		$check( false, 'conditions in a synced pattern' );
		$save( array( 'post_excerpt' => '[toggle_visibility]After hours[/toggle_visibility]' ) );
		$check( false, 'an excerpt with a display rule' );
		$save( array( 'post_excerpt' => 'Public hours and directions' ) );
		$check( true, 'independent public excerpt' );
		$save( array( 'post_excerpt' => '' ) );
		$expect(
			wp_update_post(
				array(
					'ID'           => $pattern,
					'post_content' => 'Opening times',
				),
				true
			) === $pattern,
			'Remove the pattern conditions.'
		);
		$check( true, 'public pattern' );
		update_post_meta( $pattern, 'siteorigin_premium_meta', array( 'toggle_visibility' => $rule ) );
		$check( false, 'document rule on the synced pattern' );
		delete_post_meta( $pattern, 'siteorigin_premium_meta' );
		$save( array( 'post_content' => '<!-- wp:group {"siteoriginPremium":{"disable_logged_out":true}} --><div class="wp-block-group"><!-- wp:paragraph --><p>Members only</p><!-- /wp:paragraph --></div><!-- /wp:group -->' ) );
		$check( false, 'conditional native Group' );
		$save( array( 'post_content' => '[toggle_visibility]Opening times[/toggle_visibility]' ) );
		$check( false, 'shortcode in the stored copy' );
		$save(
			array(
				'post_excerpt' => '',
				'post_content' => $page->post_content,
			)
		);
		$check( true, 'public again' );
		unset( $layout['grids'][0]['style']['disable_logged_out'] );
		update_post_meta( $shop, 'panels_data', $layout );
	} finally {
		wp_set_current_user( $actor );
		foreach ( $files as $file ) {
			wp_delete_post( $file, true );
		}
	}
};
