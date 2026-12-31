<?php
/** The theme may promote a native gallery, including one following a Layout. */
use SiteOrigin\Panels\BlockCopies;
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\ThemeGalleries;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a disposable local WordPress installation.' );
}
$checks = 0;
$expect = static function ( $ok, $message ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
$id     = wp_insert_post(
	array(
		'post_title'  => 'Pictures ' . wp_generate_uuid4(),
		'post_status' => 'draft',
		'post_type'   => 'post',
	)
);
$expect( $id > 0, 'Prepare post.' );
$post     = get_post( $id );
$theme    = 'siteorigin-corp';
$format   = 'gallery';
$template = static function () use ( &$theme ) {
	return $theme;
};
$terms    = static function ( $terms, $object, $taxonomy ) use ( $id, &$format ) {
	return $id === $object && 'post_format' === $taxonomy ? array( (object) array( 'slug' => 'post-format-' . $format ) ) : $terms;
};
add_filter( 'template', $template, 99 );
add_filter( 'get_the_terms', $terms, 10, 3 );
try {
	$layout = static function ( $text, $nested = false ) {
		$doc = array(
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
						'class' => 'WP_Widget_Text',
						'cell'  => 0,
						'grid'  => 0,
					),
					'text'        => $text,
				),
			),
		);
		return get_comment_delimited_block_content( Editor::BLOCK, array( 'panelsData' => $nested ? wp_json_encode( $doc ) : $doc ), '' );
	};
	$native = '<!-- wp:shortcode -->[gallery ids="58"]<!-- /wp:shortcode -->';
	$quote  = $layout( 'At sea [gallery ids="2,3"]' );
	$legacy = $layout( '岬 [gallery ids=5] [gallery ids=8]', true );
	$group  = '<!-- wp:group {"metadata":{"blockVisibility":false}} -->' . $quote . '<!-- /wp:group -->';
	$cases  = array(
		array( $native, array( 0 ) ),
		array( $quote, array() ),
		array( $group . $native, array( 1 ) ),
		array( $native . $legacy, array( 0 ) ),
		array( $native . $quote . $native . $legacy . $native, array( 0, 2, 5 ) ),
		array( $group . $legacy, array() ),
		array( $layout( '[[gallery ids=1]]' ) . $native, array( 1 ) ),
	);
	foreach ( array( 'siteorigin-corp', 'siteorigin-unwind', 'siteorigin-north', 'vantage' ) as $name ) {
		$theme = $name;
		foreach ( $cases as $pair ) {
			list( $source, $keys ) = $pair;
			$post->post_content    = $source;
			$count                 = substr_count( $source, '[gallery' );
			$items                 = range( 0, $count - 1 );
			$kept                  = ThemeGalleries::native( $items, $post );
			$expect( $keys === array_keys( $kept ) && $keys === array_values( $kept ), 'Keep native gallery positions on ' . $name );
			$read = ThemeGalleries::pages( array( $source ), $post )[0];
			$expect( parse_blocks( $read ) === parse_blocks( $source ), 'Attribute shielding preserves the exact decoded values.' );
			$expect( substr_count( $read, '[gallery' ) === count( $keys ), 'Raw template reads see only native galleries.' );
			$expect( $post->post_content === $source, 'The template has no write side effects.' );
		}
	}
	$post->post_content = '[gallery ids=7]' . $legacy . $native;
	$expect(
		array(
			3 => 'native',
			4 => 'block',
		) === ThemeGalleries::native(
			array(
				1 => 'one',
				2 => 'two',
				3 => 'native',
				4 => 'block',
			),
			$post
		),
		'Leave holes from earlier filters and keep appended native Gallery blocks.'
	);
	$pages = array( 'before', $legacy, $native, $quote . $native );
	$read  = ThemeGalleries::pages( $pages, $post );
	$expect( 'before' === $read[0] && $read[2] === $native && ! substr_count( $read[1], '[gallery' ) && 1 === substr_count( $read[3], '[gallery' ), 'Each page keeps its own featured shortcode.' );
	$format = 'video';
	$expect( $pages === ThemeGalleries::pages( $pages, $post ), 'Unrelated formats are untouched.' );
	$format = 'gallery';
	$theme  = 'twentytwentyfive';
	$expect( $pages === ThemeGalleries::pages( $pages, $post ), 'Another theme keeps its ordinary reads.' );
	$theme               = 'siteorigin-corp';
	$post->post_password = wp_generate_password();
	$expect( array() === ThemeGalleries::native( array( 'native' ), $post ), 'A password-protected post leaves the public gallery list empty.' );
	$example = $group . $legacy . $native;
	$encoded = ThemeGalleries::protect( $example );
	$expect( 1 === substr_count( $encoded, '[gallery' ) && false !== strpos( $encoded, $native ), 'Only the standalone shortcode remains visible to a theme after deactivation.' );
	$expect( parse_blocks( $encoded ) === parse_blocks( $example ) && ThemeGalleries::protect( $encoded ) === $encoded, 'JSON strings and nested objects round trip exactly.' );
	$neighbor = '<!-- wp:paragraph --><p>New text</p><!-- /wp:paragraph -->';
	$expect( ThemeGalleries::protect( $neighbor . $example, $example ) === $neighbor . $example, 'An unchanged historical block can keep its original bytes.' );
	$duplicate = ThemeGalleries::protect( $quote . $quote . $native, $quote );
	$expect( $duplicate === $quote . ThemeGalleries::protect( $quote ) . $native, 'A copy of a legacy block is a fresh write.' );
	$literal = $layout( '[gallery-list] [gallery_2020] [notgallery]' );
	$expect( $literal === ThemeGalleries::protect( $literal ), 'Leave unrelated shortcode names alone.' );
	$prepared = Blocks::sanitizeContent( $example );
	$expect( 1 === substr_count( $prepared, '[gallery' ) && false !== strpos( $prepared, $native ), 'The normalized copy leaves the native gallery in place.' );
	$read = parse_blocks( $prepared )[0]['innerBlocks'][0];
	$expect( '' === $read['innerHTML'] && 'At sea [gallery ids="2,3"]' === $read['attrs']['panelsData']['widgets'][0]['text'], 'Keep a hidden widget editable without a public copy.' );
	$copies = new BlockCopies( $example, false, false, null, $id );
	$expect( 1 === substr_count( $copies->html(), '[gallery' ) && false !== strpos( $copies->html(), $native ), 'Explicit refresh also protects settings of a hidden Layout.' );
	$expect( $copies->html() === ( new BlockCopies( $copies->html(), false, false, null, $id ) )->html(), 'Refreshing twice produces the same result.' );
} finally {
	remove_filter( 'get_the_terms', $terms, 10 );
	remove_filter( 'template', $template, 99 );
	wp_delete_post( $id, true );
}
WP_CLI::success( $checks . ' Gallery format checks passed.' );
