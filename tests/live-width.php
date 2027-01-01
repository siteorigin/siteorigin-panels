<?php
/** Verify that only the post's own block template can constrain the Live Editor. */
use SiteOrigin\Panels\LiveEditor;
use SiteOrigin\Panels\Routes;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'development', 'local' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Run on a local site with an administrator.' );
}
if ( ! function_exists( 'wp_is_block_theme' ) || ! wp_is_block_theme() ) {
	if ( LiveEditor::postLayout( 0 ) !== '' ) {
		throw new RuntimeException( 'A non-post preview inherited a constraint.' );
	}
	WP_CLI::success( 'No block template on this site.' );
	return;
}

$id = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_status' => 'draft',
		'post_title'  => 'Post content width',
	),
	true
);
if ( is_wp_error( $id ) ) {
	throw new RuntimeException( $id->get_error_message() );
}

$content = '';
$lookups = 0;
$lookup  = static function ( $templates, $query, $type ) use ( &$content, &$lookups ) {
	if ( $type !== 'wp_template' || ! in_array( 'page', $query['slug__in'] ?? array(), true ) ) {
		return $templates;
	}
	++$lookups;
	$match          = new WP_Block_Template();
	$match->slug    = 'page';
	$match->source  = 'theme';
	$match->content = $content;
	$wide           = clone $match;
	$wide->slug     = 'full-canvas';
	$wide->content  = '<!-- wp:post-content /-->';
	return in_array( $wide->slug, $query['slug__in'], true ) ? array( $match, $wide ) : array( $match );
};
add_filter( 'pre_get_block_templates', $lookup, 10, 3 );
try {
	$request = array(
		'postId'     => $id,
		'panelsData' => array(
			'grids'      => array( array( 'cells' => 1 ) ),
			'grid_cells' => array(
				array(
					'grid'   => 0,
					'weight' => 1,
				),
			),
			'widgets'    => array(),
		),
	);
	$regular = Routes::preview( $request );
	if ( isset( $regular['postLayout'] ) || $lookups !== 0 ) {
		throw new RuntimeException( 'Inline previews must not resolve a template.' );
	}
	$content = '<!-- wp:group --><!-- wp:post-content {"align":"full","layout":{"type":"constrained"}} /--><!-- /wp:group -->';
	$live    = Routes::preview( $request + array( 'postLayout' => true ) );
	if ( 'padded' !== $live['postLayout'] || $regular['html'] !== $live['html'] || $regular['css'] !== $live['css'] ) {
		throw new RuntimeException( 'Theme sizing belongs outside the editable layout.' );
	}

	update_post_meta( $id, '_wp_page_template', 'full-canvas' );
	if ( LiveEditor::postLayout( $id ) !== '' ) {
		throw new RuntimeException( 'A custom full-width template should win over the default page template.' );
	}
	delete_post_meta( $id, '_wp_page_template' );
	$content = '<!-- wp:post-content {"layout":{"type":"constrained"}} /-->';
	if ( 'constrained' !== LiveEditor::postLayout( $id ) ) {
		throw new RuntimeException( 'A standard post layout should use the global content size.' );
	}
	$content = '<!-- wp:query -->' . $content . '<!-- /wp:query -->';
	if ( '' !== LiveEditor::postLayout( $id ) ) {
		throw new RuntimeException( 'A post inside a query cannot determine page width.' );
	}
	$content = '<!-- wp:post-content {"layout":{"type":"constrained","contentSize":"1100px"}} /-->';
	if ( '' !== LiveEditor::postLayout( $id ) ) {
		throw new RuntimeException( 'An explicit size should never be replaced with the global size.' );
	}
} finally {
	remove_filter( 'pre_get_block_templates', $lookup, 10 );
	wp_delete_post( $id, true );
}
WP_CLI::success( 'Live Editor respects the current post template and keeps its markup intact.' );
