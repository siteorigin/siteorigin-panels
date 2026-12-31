<?php
/** Yoast finds the first image from post content independently of the sitemap. */
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Seo;
use SiteOrigin\Widgets\Indexing;

return static function ( callable $expect, callable $make, array $doc, int $classic ) {
	$reader = new WPSEO_Content_Images();
	$first  = home_url( '/coast.png' );
	$expect( array( $first ) === $reader->get_images( $classic ), 'Yoast missed the image on an untouched Classic page.' );
	$layout = get_comment_delimited_block_content( Editor::BLOCK, array( 'panelsData' => $doc ), '' );
	$native = '<!-- wp:image --><figure class="wp-block-image"><img src="' . esc_url( home_url( '/native.png' ) ) . '" alt="Tide"></figure><!-- /wp:image -->';
	$photos = array( $first );
	$widget = '';
	if ( is_callable( array( Indexing::class, 'content' ) ) ) {
		$photos[] = home_url( '/button-bay.png' );
		$widget   = get_comment_delimited_block_content(
			'sowb/siteorigin-widget-image-widget',
			array(
				'widgetClass' => 'SiteOrigin_Widget_Image_Widget',
				'widgetData'  => array( 'image_fallback' => $photos[1] ),
			),
			''
		);
	}
	$photos[] = home_url( '/native.png' );
	$group    = '<!-- wp:group --><div class="wp-block-group">' . $layout . $widget . $native . '</div><!-- /wp:group -->';
	$legacy   = static function ( $content ) use ( $group ) {
		$content['post_content'] = wp_slash( $group );
		return $content;
	};
	add_filter( 'wp_insert_post_data', $legacy, 999 );
	try {
		$mixed = $make( 'Previous editor' );
	} finally {
		remove_filter( 'wp_insert_post_data', $legacy, 999 );
	}
	$post = get_post( $mixed );
	$expect( $group === $post->post_content, 'The self-closing original was rewritten before indexing.' );
	$before = Documents::read( $mixed );
	$expect( $reader->get_images( $mixed ) === $photos, 'Index the saved Layout, independent widget and native image in reading order.' );
	$expect( $reader->get_images( $mixed, $post ) === $photos, 'Repeat the lookup with the post already loaded.' );
	$expect( $before === Documents::read( $mixed ), 'First-image discovery should not prepare or resave a page.' );
	$expect( 'Prior result' === Seo::yoastContent( 'Prior result', $post ), 'Preserve another provider’s content replacement.' );
	$expect( $group === Seo::yoastContent( $group, 0 ), 'Never infer the source from another post.' );
	$expect( $group === Seo::yoastContent( $group, $classic ), 'The input must match the post selected by Yoast.' );
};
