<?php
/** Exercise the real REST and KSES paths for a newly authored Unwind Video post. */
use SiteOrigin\Panels\BlockCopies;
use SiteOrigin\Panels\BlockSave;
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Conversion;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Mirror;
use SiteOrigin\Panels\ThemeVideo;
use SiteOrigin\Panels\Unwind;
use SiteOrigin\Panels\UnwindLinks;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'development', 'local' ), true ) || is_multisite() || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Run on a disposable local single site.' );
}
$checks  = 0;
$expect  = static function ( $value, $message ) use ( &$checks ) {
	if ( ! $value ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
$owner   = get_current_user_id();
$account = wp_insert_user(
	array(
		'user_login' => 'film_' . wp_generate_uuid4(),
		'user_pass'  => wp_generate_password(),
		'role'       => 'author',
	)
);
$expect( is_int( $account ) && $account > 0, 'Create the local author.' );
$posts    = array();
$template = 'siteorigin-unwind';
$theme    = static function () use ( &$template ) {
	return $template;
};
$path     = home_url( '/coastal-walk/' );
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
				'id'    => 2,
				'class' => 'WP_Widget_Custom_HTML',
				'grid'  => 0,
				'cell'  => 0,
			),
			'content'     => '<a href="' . $path . '">Trail guide</a>',
		),
	),
);
$native   = '<!-- wp:paragraph --><p>Meet at sunrise</p><!-- /wp:paragraph -->';
$layout   = get_comment_delimited_block_content( Editor::BLOCK, array( 'panelsData' => $doc ), '' );
$write    = static function ( array $fields, int $target = 0 ) use ( $expect, &$posts ) {
	$request = new WP_REST_Request( 'POST', '/wp/v2/posts' . ( $target ? '/' . $target : '' ) );
	$request->set_body_params( $fields );
	$response = rest_do_request( $request );
	$payload  = $response->get_data();
	$expect( $response->get_status() === ( $target ? 200 : 201 ) && ! empty( $payload['id'] ), 'Save the video post. ' . ( $payload['message'] ?? '' ) );
	$id           = $payload['id'];
	$posts[ $id ] = true;
	return $id;
};
$check    = static function ( $raw, $name ) use ( $expect, $path ) {
	$expect( false === stripos( $raw, 'http://' ) && false === stripos( $raw, 'https://' ), "Keep the theme out of $name settings and links." );
	$blocks = parse_blocks( $raw );
	$block  = $blocks[0] ?? array();
	$expect( Editor::BLOCK === ( $block['blockName'] ?? '' ), "Read the $name Layout." );
	$expect( $block['innerHTML'] === ( $block['attrs']['contentPreview'] ?? null ), "Match the $name fallback to its editor copy." );
	$expect( false !== strpos( html_entity_decode( $block['innerHTML'] ), 'href="' . $path . '"' ), "The $name destination is available without a renderer." );
	$expect( false !== strpos( $block['attrs']['panelsData']['widgets'][0]['content'] ?? '', $path ), "Keep the $name widget's own value." );
	$expect( false !== strpos( do_blocks( $raw ), 'href="' . $path . '"' ), "Live $name links render normally." );
	$expect( ThemeVideo::settings( $raw ) === $raw, "Repeated protection is stable for $name." );
};
add_filter( 'template', $theme, PHP_INT_MAX );
try {
	$expect( 'video' === Unwind::copyFormat( 0, 'video', 'post' ) && '' === Unwind::copyFormat( 0, 'video', 'page' ), 'Only a Video format post uses the Unwind video convention.' );
	$expect( $path === html_entity_decode( ThemeVideo::addresses( $path ) ), 'Decode the original plain address.' );
	foreach ( array( $owner, $account ) as $writer ) {
		wp_set_current_user( $writer );
		$who = $writer === $owner ? 'administrator' : 'author';
		if ( $account === $writer ) {
			$expect( ! current_user_can( 'unfiltered_html' ), 'Test WordPress HTML filtering.' );
		}
		$id = $write(
			array(
				'title'   => 'Coastal reel',
				'format'  => 'video',
				'status'  => 'draft',
				'content' => $layout,
			)
		);
		$expect( get_post_format( $id ) === 'video', 'REST assigned the format at creation.' );
		$raw = get_post_field( 'post_content', $id, 'raw' );
		$check( $raw, $who );
		$write( array( 'content' => $native . $raw ), $id );
		$expect( get_post_field( 'post_content', $id, 'raw' ) === $native . $raw, 'A sibling edit leaves the Layout untouched.' );
		$write( array( 'title' => 'Coast at dusk' ), $id );
		$expect( get_post_field( 'post_content', $id, 'raw' ) === $native . $raw, 'A title edit leaves the Layout untouched.' );
		$classic = new Mirror( $doc );
		$expect( false === strpos( $classic->html( $id ), $path ) && false !== strpos( html_entity_decode( $classic->html( $id ) ), $path ), 'Preserve the Classic destination during refresh.' );
		$expect( false !== strpos( $classic->html(), $path ), 'Do not reuse encoded output on other documents.' );
		$converted = UnwindLinks::serialize( Blocks::block( $doc ), $id );
		$check( $converted, 'converted ' . $who );
		$old    = serialize_block( Blocks::block( $doc ) );
		$edited = ( new BlockSave( null, null, 'video' ) )->content( $old . $native, $old, false, '', false, $id );
		$expect( $edited === $old . $native, 'Keep imported bytes when the Layout was not edited.' );
		$refreshed = ( new BlockCopies( $old, false, false, null, $id ) )->html();
		$check( $refreshed, 'refreshed ' . $who );
		$expect( ( new BlockCopies( $refreshed, false, false, null, $id ) )->html() === $refreshed, 'An explicit review is repeatable.' );
		$hidden = '<!-- wp:group {"metadata":{"blockVisibility":false}} -->' . $layout . '<!-- /wp:group -->';
		$inside = ( new BlockCopies( $hidden, false, false, null, $id ) )->html();
		$expect( false === strpos( $inside, $path ) && '' === parse_blocks( $inside )[0]['innerBlocks'][0]['innerHTML'], 'A hidden Group has no raw player URL or fallback.' );
		$expect( false !== strpos( parse_blocks( $inside )[0]['innerBlocks'][0]['attrs']['panelsData']['widgets'][0]['content'], $path ), 'The editor keeps the original hidden selection.' );
		$plan = Conversion::describe( $id );
		$expect( ! is_wp_error( $plan ) && isset( $plan['choices']['refresh'] ), 'A saved post can be reviewed.' );
		$version = Documents::reviewVersion( $id );
		foreach ( array( 'siteorigin-north', 'siteorigin-corp', 'vantage' ) as $template ) {
			$check( UnwindLinks::serialize( Blocks::block( $doc ), $id ), $template );
		}
		$template = 'twentytwentyfive';
		$expect( false !== strpos( UnwindLinks::serialize( Blocks::block( $doc ), $id ), $path ), 'Other themes leave normal links alone.' );
		$expect( $version !== Documents::reviewVersion( $id ), 'Template changes can alter the reviewed copy.' );
		$rejected = Conversion::run( $id, 'refresh', true, $plan['token'] );
		$expect( is_wp_error( $rejected ) && 'so_conversion_stale' === $rejected->get_error_code(), 'Ask for a fresh review after changing templates.' );
		$template = 'siteorigin-unwind';
		set_post_format( $id, 'image' );
		$rejected = Conversion::run( $id, 'refresh', true, $plan['token'] );
		$expect( is_wp_error( $rejected ) && 'so_conversion_stale' === $rejected->get_error_code(), 'Ask for a fresh review after changing formats.' );
		$expect( $native . $raw === get_post_field( 'post_content', $id, 'raw' ), 'Rejected reviews preserve the body.' );
	}
} finally {
	wp_set_current_user( $owner );
	remove_filter( 'template', $theme, PHP_INT_MAX );
	foreach ( array_keys( $posts ) as $id ) {
		wp_delete_post( $id, true );
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( $account );
}
WP_CLI::success( "$checks Video copy checks passed." );
