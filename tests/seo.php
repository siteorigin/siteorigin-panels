<?php
/** Run once per SEO plugin site and once without an SEO plugin. */
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Compatibility;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Html;
use SiteOrigin\Panels\Plugin;
use SiteOrigin\Panels\Routes;
use SiteOrigin\Panels\Seo;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Run on an isolated local site as administrator.' );
}
$checks   = 0;
$expect   = static function ( $condition, $details ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( $details );
	}
	++$checks;
};
$provider = Compatibility::seo();
$ids      = array();
$make     = static function ( $body, $settings = array() ) use ( &$ids ) {
	$id = wp_insert_post(
		wp_slash(
			$settings + array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Sitemap imagery and headings',
				'post_content' => $body,
			)
		),
		true
	);
	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( $id->get_error_message() );
	}
	$ids[] = $id;
	return $id;
};
$owner    = get_current_user_id();
$oldPost  = $GLOBALS['post'] ?? null;
$oldFlag  = $GLOBALS['SITEORIGIN_PANELS_PREVIEW_RENDER'] ?? null;
$doc      = array(
	'grids'      => array( array( 'cells' => 1 ) ),
	'grid_cells' => array(
		array(
			'grid'   => 0,
			'weight' => 1,
		),
	),
	'widgets'    => array(
		array(
			'panels_info' => array(
				'class' => 'WP_Widget_Custom_HTML',
				'grid'  => 0,
				'cell'  => 0,
			),
			'content'     => '<h2>Cliff walk</h2><p>Watch for sugarbirds and gannets.</p><img src="' . esc_url( home_url( '/coast.png' ) ) . '" alt="Fynbos"><img src="' . esc_url( home_url( '/coast.png' ) ) . '" alt="Fynbos">',
		),
		array(
			'panels_info' => array(
				'class' => 'WP_Widget_Text',
				'grid'  => 0,
				'cell'  => 0,
			),
			'text'        => 'Choose the northern path.',
		),
	),
);
$request  = static function ( $id, $layouts ) {
	$query = new WP_REST_Request( 'POST', '/' . Routes::API . '/analysis' );
	$query->set_body_params(
		array(
			'postId'  => $id,
			'layouts' => $layouts,
		)
	);
	return rest_do_request( $query );
};
try {
	$classic = $make( 'Old copy before editing.' );
	$locked  = $make( 'Password page', array( 'post_password' => 'private' ) );
	$plain   = $make( 'A different page' );
	$nested  = $make( '<!-- wp:group --><div class="wp-block-group"><!-- wp:paragraph --><p>Sea birds</p><!-- /wp:paragraph -->' . serialize_block( Blocks::block( $doc ) ) . '</div><!-- /wp:group -->' );
	update_post_meta( $classic, 'panels_data', wp_slash( $doc ) );
	update_post_meta( $locked, 'panels_data', wp_slash( $doc ) );
	$before                                      = Documents::read( $classic );
	$GLOBALS['post']                             = get_post( $plain );
	$GLOBALS['SITEORIGIN_PANELS_PREVIEW_RENDER'] = 'prior';
	$calls                                       = 0;
	$counter                                     = static function ( $show ) use ( &$calls ) {
		++$calls;
		return $show;
	};
	add_filter( 'siteorigin_panels_output_widget', $counter );
	$items = $request( $classic, array( $doc, $doc ) );
	$expect( $items->get_status() === 200 && count( $items->get_data()['items'] ) === 2 && ! $calls, 'Analyzing unsaved content ran a widget.' );
	$expect( strpos( $items->get_data()['items'][0], 'Cliff walk' ) !== false, 'Static text missing from analysis.' );
	$expect( $request( $classic, array( $doc, array() ) )->get_status() === 400, 'Partial analysis batch accepted.' );
	$expect( $request( $classic, array_fill( 0, 21, $doc ) )->get_status() === 400, 'Oversized analysis batch accepted.' );
	wp_set_current_user( 0 );
	$expect( $request( $classic, array( $doc ) )->get_status() === 401, 'Anonymous editor request accepted.' );
	wp_set_current_user( $owner );
	$expect( Seo::media( 'No change', $plain ) === 'No change' && Seo::media( 'Locked', $locked ) === 'Locked', 'Ordinary or protected media was replaced.' );
	$expect( ! Seo::images( array(), $locked ) && Seo::analysis( 'No change', $locked ) === 'No change', 'Protected text was analyzed.' );
	$report = Seo::analysis( 'Original', get_post( $nested ) );
	$expect( strpos( $report, 'Sea birds' ) !== false && strpos( $report, 'Cliff walk' ) !== false && ! $calls, 'Nested Gutenberg analysis lost a sibling or ran a widget.' );
	$expect( strpos( $report, 'so-content' ) === false && strpos( $report, 'alt="Fynbos"' ) !== false, 'Analysis should omit grid wrappers but keep image descriptions.' );
	$stored = get_post_field( 'post_content', $classic, 'raw' );
	$expect( false !== strpos( Seo::yoastContent( $stored, get_post( $classic ) ), 'alt="Fynbos"' ) && ! $calls, 'Content image discovery should use the public copy without running live widgets.' );
	$expect( Seo::yoastContent( 'Password page', $locked ) === 'Password page', 'The public image scan must leave a password page alone.' );
	$expect( Seo::yoastContent( $stored ) === $stored && Seo::yoastContent( 'Plugin replacement', $classic ) === 'Plugin replacement', 'Image lookup requires the exact post and its saved content.' );
	$draft = $make( 'Draft guide', array( 'post_status' => 'draft' ) );
	update_post_meta( $draft, 'panels_data', wp_slash( $doc ) );
	$expect( 'Draft guide' === Seo::yoastContent( 'Draft guide', $draft ), 'An editor session must not expand a draft into shared metadata.' );
	$beforeStyles  = wp_styles()->queue;
	$beforeScripts = wp_scripts()->queue;
	$expect( strpos( Seo::media( '', $classic ), 'Choose the northern path' ) !== false && $calls === 2, 'Media indexing did not render exactly the saved widgets.' );
	$expect( get_the_ID() === $plain && $GLOBALS['SITEORIGIN_PANELS_PREVIEW_RENDER'] === 'prior', 'An indexing pass changed another post’s context.' );
	$expect( $beforeStyles === wp_styles()->queue && $beforeScripts === wp_scripts()->queue, 'Indexing added page assets to the global queue.' );
	remove_filter( 'siteorigin_panels_output_widget', $counter );
	$context = require __DIR__ . '/access/index-context.php';
	$context( $expect, get_post( $classic ), get_post( $nested ) );
	$images = Seo::images( array(), $classic );
	$expect( count( $images ) === 1 && $images[0]['src'] === home_url( '/coast.png' ), 'Repeated image URLs were indexed twice.' );
	$expect( Seo::images( $images, $classic ) === $images, 'An existing sitemap image was duplicated.' );
	$expect( Seo::images( array(), $nested ) === $images, 'Layout block and classic media did not agree.' );
	if ( is_callable( array( \SiteOrigin\Widgets\Indexing::class, 'withoutWidgets' ) ) ) {
		$historical = get_comment_delimited_block_content(
			'sowb/siteorigin-widget-image-widget',
			array(
				'widgetClass' => 'SiteOrigin_Widget_Image_Widget',
				'widgetData'  => array( 'image' => 0 ),
				'sowVersion'  => 2,
			),
			'<img src="' . esc_url( home_url( '/formerly-visible.jpg' ) ) . '" alt="">'
		);
		$sibling    = '<!-- wp:image --><figure class="wp-block-image"><img src="' . esc_url( home_url( '/from-core.jpg' ) ) . '" alt=""></figure><!-- /wp:image -->';
		$append     = static function ( $fields ) use ( $historical, $sibling ) {
			$fields['post_content'] .= wp_slash( $historical . $sibling );
			return $fields;
		};
		add_filter( 'wp_insert_post_data', $append, 999 );
		try {
			$mixed = $make( serialize_block( Blocks::block( $doc ) ) );
		} finally {
			remove_filter( 'wp_insert_post_data', $append, 999 );
		}
		$stored = get_post_field( 'post_content', $mixed, 'raw' );
		$expect( strpos( $stored, 'formerly-visible.jpg' ) !== false, 'The mixed fixture lost its stored widget alternative.' );
		$urls = array_column( Seo::images( array(), $mixed ), 'src' );
		$expect( $urls === array( home_url( '/coast.png' ), home_url( '/from-core.jpg' ) ), 'An old widget fallback leaked into the Layout sitemap pass or a core image went missing.' );
		$expect( get_post_field( 'post_content', $mixed, 'raw' ) === $stored, 'Building the sitemap wrote to the mixed page.' );
	}
	if ( $provider['yoast'] ) {
		$firstImage = require __DIR__ . '/access/yoast-content.php';
		$firstImage( $expect, $make, $doc, $classic );
		$source     = static function ( $url, $post ) use ( $classic ) {
			return $post->ID === $classic ? home_url( '/coast-large.png' ) : $url;
		};
		$descriptor = static function ( $item, $post ) {
			$item['title'] = $post->post_title;
			return $item;
		};
		add_filter( 'wpseo_xml_sitemap_img_src', $source, 20, 2 );
		add_filter( 'wpseo_xml_sitemap_img', $descriptor, 20, 2 );
		$parser = new WPSEO_Sitemap_Image_Parser();
		$result = $parser->get_images( get_post( $classic ) );
		$expect( count( $result ) === 1 && $result[0]['src'] === home_url( '/coast-large.png' ) && $result[0]['title'] === get_the_title( $classic ), 'Yoast did not see both its source and image filters.' );
		remove_filter( 'wpseo_xml_sitemap_img', $descriptor, 20 );
		remove_filter( 'wpseo_xml_sitemap_img_src', $source, 20 );
		add_filter( 'wpseo_xml_sitemap_img', '__return_false', 99 );
		$expect( ! $parser->get_images( get_post( $classic ) ), 'A removed image reappeared in the provider output.' );
		remove_filter( 'wpseo_xml_sitemap_img', '__return_false', 99 );
		$expect( strpos( apply_filters( 'wpseo_video_index_content', '', array(), get_post( $classic ) ), 'Cliff walk' ) !== false, 'The video indexing hook missed the layout.' );
		$open_graph = is_callable( array( 'WPSEO_Options', 'get' ) ) && WPSEO_Options::get( 'opengraph' );
		$expect( has_filter( 'the_content', 'siteorigin_yoast_opengraph_panels_disable' ) === ( $open_graph ? 1 : false ), 'Yoast content callback was registered in the wrong context.' );
		$expect( 'Original' === siteorigin_yoast_opengraph_panels_disable( 'Original' ), 'Direct callback changed the excerpt.' );
		// Exercise the nested head context without running the provider’s outbound services.
		$head                               = $GLOBALS['wp_filter']['wpseo_head'] ?? null;
		$GLOBALS['wp_filter']['wpseo_head'] = new WP_Hook();
		$GLOBALS['post']                    = get_post( $classic );
		$excerpt                            = '';
		add_action(
			'wpseo_head',
			static function () use ( &$excerpt ) {
				$excerpt = apply_filters( 'the_content', 'Simple excerpt' );
			}
		);
		do_action( 'wpseo_head' );
		$GLOBALS['wp_filter']['wpseo_head'] = $head;
		$expect( strpos( $excerpt, $open_graph ? 'Simple excerpt' : 'Cliff walk' ) !== false && strpos( apply_filters( 'the_content', 'Original' ), 'Cliff walk' ) !== false, 'Open Graph handling affected the real body.' );
		$expect( ! apply_filters( 'siteorigin_panels_filter_content_enabled', false, $GLOBALS['post'] ), 'Open Graph handling enabled another disabled renderer.' );
	}
	if ( $provider['rankMath'] ) {
		$parser = new RankMath\Sitemap\Image_Parser();
		$result = $parser->get_images( get_post( $classic ) );
		$expect( in_array( home_url( '/coast.png' ), array_column( $result, 'src' ), true ), 'Rank Math did not see the image supplied only by the classic layout.' );
		$expect( apply_filters( 'rank_math/sitemap/content_before_parse_html_images', 'Normal page', $plain ) === 'Normal page', 'Rank Math changed a normal page.' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- External API.
	}
	if ( $provider['aioseo'] ) {
		$registry = Editor::widgets();
		$expect( isset( $registry['AIOSEO\Plugin\Common\Breadcrumbs\Widget'] ) && isset( $registry['AIOSEO\Plugin\Common\Sitemap\Html\Widget'] ), 'Legacy AIOSEO widgets missing from the catalog.' );
		$expect( is_active_widget( false, false, 'aioseo-breadcrumb-widget' ) && is_active_widget( false, false, 'aioseo-html-sitemap-widget' ), 'AIOSEO did not detect both virtual widget registrations.' );
	}
	if ( $provider['seopress'] ) {
		$words = apply_filters( 'seopress_content_analysis_word_count_content', '', get_post( $classic ) );
		$expect( $words === apply_filters( 'seopress_dom_analysis_get_post_content', '', $classic ), 'SEOPress legacy and current analysis disagree.' );
		$service = new SEOPress\Services\ContentAnalysis\GetContent();
		$expect( ! empty( $service->getMatches( $words, array( 'sugarbirds' ) ) ), 'SEOPress did not find the text-only keyword.' );
	}
	$sharing = require __DIR__ . '/access/sharing.php';
	$sharing( $doc, $make, $expect );
	$expect( $before === Documents::read( $classic ), 'Indexing touched the saved document.' );
	WP_CLI::success( "$checks SEO and analysis checks passed. Active integrations " . ( implode( ', ', array_keys( array_filter( $provider ) ) ) ?: 'none' ) . '.' );
} finally {
	wp_set_current_user( $owner );
	$GLOBALS['post']                             = $oldPost;
	$GLOBALS['SITEORIGIN_PANELS_PREVIEW_RENDER'] = $oldFlag;
	foreach ( $ids as $id ) {
		wp_delete_post( $id, true );
	}
}
