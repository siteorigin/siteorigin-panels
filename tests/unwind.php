<?php
/** Image format reads must never alter the saved copy or consume a native image. */
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Plugin;
use SiteOrigin\Panels\Portable;
use SiteOrigin\Panels\Unwind;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a disposable local WordPress installation.' );
}
$checks = 0;
$expect = static function ( $condition, $reason ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( $reason );
	}
	++$checks;
};
$id     = wp_insert_post(
	array(
		'post_type'   => 'post',
		'post_status' => 'draft',
		'post_title'  => 'Trail photo ' . wp_generate_uuid4(),
	),
	true
);
$expect( is_int( $id ) && $id > 0, 'Created an Image format post.' );
$earlier         = $GLOBALS['post'] ?? null;
$format          = 'image';
$terms           = static function ( $current, $object, $taxonomy ) use ( $id, &$format ) {
	return $id === $object && 'post_format' === $taxonomy ? array( (object) array( 'slug' => 'post-format-' . $format ) ) : $current;
};
$theme           = static function () {
	return 'siteorigin-unwind';
};
$path            = home_url( '/images/lighthouse.jpg' );
$widget          = '<a href="/coast/"><img src="' . esc_url( $path ) . '" alt="Lighthouse"></a><p>At the headland.</p>';
$data            = array(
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
			'content'     => $widget,
		),
	),
);
$classic         = Portable::layout( $data );
$layout          = serialize_block( Blocks::block( $data ) );
$native          = '<!-- wp:image {"caption":{},"id":711} --><figure><img src="/shore.jpg" alt="Shore"></figure><!-- /wp:image -->';
$post            = get_post( $id );
$GLOBALS['post'] = $post;
$pages           = static function ( $source ) use ( $post ) {
	$post->post_content = $source;
	return Unwind::pages( array( $source ), $post )[0];
};
add_filter( 'get_the_terms', $terms, 10, 3 );
add_filter( 'template', $theme );
try {
	$expect( false !== strpos( $classic, $path ), 'The generated copy contains the linked image.' );
	foreach ( array( $layout, $native . $layout, $layout . $native, '<!-- wp:group -->' . $layout . $native . $layout . '<!-- /wp:group -->' ) as $source ) {
		$read = $pages( $source );
		$expect( false === stripos( $read, '<img' ) || false !== strpos( $read, $native ), 'Only a native image can lead the post.' );
		$expect( substr_count( $read, '<img' ) === substr_count( $source, $native ), 'The active renderer owns each Layout image.' );
		$expect( $read === $pages( $source ), 'Two raw reads in the same loop agree.' );
		$expect( $source === Unwind::restore( $read ), 'An extension still receives every original byte.' );
		$body = Unwind::restore( str_replace( '<img src="/shore.jpg" alt="Shore">', '', $read ) );
		$expect( $body === str_replace( '<img src="/shore.jpg" alt="Shore">', '', $source ), 'The theme can remove the chosen image without affecting a sibling.' );
		$expect( $post->post_content === $source, 'The post source stays intact.' );
	}
	$changed = str_replace( $classic, str_replace( 'headland', 'harbour', $classic ), $layout );
	$expect( $changed !== $layout && $changed === $pages( $changed ), 'Keep fallback HTML edited by another tool.' );
	$broken = str_replace( '<!-- /wp:' . Editor::BLOCK . ' -->', '', $layout );
	$expect( $broken !== $layout && $broken === $pages( $broken ), 'Keep incomplete markup.' );
	$invalid = get_comment_delimited_block_content(
		Editor::BLOCK,
		array(
			'contentPreview' => $classic,
			'panelsData'     => 'missing',
		),
		$classic
	);
	$expect( $invalid === $pages( $invalid ), 'A damaged layout depends on its copy.' );
	$type     = WP_Block_Type_Registry::get_instance()->get_registered( Editor::BLOCK );
	$callback = $type->render_callback;
	try {
		$type->render_callback = null;
		$expect( $layout === $pages( $layout ), 'A disabled Layout renderer leaves the copy available.' );
	} finally {
		$type->render_callback = $callback;
	}
	$format = 'video';
	$expect( $layout === $pages( $layout ), 'An unrelated post format keeps its original content.' );
	$format = 'image';
	$expect( $classic === $pages( $classic ), 'Matching HTML by itself does not make a Classic page.' );
	update_post_meta( $id, 'panels_data', wp_slash( $data ) );
	$copy = $pages( $classic );
	$expect( false === stripos( $copy, '<img' ) && false !== strpos( $copy, 'At the headland.' ), 'Classic keeps the caption and defers the live picture.' );
	$expect( $classic === Unwind::restore( $copy ), 'A late Classic veto can still display the saved linked picture.' );
	$other           = clone $post;
	$other->ID       = 0;
	$GLOBALS['post'] = $other;
	$expect( $copy === Unwind::restore( $copy ), 'Only the same post can restore a picture.' );
	$GLOBALS['post'] = $post;
	$renderer        = array( Plugin::single(), 'generate_post_content' );
	$priority        = has_filter( 'the_content', $renderer );
	$expect( false !== $priority, 'Classic is active.' );
	remove_filter( 'the_content', $renderer, $priority );
	try {
		$expect( $classic === $pages( $classic ), 'With the Classic renderer switched off the theme owns the image.' );
	} finally {
		add_filter( 'the_content', $renderer, $priority );
	}
} finally {
	remove_filter( 'get_the_terms', $terms );
	remove_filter( 'template', $theme );
	$GLOBALS['post'] = $earlier;
	wp_delete_post( $id, true );
}
WP_CLI::success( $checks . ' Image format and saved copy checks.' );
