<?php
/** Unwind selects its featured video before rendering the page's blocks. */
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Portable;
use SiteOrigin\Panels\ThemeVideo;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a local test site.' );
}
$checks = 0;
$expect = static function ( $value, $note ) use ( &$checks ) {
	if ( ! $value ) {
		throw new RuntimeException( $note );
	}
	++$checks;
};
$prior  = $GLOBALS['post'] ?? null;
$actor  = get_current_user_id();
$id     = wp_insert_post(
	array(
		'post_type'   => 'post',
		'post_status' => 'publish',
		'post_title'  => 'Tidal pool ' . wp_generate_uuid4(),
	),
	true
);
$expect( is_int( $id ) && $id > 0, 'Prepare a temporary video post.' );
$template = 'siteorigin-unwind';
$format   = 'video';
$theme    = static function () use ( &$template ) {
	return $template;
};
$terms    = static function ( $result, $target, $name ) use ( $id, &$format ) {
	return $target === $id && $name === 'post_format' ? array( (object) array( 'slug' => 'post-format-' . $format ) ) : $result;
};
$pages    = static function ( $body ) use ( $id ) {
	$source               = get_post( $id );
	$source->post_content = $body;
	$GLOBALS['post']      = $source;
	return ThemeVideo::pages( array( 3 => $body ), $source )[3];
};
add_filter( 'template', $theme, PHP_INT_MAX );
add_filter( 'get_the_terms', $terms, PHP_INT_MAX, 3 );
try {
	$url     = home_url( '/walk-by-the-sea/' );
	$link    = '<a href="' . esc_url( $url ) . '">The tide tables</a>';
	$doc     = array(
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
					'id'    => 0,
				),
				'content'     => $link,
			),
		),
	);
	$block   = Blocks::block( $doc );
	$body    = serialize_block( $block );
	$empty   = get_comment_delimited_block_content( Editor::BLOCK, array( 'panelsData' => $doc ), '' );
	$encoded = get_comment_delimited_block_content( Editor::BLOCK, array( 'panelsData' => wp_json_encode( $doc, JSON_UNESCAPED_SLASHES ) ), '' );
	$native  = '<!-- wp:paragraph --><p>' . $url . ' </p><!-- /wp:paragraph -->';
	$expect( false !== strpos( $block['innerHTML'], $url ), 'The normal Layout has a clickable portable link.' );
	foreach ( array( $body, $empty, $encoded ) as $saved ) {
		$read = $pages( $saved );
		$expect( false === stripos( $read, 'http://' ) && false === stripos( $read, 'https://' ), 'Do not offer a Layout link to the theme video scanner.' );
		$expect( parse_blocks( $read )[0]['attrs'] === parse_blocks( $saved )[0]['attrs'], 'Preserve decoded settings and the original order.' );
		$expect( $pages( $read ) === $read, 'A second read preserves the request copy.' );
		$expect( $pages( $native . $saved ) === $native . $read && $pages( $saved . $native ) === $read . $native, 'Leave a matching native URL intact in either order.' );
		$expected = '<!-- wp:group -->' . $read . $native . $read . '<!-- /wp:group -->';
		$expect( $pages( '<!-- wp:group -->' . $saved . $native . $saved . '<!-- /wp:group -->' ) === $expected, 'Protect repeated nested Layouts independently.' );
		$expect( false !== strpos( do_blocks( str_replace( $url, '', $read ) ), 'href="' . $url . '"' ), 'Removing the featured URL from the read copy keeps the live link.' );
	}
	$fallback = parse_blocks( $pages( $body ) )[0]['innerHTML'];
	$expect( html_entity_decode( $fallback ) === html_entity_decode( $block['innerHTML'] ), 'The escaped saved link still works when a renderer disappears.' );
	$expect( $pages( $link . $native ) === $link . $native, 'Ordinary content remains independent.' );
	$manual = get_comment_delimited_block_content( Editor::BLOCK, $block['attrs'], $link );
	$expect( parse_blocks( $pages( $manual ) )[0]['innerHTML'] === $link, 'Do not change hand-edited content inside a block.' );
	$type    = WP_Block_Type_Registry::get_instance()->get_registered( Editor::BLOCK );
	$handler = $type->render_callback;
	try {
		$type->render_callback = null;
		$expect( $pages( $body ) === $body, 'An unavailable Layout leaves fallback handling to the theme.' );
	} finally {
		$type->render_callback = $handler;
	}
	$format = 'image';
	$expect( $pages( $body ) === $body, 'The Image format is independent.' );
	$format = 'video';
	$embed  = get_comment_delimited_block_content( 'core/embed', array( 'url' => $url ), '<div class="wp-block-embed__wrapper">' . "\n" . $url . "\n</div>" );
	foreach ( array( 'siteorigin-unwind', 'siteorigin-north', 'siteorigin-corp', 'vantage' ) as $template ) {
		foreach ( array( $body . $embed, $embed . $body ) as $order ) {
			$shown = $pages( $order );
			$expect( false !== strpos( $shown, $embed ), "$template keeps the native selection." );
			$expect( false !== strpos( do_blocks( str_replace( $url, '', $shown ) ), 'href="' . $url . '"' ), "$template may strip the native URL without removing a matching link." );
		}
	}
	$template = 'twentytwentyfive';
	$expect( $pages( $body ) === $body, 'A different theme leaves source links alone.' );
	$template = 'vantage';
	$vantage  = require __DIR__ . '/access/vantage.php';
	$vantage( $id, $body, $expect );
	$template = 'siteorigin-unwind';
	$classic  = Portable::layout( $doc );
	$expect( $pages( $classic ) === $classic, 'A matching HTML wrapper on its own is ordinary content.' );
	update_post_meta( $id, 'panels_data', wp_slash( $doc ) );
	$expect( $pages( $classic ) !== $classic && html_entity_decode( $pages( $classic ) ) === html_entity_decode( $classic ), 'A Classic copy has the same readable link.' );

	if ( function_exists( 'siteorigin_unwind_panels_get_panels_data' ) ) {
		$movie             = array(
			'host_type'   => 'self',
			'video'       => array( 'self_sources' => array( array( 'self_video_fallback' => home_url( '/shore.mp4' ) ) ) ),
			'panels_info' => array(
				'class' => 'SiteOrigin_Widget_Video_Widget',
				'grid'  => '0',
				'cell'  => '0',
				'id'    => 5,
			),
		);
		$doc['widgets'][5] = $movie;
		$lead              = static function ( $layout ) use ( $id ) {
			update_post_meta( $id, 'panels_data', wp_slash( $layout ) );
			return ThemeVideo::lead( $layout['widgets'][5] );
		};
		wp_set_current_user( 0 );
		$expect( $movie === $lead( $doc ), 'The public lead survives a preceding non-video widget and sparse positions.' );
		foreach ( array( 'grids', 'grid_cells', 'widgets' ) as $scope ) {
			$limited = $doc;
			if ( 'widgets' === $scope ) {
				$limited['widgets'][5]['panels_info']['style']['disable_logged_out'] = true;
			} else {
				$limited[ $scope ][0]['style']['disable_logged_out'] = true;
			}
			$expect( empty( $lead( $limited )['video']['self_sources'] ), "Honor $scope restrictions before the theme renders a player." );
		}
		$expect( $movie === $lead( $doc ), 'A later call can promote the public player again.' );
		wp_set_current_user( $actor );
	}
	$expect( '' === get_post_field( 'post_content', $id, 'raw' ), 'Theme reads never edit stored content.' );
} finally {
	wp_set_current_user( $actor );
	remove_filter( 'template', $theme, PHP_INT_MAX );
	remove_filter( 'get_the_terms', $terms, PHP_INT_MAX );
	$GLOBALS['post'] = $prior;
	wp_delete_post( $id, true );
}
WP_CLI::success( "$checks Video post format checks passed." );
