<?php
/** Cover actual search and taxonomy cards, including the two independent shop fallbacks. */
use Automattic\WooCommerce\Internal\StructuredData\CatalogOpenGraphTags;
use Automattic\WooCommerce\Internal\StructuredData\OpenGraph;

return static function ( int $shop, callable $save, callable $expect ) {
	if ( ! class_exists( CatalogOpenGraphTags::class ) || ! class_exists( OpenGraph::class ) ) {
		return;
	}
	$actor   = get_current_user_id();
	$current = $GLOBALS['wp_query'];
	$main    = $GLOBALS['wp_the_query'];
	$marker  = 'coastal-' . wp_generate_uuid4();
	$summary = 'Opening hours for the coastal market';
	$rule    = array(
		'toggle_visibility' => array(
			'action' => 'disable_logged_out',
			'target' => 'content',
		),
	);
	$photos  = array();
	$terms   = array();
	$cards   = array();
	$collect = static function ( $groups ) use ( &$cards ) {
		foreach ( $groups as $group ) {
			$cards += $group;
		}
		return $groups;
	};
	$visit   = static function ( $key ) use ( &$terms, &$cards, $expect ) {
		$args = array(
			'post_type' => 'product',
			's'         => 'market',
			'paged'     => 'more' === $key ? 2 : 1,
		);
		if ( isset( $terms[ $key ] ) ) {
			$term = $terms[ $key ];
			$args = array( $term->taxonomy => $term->slug );
		}
		$GLOBALS['wp_query']     = new WP_Query( $args );
		$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
		$provider                = new OpenGraph();
		$cards                   = array();
		try {
			$provider->handle_template_redirect();
			$expect( isset( $cards['og:title'], $cards['og:url'] ), "Preserve the $key card and canonical link." );
			return $cards;
		} finally {
			remove_action( 'template_redirect', array( $provider, 'handle_template_redirect' ) );
			remove_filter( 'wp_template_enhancement_output_buffer', array( $provider, 'handle_wp_template_enhancement_output_buffer' ), PHP_INT_MAX );
		}
	};
	add_filter( 'woocommerce_open_graph_tags', $collect, PHP_INT_MAX );
	try {
		$save( array( 'post_excerpt' => "Opening <em>hours</em>\nfor the coastal market" ) );
		foreach ( array( 'shop', 'term' ) as $key ) {
			$id = wp_insert_attachment(
				array(
					'post_mime_type' => 'image/jpeg',
					'post_title'     => $key,
					'post_status'    => 'inherit',
				),
				false,
				'shop' === $key ? $shop : 0
			);
			$expect( $id > 0, "Create the $key preview." );
			$photos[ $key ] = $id;
			$file           = "$marker/$key.jpg";
			update_post_meta( $id, '_wp_attached_file', $file );
			update_post_meta(
				$id,
				'_wp_attachment_metadata',
				array(
					'file'   => $file,
					'width'  => 600,
					'height' => 400,
				)
			);
		}
		update_post_meta( $shop, '_thumbnail_id', $photos['shop'] );
		$photo = wp_get_attachment_image_url( $photos['shop'], 'full' );
		$other = wp_get_attachment_image_url( $photos['term'], 'full' );
		$expect( $photo && $other && $photo !== $other, 'Resolve the distinct shop and term URLs.' );
		$examples = array(
			'empty' => '',
			'photo' => '',
			'text'  => 'Trail map',
			'same'  => $summary,
			'tag'   => '',
			'rules' => 'Events [toggle_visibility]at dusk[/toggle_visibility]',
		);
		if ( taxonomy_exists( 'product_brand' ) ) {
			$examples['brand'] = '';
		}
		foreach ( $examples as $key => $text ) {
			$taxonomy = in_array( $key, array( 'tag', 'brand' ), true ) ? 'product_' . $key : 'product_cat';
			$created  = wp_insert_term( "$marker-$key", $taxonomy, array( 'description' => $text ) );
			$expect( ! is_wp_error( $created ), "Create a $key product term." );
			$terms[ $key ] = get_term( $created['term_id'], $taxonomy );
			if ( 'photo' === $key || 'same' === $key ) {
				update_term_meta( $created['term_id'], 'thumbnail_id', 'same' === $key ? $photos['shop'] : $photos['term'] );
			}
		}
		foreach ( array( 'search', 'more', 'empty', 'tag' ) as $key ) {
			$public = $visit( $key );
			$expect( ( $public['og:description'] ?? '' ) === $summary && ( $public['og:image'] ?? '' ) === $photo, "Keep normal shop details for $key." );
		}
		update_post_meta( $shop, 'siteorigin_premium_meta', $rule );
		foreach ( array( $actor, 0 ) as $reader ) {
			wp_set_current_user( $reader );
			foreach ( array_merge( array( 'search', 'more' ), array_keys( $terms ) ) as $key ) {
				$result = $visit( $key );
				$text   = 'same' === $key ? $summary : ( 'text' === $key ? 'Trail map' : '' );
				$image  = 'same' === $key ? $photo : ( 'photo' === $key ? $other : '' );
				$expect( ( $result['og:description'] ?? '' ) === $text, "Keep only an explicit $key description." );
				$expect( ( $result['og:image'] ?? '' ) === $image, "Keep only an explicit $key image." );
				$expect( ( $result['twitter:card'] ?? '' ) === ( $image ? 'summary_large_image' : 'summary' ), "Match the $key card to its surviving image." );
				$expect( $image || ! array_intersect_key( $result, array_flip( array( 'og:image:width', 'og:image:height', 'og:image:alt', 'og:image:secure_url' ) ) ), "Remove dependent $key image properties." );
			}
		}
		wp_set_current_user( $actor );
		$visit( 'search' );
		$custom = array( array( 'og:description' => 'Other provider' ), array( 'og:image' => $other ), array( 'twitter:card' => 'summary_large_image' ) );
		$expect( apply_filters( 'woocommerce_open_graph_tags', $custom, get_queried_object() ) === $custom, 'Leave independent provider values alone.' );
		$combined = array_merge(
			array(
				array(
					'og:image'     => $photo,
					'og:image:alt' => 'Shop',
				),
			),
			$custom
		);
		$expect( array_values( apply_filters( 'woocommerce_open_graph_tags', $combined, get_queried_object() ) ) === $custom, 'Another image still supports a large card.' );
		$queried = get_queried_object();
		$expect( $combined === apply_filters( 'woocommerce_open_graph_tags', $combined, get_post( $shop ) ), 'A separate card on the search results keeps its attributes.' );
		$GLOBALS['wp_query']->queried_object = new stdClass();
		$expect( $custom === array_values( apply_filters( 'woocommerce_open_graph_tags', $combined, null ) ), 'WooCommerce passes null for unsupported search objects.' );
		$GLOBALS['wp_query']->queried_object = $queried;
		delete_post_meta( $shop, 'siteorigin_premium_meta' );
		$conditional = $visit( 'rules' );
		$expect( ! isset( $conditional['og:description'] ) && ( $conditional['og:image'] ?? '' ) === $photo, 'A conditional category description keeps a public fallback image.' );
		update_post_meta( $photos['shop'], 'siteorigin_premium_meta', $rule );
		$limited = $visit( 'empty' );
		$expect( ! isset( $limited['og:image'] ) && ( $limited['og:description'] ?? '' ) === $summary, 'A thumbnail rule leaves public shop text alone.' );
		$limited = $visit( 'same' );
		$expect( ! isset( $limited['og:image'] ) && ( $limited['og:description'] ?? '' ) === $summary, 'A rule on an attachment follows it into explicit term selections.' );
		delete_post_meta( $photos['shop'], 'siteorigin_premium_meta' );
		update_post_meta( $photos['term'], 'siteorigin_premium_meta', $rule );
		$limited = $visit( 'photo' );
		$expect( ! isset( $limited['og:image'] ) && ( $limited['twitter:card'] ?? '' ) === 'summary', 'An independent term attachment keeps its own rule.' );
		delete_post_meta( $photos['term'], 'siteorigin_premium_meta' );
		$save( array( 'post_excerpt' => '[toggle_visibility]Opening hours[/toggle_visibility]' ) );
		$limited = $visit( 'more' );
		$expect( ! isset( $limited['og:description'] ) && ( $limited['og:image'] ?? '' ) === $photo, 'A conditional summary leaves the public photo alone.' );
	} finally {
		wp_set_current_user( $actor );
		$GLOBALS['wp_query']     = $current;
		$GLOBALS['wp_the_query'] = $main;
		remove_filter( 'woocommerce_open_graph_tags', $collect, PHP_INT_MAX );
		delete_post_meta( $shop, 'siteorigin_premium_meta' );
		delete_post_meta( $shop, '_thumbnail_id' );
		foreach ( $terms as $term ) {
			wp_delete_term( $term->term_id, $term->taxonomy );
		}
		foreach ( $photos as $photo_id ) {
			wp_delete_attachment( $photo_id, true );
		}
		$save( array( 'post_excerpt' => '' ) );
	}
};
