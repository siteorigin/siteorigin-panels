<?php
/** Historical hook names that third-party code can remove or invoke. */
use SiteOrigin\Panels\Compatibility;
use SiteOrigin\Panels\ImageSitemaps;
use SiteOrigin\Panels\Seo;

defined( 'ABSPATH' ) || exit;

/** Keep the original removable hook without forcing another plugin's disabled renderer back on. */
function siteorigin_yoast_opengraph_panels_disable( $content ) {
	if ( doing_action( 'wpseo_head' ) ) {
		add_filter( 'siteorigin_panels_filter_content_enabled', array( Seo::class, 'body' ), 90 );
	}
	return $content;
}

function siteorigin_yoast_sitemap_images_compat( $images, $post_id ) {
	return Seo::images( $images, $post_id );
}

function siteorigin_yoast_video_render_page_builder( $content, $vid, $post ) {
	return Seo::media( $content, $post );
}

function siteorigin_rank_math_sitemap( $content, $post_id ) {
	return ImageSitemaps::rankContent( $content, $post_id );
}

function siteorigin_panels_seopress_compat( $content, $context = null ) {
	return Seo::analysis( $content, $context );
}

function siteorigin_enqueue_seo_compat() {
	Compatibility::analysis();
}

function siteorigin_panels_load_aioseo_widgets( $sidebars = array() ) {
	if ( is_array( $sidebars ) ) {
		$list                      = (array) ( $sidebars['aio_pb_compat'] ?? array() );
		$sidebars['aio_pb_compat'] = array_values( array_unique( array_merge( $list, array( 'aioseo-breadcrumb-widget', 'aioseo-html-sitemap-widget' ) ) ) );
	}
	return $sidebars;
}
