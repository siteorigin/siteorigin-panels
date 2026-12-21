<?php
/** End-to-end contract for the WordPress API, including refusal and rollback. */
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Editor;

if ( ! defined( 'WP_CLI' ) || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a local administrator test account.' );
}
if ( ! function_exists( 'wp_get_ability' ) ) {
	WP_CLI::log( 'This version of WordPress does not include the Abilities API.' );
	return;
}
$id      = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_title'  => 'Layout API test',
		'post_status' => 'draft',
	)
);
$read    = wp_get_ability( 'siteorigin-panels/layout-get' );
$write   = wp_get_ability( 'siteorigin-panels/layout-update' );
$count   = 0;
$expect  = static function ( $test, $label ) use ( &$count ) {
	if ( ! $test ) {
		throw new RuntimeException( $label );
	}
	++$count;
};
$example = array(
	'grids'      => array( array( 'cells' => 1 ) ),
	'grid_cells' => array(
		array(
			'grid'   => 0,
			'weight' => 1,
		),
	),
	'widgets'    => array(
		array(
			'text'        => 'First',
			'panels_info' => array(
				'class'     => 'WP_Widget_Text',
				'grid'      => 0,
				'cell'      => 0,
				'widget_id' => 'first',
			),
		),
		array(
			'text'        => 'Second',
			'panels_info' => array(
				'class'     => 'WP_Widget_Text',
				'grid'      => 0,
				'cell'      => 0,
				'widget_id' => 'second',
			),
		),
	),
);
$owner   = get_current_user_id();
$payload = array( 'post_id' => $id );
$log     = array();
$before  = static function ( $ok, $value, $target, $storage, $index ) use ( &$log ) {
	$log[] = array( $value, $target, $storage, $index );
	return $ok;
};
try {
	$expect( $read && $write, 'Both layout abilities registered' );
	$expect( $read->execute( $payload )['source'] === 'none', 'New post has no layout' );
	$route = new WP_REST_Request( 'GET', '/siteorigin-panels/v1/layouts/' . $id );
	$expect( rest_do_request( $route )->get_data()['source'] === 'none', 'Read-only REST route' );
	add_filter( 'siteorigin_panels_layout_update_pre_write', $before, 10, 5 );
	$first = $write->execute(
		$payload + array(
			'panels_data' => $example,
			'block_index' => null,
		)
	);
	$expect( ! is_wp_error( $first ) && $first['updated'] && $first['source'] === 'meta', 'Create a classic layout' );
	$stored = get_post_meta( $id, 'panels_data', true );
	$expect( $log === array( array( $stored, $id, 'meta', null ) ), 'One pre-write event for the stored document' );
	$partial               = $example;
	$partial['widgets'][1] = 'Unreadable';
	$declined              = $write->execute( $payload + array( 'panels_data' => $partial ) );
	$expect( ! $declined['updated'] && get_post_meta( $id, 'panels_data', true ) === $stored && count( $log ) === 1, 'Partial widget list must not erase an existing widget.' );
	$data                       = $read->execute( $payload )['layouts'][0]['panels_data'];
	$data['widgets'][1]['text'] = 'A changed second widget';
	$edit                       = $write->execute( $payload + array( 'panels_data' => $data ) );
	$after                      = get_post_meta( $id, 'panels_data', true );
	$expect( ! is_wp_error( $edit ) && $edit['updated'] && $stored['widgets'][0] === $after['widgets'][0], 'Unmodified neighbors were kept' );
	$expect( $after['widgets'][1]['text'] === 'A changed second widget', 'Changed widget saved' );
	add_filter( 'siteorigin_panels_layout_update_pre_write', '__return_false' );
	$stop = $write->execute( $payload + array( 'panels_data' => $example ) );
	remove_filter( 'siteorigin_panels_layout_update_pre_write', '__return_false' );
	$expect( is_wp_error( $stop ) && $stop->get_error_code() === 'siteorigin_panels_layout_update_aborted', 'Pre-write veto' );
	$expect( $after === get_post_meta( $id, 'panels_data', true ), 'Veto leaves data intact' );
	$broken                                      = $example;
	$broken['widgets'][0]['panels_info']['grid'] = 4;
	$declined                                    = $write->execute( $payload + array( 'panels_data' => $broken ) );
	$expect( ! $declined['updated'] && $after === get_post_meta( $id, 'panels_data', true ), 'Invalid reference declined' );
	$block   = serialize_block( Blocks::block( $example ) );
	$between = "\n<!-- wp:paragraph --><p>Keep this paragraph.</p><!-- /wp:paragraph -->\n";
	wp_update_post(
		wp_slash(
			array(
				'ID'           => $id,
				'post_content' => $block . $between . $block,
			)
		)
	);
	$expect( $read->execute( $payload )['source'] === 'mixed', 'Mixed storage' );
	delete_post_meta( $id, 'panels_data' );
	$entries = $read->execute( $payload )['layouts'];
	$expect( count( $entries ) === 2 && $entries[1]['block_index'] === 1, 'Qualifying block order' );
	$original = get_post_field( 'post_content', $id, 'raw' );
	$declined = $write->execute(
		$payload + array(
			'panels_data' => $partial,
			'block_index' => 1,
		)
	);
	$expect( ! $declined['updated'] && get_post_field( 'post_content', $id, 'raw' ) === $original, 'Partial widget list must not replace a layout block.' );
	$declined = $write->execute( $payload + array( 'panels_data' => $data ) );
	$expect( $declined['source'] === 'block-ambiguous' && ! $declined['updated'], 'Ambiguity is explicit' );
	$update = $write->execute(
		$payload + array(
			'panels_data' => $data,
			'block_index' => 1,
		)
	);
	$items  = $read->execute( $payload )['layouts'];
	$expect( ! is_wp_error( $update ) && $update['updated'] && $update['block_index'] === 1, 'Update targeted block' );
	$expect( $items[0] === $entries[0], 'Other block kept' );
	$expect( $items[1]['panels_data']['widgets'][1]['text'] === 'A changed second widget', 'Block changes persisted' );
	$expect( strpos( get_post_field( 'post_content', $id, 'raw' ), $between ) !== false, 'Other content retained' );
	$expect( array_slice( end( $log ), 1 ) === array( $id, 'block', 1 ), 'Block pre-write event' );
	$nested = '<!-- wp:group --><div class="wp-block-group">' . str_replace( '<!-- wp:', "<!--\n\twp:", $block ) . '</div><!-- /wp:group -->';
	$expect( Blocks::storePrepared( $id, $nested ) === $id, 'Load a historical nested document.' );
	$declined = $write->execute( $payload + array( 'panels_data' => $data ) );
	$expect( ! is_wp_error( $declined ) && ! $declined['updated'] && ! metadata_exists( 'post', $id, 'panels_data' ), 'A spaced nested block cannot create competing metadata.' );
	$expect( get_post_field( 'post_content', $id, 'raw' ) === $nested, 'The complete nested document must remain unchanged.' );
	wp_set_current_user( 0 );
	$expect( rest_do_request( $route )->get_status() === 401, 'Private read restricted' );
	$expect( is_wp_error( $read->check_permissions( $payload ) ), 'Read requires an editor' );
	$expect( is_wp_error( $write->check_permissions( $payload + array( 'panels_data' => $data ) ) ), 'Write requires an editor' );
} finally {
	wp_set_current_user( $owner );
	remove_filter( 'siteorigin_panels_layout_update_pre_write', $before );
	wp_delete_post( $id, true );
}
WP_CLI::success( $count . ' layout API checks passed.' );
