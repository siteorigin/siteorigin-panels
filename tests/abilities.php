<?php
/** End-to-end contract for the WordPress API, including refusal and rollback. */
use SiteOrigin\Panels\Abilities;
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
	foreach ( array( $read, $write ) as $ability ) {
		$meta   = $ability->get_meta();
		$schema = $ability->get_input_schema();
		$expect( 'siteorigin-panels' === $ability->get_category(), 'The public ability category changed.' );
		$expect( ! empty( $meta['show_in_rest'] ) && ! empty( $meta['mcp']['public'] ) && empty( $meta['public'] ), 'Integrations discover the ability without making the callback public.' );
		$expect( ! empty( $meta['annotations']['readonly'] ) === ( $ability === $read ), 'Only reading a layout is a read-only operation.' );
		$expect( $schema['additionalProperties'] === false && $schema['properties']['post_id']['minimum'] === 1, 'Both abilities need a positive post ID.' );
		$expect( ! empty( $schema['properties']['post_id']['description'] ), 'The post ID needs an explanation for API clients.' );
	}
	$input    = $write->get_input_schema();
	$selector = $input['properties']['block_index'];
	$expect( in_array( 'integer', $selector['type'], true ) && in_array( 'null', $selector['type'], true ) && $selector['minimum'] === 0, 'The index returned for either storage type must be valid input.' );
	$expect( ! empty( $selector['description'] ) && strpos( $selector['description'], 'layout-get' ) !== false, 'Writing a block needs selection instructions.' );
	$description = $input['properties']['panels_data']['description'] ?? '';
	foreach ( array( 'layout-get', 'widgets', 'panels_info.cell', 'grids', 'panels_info.grid', 'grid_cells' ) as $property ) {
		$expect( strpos( $description, $property ) !== false, 'Missing layout field in the update schema. Check ' . $property );
	}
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
	// One extension can hide a block while the post still stores both.
	// Client indexes count the visible layouts, not parse_blocks() offsets.
	$hide = static function ( $document, $target ) use ( $id ) {
		return (int) $target === $id && ( $document['widgets'][1]['text'] ?? null ) === 'Second' ? array() : $document;
	};
	add_filter( 'siteorigin_panels_data', $hide, 100, 2 );
	try {
		$only = $read->execute( $payload );
		$expect( count( $only['layouts'] ) === 1 && $only['layouts'][0]['block_index'] === 0, 'Filtering an earlier block must leave a continuous index.' );
		$visible = $only['layouts'][0];
		$expect( $visible['panels_data'] === $items[1]['panels_data'] && rest_do_request( $route )->get_data()['layouts'][0]['block_index'] === 0, 'REST and the read ability disagree about which block comes first.' );
		$content                                      = get_post_field( 'post_content', $id, 'raw' );
		$visible['panels_data']['widgets'][1]['text'] = '<strong>Sea birds</strong> & dunes \\ 霧';
		$declined                                     = $write->execute(
			$payload + array(
				'block_index' => 1,
				'panels_data' => $visible['panels_data'],
			)
		);
		$expect( ! is_wp_error( $declined ) && ! $declined['updated'] && get_post_field( 'post_content', $id, 'raw' ) === $content, 'The old index can no longer target a visible block.' );
		unset( $visible['storage'] );
		$update = $write->execute( $payload + $visible );
		$expect( ! is_wp_error( $update ) && $update['updated'] && $update['block_index'] === 0, 'The filtered block index must round-trip.' );
	} finally {
		remove_filter( 'siteorigin_panels_data', $hide, 100 );
	}
	$both = $read->execute( $payload )['layouts'];
	$expect( count( $both ) === 2 && $both[0] === $items[0], 'An update to the visible block changed the excluded layout.' );
	$expect( $both[1]['panels_data']['widgets'][1]['text'] === wp_kses_post( $visible['panels_data']['widgets'][1]['text'] ), 'Preserve markup, slashes, and Unicode with WordPress entity normalization.' );
	$expect( strpos( get_post_field( 'post_content', $id, 'raw' ), $between ) !== false, 'Filtering layouts must leave native paragraphs in place.' );
	// Some integrations suppress a single occurrence. Running the filter
	// again during the same write would now expose the previously hidden one.
	$matches = 0;
	$once    = static function ( $layout, $target ) use ( $id, &$matches ) {
		if ( (int) $target === $id && ( $layout['widgets'][1]['text'] ?? '' ) === 'Second' && ++$matches === 1 ) {
			return array();
		}
		return $layout;
	};
	$visible['panels_data']['widgets'][1]['text'] = 'Stone and sand';
	add_filter( 'siteorigin_panels_data', $once, 100, 2 );
	try {
		$update = $write->execute( $payload + $visible );
	} finally {
		remove_filter( 'siteorigin_panels_data', $once, 100 );
	}
	$current = $read->execute( $payload )['layouts'];
	$expect( ! is_wp_error( $update ) && $update['updated'] && $current[0] === $both[0], 'Resolving the same index twice can overwrite a hidden layout.' );
	$expect( $current[1]['panels_data']['widgets'][1]['text'] === 'Stone and sand', 'Write to the layout selected by the original pass.' );
	// Core can reject a write. A later plugin can also retain the existing
	// post body while WordPress returns the post ID as if the save worked.
	$baseline = get_post_field( 'post_content', $id, 'raw' );
	$refuse   = static function ( $empty, $post ) use ( $id ) {
		return (int) ( $post['ID'] ?? 0 ) === $id || $empty;
	};
	$retain   = static function ( $fields, $post ) use ( $id, $baseline ) {
		if ( (int) ( $post['ID'] ?? 0 ) === $id ) {
			$fields['post_content'] = wp_slash( $baseline );
		}
		return $fields;
	};
	$request  = $payload + array(
		'block_index' => 1,
		'panels_data' => $example,
	);
	foreach ( array(
		'wp_insert_post_data'          => $retain,
		'wp_insert_post_empty_content' => $refuse,
	) as $hook => $callback ) {
		add_filter( $hook, $callback, 500, 2 );
		try {
			$report = $write->execute( $request );
		} finally {
			remove_filter( $hook, $callback, 500 );
		}
		$expect( get_post_field( 'post_content', $id, 'raw' ) === $baseline, 'The declined write changed the page.' );
		$expect( ! is_wp_error( $report ) && $report['source'] === 'block' && $report['updated'] === false && ! empty( $report['message'] ), 'The layout client needs a failed write result after ' . $hook );
	}
	$save = $write->execute( $request );
	$expect( ! is_wp_error( $save ) && $save['updated'] && $save['block_index'] === 1, 'Retry after removing a declining save filter.' );
	$again = $write->execute( $request );
	$expect( ! is_wp_error( $again ) && $again['updated'], 'Saving an unchanged Layout block is still successful.' );
	$prefix  = '<!-- wp:paragraph --><p>Added by the site</p><!-- /wp:paragraph -->';
	$prepend = static function ( $fields, $post ) use ( $id, $prefix ) {
		if ( (int) ( $post['ID'] ?? 0 ) === $id ) {
			$fields['post_content'] = wp_slash( $prefix ) . $fields['post_content'];
		}
		return $fields;
	};
	add_filter( 'wp_insert_post_data', $prepend, 500, 2 );
	try {
		$request['panels_data']['widgets'][0]['text'] = 'Harbour after rain';
		$written                                      = $write->execute( $request );
	} finally {
		remove_filter( 'wp_insert_post_data', $prepend, 500 );
	}
	$expect( ! is_wp_error( $written ) && $written['updated'] && $written['block_index'] === 1, 'Adding an unrelated block during save must leave the layout update valid.' );
	$expect( strpos( get_post_field( 'post_content', $id, 'raw' ), $prefix ) === 0 && $read->execute( $payload )['layouts'][1]['panels_data']['widgets'][0]['text'] === 'Harbour after rain', 'The filter and the requested edit must both persist.' );
	$nested = '<!-- wp:group --><div class="wp-block-group">' . str_replace( '<!-- wp:', "<!--\n\twp:", $block ) . '</div><!-- /wp:group -->';
	$expect( Blocks::storePrepared( $id, $nested ) === $id, 'Load a historical nested document.' );
	$declined = $write->execute( $payload + array( 'panels_data' => $data ) );
	$expect( ! is_wp_error( $declined ) && ! $declined['updated'] && ! metadata_exists( 'post', $id, 'panels_data' ), 'A spaced nested block cannot create competing metadata.' );
	$expect( get_post_field( 'post_content', $id, 'raw' ) === $nested, 'The complete nested document must remain unchanged.' );
	wp_set_current_user( 0 );
	$expect( rest_do_request( $route )->get_status() === 401, 'Private read restricted' );
	$expect( is_wp_error( $read->check_permissions( $payload ) ), 'Read requires an editor' );
	$expect( is_wp_error( $write->check_permissions( $payload + array( 'panels_data' => $data ) ) ), 'Write requires an editor' );
	$direct = Abilities::single();
	$expect( is_wp_error( $direct->layout_get( $payload ) ), 'A direct callback must also check who can read the post.' );
	$expect( is_wp_error( $direct->layout_update( $payload + array( 'panels_data' => $example ) ) ), 'A direct callback must check who can edit the post.' );
	$expect( get_post_field( 'post_content', $id, 'raw' ) === $nested && ! metadata_exists( 'post', $id, 'panels_data' ), 'Denied calls leave both sources intact.' );
} finally {
	wp_set_current_user( $owner );
	remove_filter( 'siteorigin_panels_layout_update_pre_write', $before );
	wp_delete_post( $id, true );
}
WP_CLI::success( $count . ' layout API checks passed.' );
