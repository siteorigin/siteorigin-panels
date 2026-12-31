<?php
/** Rehearse the WordPress Importer hooks on the same path as wp import. */
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Layout;
use SiteOrigin\Panels\LayoutImport;
use SiteOrigin\Panels\Translations;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a disposable local site as administrator.' );
}
$checks  = 0;
$expect  = static function ( $value, $label ) use ( &$checks ) {
	if ( ! $value ) {
		throw new RuntimeException( $label );
	}
	++$checks;
};
$block   = static function ( $layout ) {
	return serialize_block(
		array(
			'blockName'    => Editor::BLOCK,
			'attrs'        => array( 'panelsData' => $layout ),
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		)
	);
};
$ids     = array();
$insert  = static function ( $body ) use ( &$ids ) {
	$fields   = array(
		'import_id'    => get_the_ID() ?: 1,
		'post_title'   => 'An exported document',
		'post_content' => $body,
		'post_status'  => 'private',
		'post_type'    => 'page',
	);
	$original = $fields['import_id'];
	$fields   = wp_slash( apply_filters( 'wp_import_post_data_processed', $fields, array( 'post_id' => $original ) ) );
	$id       = wp_insert_post( $fields, true );
	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( $id->get_error_message() );
	}
	$ids[] = $id;
	do_action( 'wp_import_insert_post', $id, $original, $fields, array( 'post_id' => $original ) );
	return $id;
};
$leaf    = array(
	'grids'      => array(
		'岬' => array(
			'cells' => 1,
			'label' => 'A headland',
		),
	),
	'grid_cells' => array(
		'west' => array(
			'grid'   => '岬',
			'weight' => 1,
		),
	),
	'widgets'    => array(
		'first' => array(
			'text'        => 'Sea & sky',
			'panels_info' => array(
				'grid'  => '岬',
				'cell'  => 0,
				'class' => 'WP_Widget_Text',
			),
		),
		5       => array(
			'text' => 'Dunes',
			'info' => array(
				'grid'  => '岬',
				'cell'  => 0,
				'class' => 'WP_Widget_Text',
			),
		),
	),
	'extension'  => array( 'code' => '007' ),
);
$nested  = array(
	'grids'      => array( array( 'cells' => 1 ) ),
	'grid_cells' => array(
		array(
			'grid'   => 0,
			'weight' => 1,
		),
	),
	'widgets'    => array(
		array(
			'builder_id'  => 'sea-air',
			'panels_data' => $leaf,
			'panels_info' => array(
				'class' => 'SiteOrigin_Panels_Widgets_Layout',
				'grid'  => 0,
				'cell'  => 0,
			),
		),
	),
);
$before  = '<!-- wp:paragraph --><p>Begin here</p><!-- /wp:paragraph -->';
$after   = '<!-- wp:paragraph --><p>Then walk south</p><!-- /wp:paragraph -->';
$group   = '<!-- wp:group --><div class="wp-block-group">' . $block( $nested ) . '</div><!-- /wp:group -->';
$updates = 0;
$counter = static function ( $instance, $input, $old, $widget ) use ( &$updates ) {
	if ( $widget instanceof WP_Widget_Text && ! $old ) {
		++$updates;
	}
	return $instance;
};
add_filter( 'widget_update_callback', $counter, 100, 4 );
try {
	$plain = array(
		'post_content' => $before,
		'import_id'    => 3,
	);
	$expect( LayoutImport::start( $plain ) === $plain, 'A WordPress paragraph received layout state.' );
	$source  = $before . $group . $block( wp_json_encode( $leaf ) ) . $after;
	$context = LayoutImport::start(
		array(
			'import_id'    => 1,
			'post_content' => $source,
		)
	);
	$expect( ! LayoutImport::context( $context, $before ), 'The context applied to a different document.' );
	$expect( ! LayoutImport::context( $context + array( 'ID' => 99 ), $source ), 'The import context was used for an update.' );
	$expect(
		! LayoutImport::context(
			array(
				LayoutImport::FIELD => true,
				'import_id'         => 1,
			),
			$source
		),
		'A submitted flag could mark an ordinary save as an import.'
	);
	$id      = $insert( $source );
	$content = get_post_field( 'post_content', $id, 'raw' );
	$expect( get_post_status( $id ) === 'private' && ! metadata_exists( 'post', $id, LayoutImport::BACKUP ), 'An intact import was quarantined.' );
	$expect( strpos( $content, $before ) === 0 && substr( $content, -strlen( $after ) ) === $after, 'WordPress content surrounding an imported layout was lost.' );
	$nodes = parse_blocks( $content );
	$child = $nodes[1]['innerBlocks'][0]['attrs']['panelsData']['widgets'][0]['panels_data'];
	foreach ( array( $child, $nodes[2]['attrs']['panelsData'] ) as $doc ) {
		$expect( array_keys( $doc['grids'] ) === array( '岬' ) && array_keys( $doc['widgets'] ) === array( 'first', 5 ) && isset( $doc['grid_cells']['west'] ), 'Imported IDs or key order were lost.' );
		$expect( $doc['widgets'][5]['text'] === 'Dunes' && $doc['extension'] === $leaf['extension'], 'Widget contents or extension values changed.' );
	}
	$expect( $updates === 4, 'The importer should validate each new widget exactly once.' );
	$invalid                               = $leaf;
	$invalid['widgets'][5]['info']['cell'] = 7;
	$problem                               = $before . $block( $invalid ) . $block( $leaf ) . $after;
	$id                                    = $insert( $problem );
	$content                               = get_post_field( 'post_content', $id, 'raw' );
	$expect( get_post_status( $id ) === 'draft', 'An incomplete imported layout must remain a draft for review.' );
	$expect( strpos( $content, $before ) === 0 && substr( $content, -strlen( $after ) ) === $after, 'A damaged layout erased unrelated paragraphs.' );
	$nodes = parse_blocks( $content );
	$expect( $nodes[1]['attrs']['panelsData'] === Layout::emptyLayout() && $nodes[2]['attrs']['panelsData']['widgets'][5]['text'] === 'Dunes', 'A damaged layout erased a second valid Layout block.' );
	$backup = get_post_meta( $id, LayoutImport::BACKUP, true );
	$expect( $backup['content'] === $problem && count( $backup['issues'] ) === 1, 'Original block bytes are unavailable for review.' );
	$expect( is_protected_meta( LayoutImport::BACKUP, 'post' ), 'The private backup appeared in custom fields.' );
	Translations::single();
	$expect( ! in_array( LayoutImport::BACKUP, apply_filters( 'pll_copy_post_metas', array( LayoutImport::BACKUP ), false ), true ), 'Another language inherited a private backup.' );
} finally {
	remove_filter( 'widget_update_callback', $counter, 100 );
	foreach ( $ids as $page ) {
		wp_delete_post( $page, true );
	}
}
$media = require __DIR__ . '/access/imported-media.php';
$media( $expect, $insert, $block, $ids, $before, $after );
WP_CLI::success( "$checks WordPress import checks passed." );
