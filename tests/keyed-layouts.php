<?php
/** A saved layout can carry named rows or gaps in the flat cell and widget arrays. */
use SiteOrigin\Panels\Layout;
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Sidebars;
use SiteOrigin\Panels\Widgets;
use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\EditorCopy;
use SiteOrigin\Panels\Portable;
use SiteOrigin\Panels\Library;
use SiteOrigin\Panels\Drafts;
use SiteOrigin\Panels\Routes;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a local WordPress site and an administrator.' );
}
$checks    = 0;
$expect    = static function ( $condition, $reason ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( $reason );
	}
	++$checks;
};
$make      = static function ( $name, $text ) {
	return array(
		'text'        => $text,
		'filter'      => true,
		'panels_info' => array(
			'class'     => 'WP_Widget_Text',
			'grid'      => $name,
			'cell'      => 0,
			'widget_id' => 'role-' . $text,
		),
	);
};
$inner     = array(
	'grids'      => array( '岬' => array( 'cells' => 1 ) ),
	'grid_cells' => array(
		7 => array(
			'grid'   => '岬',
			'weight' => 1,
		),
	),
	'widgets'    => array(
		'tide'  => $make( '岬', 'High tide' ),
		0       => $make( '岬', 'Low tide' ),
		'flora' => $make( '岬', 'Wild flowers' ),
		38      => $make( '岬', 'At the lighthouse' ),
	),
	'vendor'     => array(
		'extension' => false,
		'empty'     => '',
		'code'      => '07',
	),
);
$nested    = array(
	'grids'      => array( 4 => array( 'cells' => 1 ) ),
	'grid_cells' => array(
		'main' => array(
			'grid'   => 4,
			'weight' => 1,
		),
	),
	'widgets'    => array(
		'details' => array(
			'panels_info' => array(
				'class' => 'SiteOrigin_Panels_Widgets_Layout',
				'grid'  => 4,
				'cell'  => 0,
			),
			'panels_data' => $inner,
			'builder_id'  => 'nested-bay',
		),
		10000     => $make( 4, 'Outer text' ),
	),
);
$body      = static function ( array $data, $key = 'layout-main' ) {
	$attrs = array( 'panelsData' => $data );
	if ( $key ) {
		$attrs['builder_id'] = $key;
	}
	return get_comment_delimited_block_content( Editor::BLOCK, $attrs, '' );
};
$paragraph = '<!-- wp:paragraph --><p>Added ahead of the layout.</p><!-- /wp:paragraph -->';
$group     = static function ( $block, $hide = false ) {
	$attrs = $hide ? array( 'siteoriginPremium' => array( 'disable_logged_out' => true ) ) : array();
	return get_comment_delimited_block_content( 'core/group', $attrs, '<div class="wp-block-group">' . $block . '</div>' );
};
$expect( Layout::validate( $inner ) === null && Layout::validate( $inner, true ) === $inner, 'Historic and new writes were confused.' );
$changed = $nested;
$changed['widgets']['details']['panels_data']['widgets']['flora']['text'] = 'Cape fynbos';
$changed['grid_cells']['main']['style']                                   = array( 'background' => '#ffffff' );
$old                                      = $nested;
$old['widgets']['details']['panels_data'] = wp_json_encode( $inner );
$prepared                                 = Widgets::prepare( $changed, $old );
$check                                    = static function ( $stored ) use ( $expect, $inner ) {
	$expect( array_keys( $stored['grids'] ) === array( 4 ) && array_keys( $stored['grid_cells'] ) === array( 'main' ), 'Outer grid references changed.' );
	$expect( array_keys( $stored['widgets'] ) === array( 'details', 10000 ), 'Outer widget order changed.' );
	$child = $stored['widgets']['details']['panels_data'];
	$expect( array_keys( $child['widgets'] ) === array_keys( $inner['widgets'] ) && array_keys( $child['grid_cells'] ) === array( 7 ), 'Nested keys changed.' );
	$expect( $child['widgets']['flora']['text'] === 'Cape fynbos' && $child['widgets']['tide']['text'] === 'High tide', 'Edited the wrong named widget.' );
	$expect( $child['vendor'] === $inner['vendor'], 'Nested extension data lost.' );
};
$check( $prepared );
$shuffled            = $changed;
$shuffled['widgets'] = array_reverse( $shuffled['widgets'], true );
$named               = $shuffled['widgets']['details']['panels_data']['widgets'];
$shuffled['widgets']['details']['panels_data']['widgets'] = array_replace(
	array(
		0       => null,
		38      => null,
		'tide'  => null,
		'flora' => null,
	),
	$named
);
$check( Widgets::prepare( $shuffled, $old ) );
$dense                          = $changed;
$dense['grids']                 = array_values( $dense['grids'] );
$dense['grid_cells']            = array_values( $dense['grid_cells'] );
$dense['grid_cells'][0]['grid'] = 0;
$dense['widgets']               = array_values( $dense['widgets'] );
foreach ( $dense['widgets'] as $key => $item ) {
	$dense['widgets'][ $key ]['panels_info']['grid'] = 0;
}
$translated = Widgets::prepare( $dense, $old );
$expect( $translated['widgets'][0]['panels_data'] === $prepared['widgets']['details']['panels_data'], 'Densifying an outer widget lost the previous nested map.' );
$order = Layout::order( $old );
$expect( $order['widgets'] === array( 'details', '10000' ) && $order['nested']->details['widgets'] === array( 'tide', '0', 'flora', '38' ), 'Numeric and named widget order is missing.' );
$mount = SiteOrigin\Panels\Html::capture(
	static function () use ( $old ) {
		Editor::mount( 'panels_data', $old, 'data-so-post' );
	}
);
$expect( strpos( $mount, 'data-so-order="' . esc_attr( wp_json_encode( $order ) ) . '"' ) !== false, 'The classic mount omitted the exact order of a nested map.' );
$expect( ! Layout::order( Layout::emptyLayout() ), 'Ordinary lists included redundant order data.' );
// In Page Builder 2 row positions were numbered independently of array order.
// Cells and widgets, on the other hand, are appended in the order encountered.
$numbered = array(
	'grids'      => array(
		1 => array(
			'cells' => 1,
			'label' => 'Cliffs',
		),
		0 => array(
			'cells' => 1,
			'label' => 'Beach',
		),
	),
	'grid_cells' => array(
		1 => array( 'grid' => 1 ),
		0 => array( 'grid' => 0 ),
	),
	'widgets'    => array(
		2 => $make( 1, 'Evening' ),
		1 => $make( 0, 'Morning' ),
		0 => $make( 0, 'Afternoon' ),
	),
);
$slots    = Layout::order( $numbered );
$expect( $slots['grids'] === array( '0', '1' ) && $slots['widgets'] === array( '2', '1', '0' ) && $slots['grid_cells'] === array( '1', '0' ), 'Only positional row references should follow numeric order.' );
foreach ( array( $numbered, EditorCopy::layout( $numbered ) ) as $variant ) {
	$rows = Layout::tree( $variant );
	$expect( array_column( $rows, 'label' ) === array( 'Beach', 'Cliffs' ), 'A widget inherited the wrong row label.' );
	$expect( array_column( $rows[0]['cells'][0]['widgets'], 'text' ) === array( 'Morning', 'Afternoon' ), 'Rows reversed the order of their children.' );
	$portable = Portable::layout( $variant );
	$expect( strpos( $portable, 'Morning' ) !== false && strpos( $portable, 'Morning' ) < strpos( $portable, 'Afternoon' ) && strpos( $portable, 'Afternoon' ) < strpos( $portable, 'Evening' ), 'The portable copy changed reading order.' );
}
$expect( array_keys( $numbered['grids'] ) === array( 1, 0 ), 'The saved layout must keep its exact keys.' );
$numbered['grids'][0]['style']['disable_logged_out'] = true;
$portable = Portable::layout( $numbered );
$expect( strpos( $portable, 'Morning' ) === false && strpos( $portable, 'Evening' ) !== false, 'Reordering rows moved an audience condition.' );
$sparse          = $numbered;
$sparse['grids'] = array(
	7 => array(),
	0 => array(),
);
$expect( Layout::order( $sparse )['grids'] === array( '7', '0' ), 'Sparse rows lost their saved sequence.' );
$assigned = Sidebars::single()->generate_sidebar_widget_ids( $prepared['widgets'], 38 );
$child    = $assigned['details']['panels_data']['widgets'];
$ids      = array_column( $child, 'so_sidebar_emulator_id' );
$ids[]    = $assigned[10000]['so_sidebar_emulator_id'];
$expect( count( array_unique( $ids ) ) === 5, 'Sparse keys assigned duplicate sidebar IDs.' );
$expect( $child[0]['so_sidebar_emulator_id'] === 'text-3820000' && $child[38]['so_sidebar_emulator_id'] === 'text-3820038', 'Valid numeric IDs changed.' );
$expect( $assigned === Sidebars::single()->generate_sidebar_widget_ids( $assigned, 38 ), 'Repeated saves reassigned a sidebar.' );
$classic = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_status' => 'draft',
		'post_title'  => 'Sparse saved layout',
	)
);
$page    = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_status' => 'draft',
		'post_title'  => 'Old layout in blocks',
	)
);
try {
	update_post_meta( $classic, 'panels_data', wp_slash( $old ) );
	$cloned = Library::single()->item( 'clone_page', (string) $classic );
	$expect( is_array( $cloned ) && Layout::validate( $cloned ) === $cloned, 'Could not create a dense library copy.' );
	$child = $cloned['widgets'][0]['panels_data'];
	$expect( Layout::validate( $child ) === $child && $child['vendor'] === $inner['vendor'], 'Library copy lost nested grid or extension data.' );
	$expect( array_column( $child['widgets'], 'text' ) === array_column( $inner['widgets'], 'text' ), 'Library copy lost PHP widget order.' );
	$expect( get_post_meta( $classic, 'panels_data', true ) === $old, 'Cloning rewrote the original document.' );
	$recover = static function ( $verb, array $args = array() ) use ( $classic ) {
		$request           = new WP_REST_Request( $verb, '/' . Routes::API . '/autosave' );
		$request['postId'] = $classic;
		foreach ( $args as $key => $value ) {
			$request[ $key ] = $value;
		}
		return rest_do_request( $request );
	};
	$draft   = $recover(
		'POST',
		array(
			'panelsData' => $shuffled,
			'base'       => Drafts::version( $classic ),
		)
	);
	$expect( $draft->get_status() === 200, 'Keyed draft was refused.' );
	$token = $draft->get_data()['draft']['token'];
	try {
		update_post_meta( $classic, 'panels_data', wp_slash( $cloned ) );
		$stale = $recover( 'GET' )->get_data()['draft'];
		$expect( $stale['stale'] && wp_json_encode( $stale['order'] ) === wp_json_encode( $order ), 'The recovery point inherited the revised page order.' );
		$check( $stale['panelsData'] );
	} finally {
		Drafts::clear( $classic, $token );
		update_post_meta( $classic, 'panels_data', wp_slash( $old ) );
	}
	Admin::single()->save( $classic, $changed );
	$current = get_post_meta( $classic, 'panels_data', true );
	$check( $current );
	$html = SiteOrigin_Panels::renderer()->render( $classic, false, $current );
	$expect( strpos( $html, 'Cape fynbos' ) !== false && strpos( $html, 'High tide' ) !== false && strpos( $html, 'Outer text' ) !== false, 'Named rows failed to render.' );
	$short = $changed;
	unset( $short['widgets']['details']['panels_data']['widgets']['tide'] );
	$rejected = false;
	try {
		Admin::single()->save( $classic, $short );
	} catch ( InvalidArgumentException $error ) {
		$rejected = true;
	}
	$expect( $rejected && get_post_meta( $classic, 'panels_data', true ) === $current, 'Partial nested submission changed saved data.' );
	// Seed bytes written by an earlier version without turning them into a new import.
	$store = static function ( $content ) use ( $page ) {
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_content' => $content ), array( 'ID' => $page ) );
		clean_post_cache( $page );
	};
	$write = static function ( $content ) use ( $page ) {
		$request = new WP_REST_Request( 'POST', '/wp/v2/pages/' . $page );
		$request->set_param( 'content', $content );
		return rest_do_request( $request )->get_status();
	};
	$read  = static function () use ( $page ) {
		return (string) get_post_field( 'post_content', $page, 'raw' );
	};
	// Native Copy carries the original positions outside the widget values.
	// They never grant permission to import sparse data or replace PHP order.
	$transport = static function ( $data, $hint ) {
		return get_comment_delimited_block_content(
			Editor::BLOCK,
			array(
				'panelsData'    => $data,
				'builder_id'    => 'layout-main',
				'soLayoutOrder' => $hint,
			),
			''
		);
	};
	$expect( $write( $transport( $old, $order ) ) === 400, 'An editor hint authorized a new sparse document.' );
	$store( $body( $old ) );
	$expect( $write( $paragraph . $transport( $old, $order ) ) === 200, 'A neighbouring paragraph edit failed.' );
	$expect( $read() === $paragraph . $body( $old ), 'Copy metadata changed the untouched block.' );
	$expect( $write( $transport( $short, $order ) ) === 400, 'A stale order allowed a missing nested widget.' );
	$wrong = array( 'widgets' => array( '10000', 'details' ) );
	$expect( $write( $transport( $shuffled, $wrong ) ) === 200, 'A complete stored document was rejected.' );
	$expect( strpos( $read(), 'soLayoutOrder' ) === false, 'Transient order metadata survived a REST edit.' );
	$check( parse_blocks( $read() )[0]['attrs']['panelsData'] );
	$store( '' );
	$expect( $write( $transport( $cloned, $wrong ) ) === 200, 'An obsolete hint blocked a plain list.' );
	$expect( strpos( $read(), 'soLayoutOrder' ) === false && strpos( $read(), 'High tide' ) !== false, 'A plain list retained the menu marker or lost its text.' );
	$expect( ! Layout::order( parse_blocks( $read() )[0]['attrs']['panelsData'] ), 'An obsolete hint changed a plain list.' );
	$hidden = Blocks::block(
		$cloned,
		array(
			'metadata'      => array( 'blockVisibility' => false ),
			'soLayoutOrder' => $order,
		)
	);
	$expect( ! isset( $hidden['attrs']['soLayoutOrder'] ) && $hidden['innerHTML'] === '', 'A hidden block exposed its data in the saved copy.' );
	$store( $body( $old ) );
	$expect( $write( $body( $changed ) ) === 200, 'REST edit on the original block failed.' );
	$check( parse_blocks( $read() )[0]['attrs']['panelsData'] );
	$expect( $write( $body( $shuffled ) ) === 200, 'Round trip from JavaScript rejected a complete collection.' );
	$check( parse_blocks( $read() )[0]['attrs']['panelsData'] );
	$before = $read();
	$expect( $write( $body( $short ) ) === 400 && $before === $read(), 'Incomplete nested REST save succeeded.' );
	$expect( $write( $paragraph . $before ) === 200, 'A new sibling broke an existing keyed block.' );
	$expect( $read() === $paragraph . $before, 'An unchanged block was rewritten when moved.' );
	$store( $body( $old ) );
	$expect( $write( $paragraph . $group( $body( $changed ) ) ) === 200, 'Moved and edited keyed block failed.' );
	$check( parse_blocks( $read() )[1]['innerBlocks'][0]['attrs']['panelsData'] );
	$expect( $write( $group( $body( $changed ), true ) ) === 200 && strpos( $read(), 'wp-block-group' ) !== false, 'Restricted group rejected.' );
	$stored = parse_blocks( $read() )[0]['innerBlocks'][0];
	$expect( $stored['innerHTML'] === '' && empty( $stored['attrs']['contentPreview'] ), 'Moving to a restricted group retained public HTML.' );
	$expect( $write( serialize_block( $stored ) ) === 200 && strpos( parse_blocks( $read() )[0]['innerHTML'], 'Cape fynbos' ) !== false, 'Public copy did not return on leaving a group.' );
	$store( $body( $old, '' ) );
	$expect( $write( $paragraph . $body( $changed, '' ) ) === 200, 'An older block without an ID could not move with its fields.' );
	$check( parse_blocks( $read() )[1]['attrs']['panelsData'] );
	$store( $paragraph );
	$expect( $write( $body( $changed ) ) === 400 && $read() === $paragraph, 'An unrecognized keyed import was accepted.' );
	$area = Blocks::widgetAreas( array( 13 => array( 'content' => $paragraph . $body( $changed ) ) ), array( 13 => array( 'content' => $body( $old ) ) ) );
	$expect( strpos( $area[13]['content'], $paragraph ) === 0, 'Widget area lost a sibling.' );
	$check( parse_blocks( $area[13]['content'] )[1]['attrs']['panelsData'] );
	$store( $body( $old, 'first' ) . $body( $old, 'second' ) );
	$expect( $write( $body( $changed, 'second' ) . $paragraph . $body( $old, 'first' ) ) === 200, 'Two keyed blocks could not swap positions.' );
	$swapped = parse_blocks( $read() );
	$check( $swapped[0]['attrs']['panelsData'] );
	$expect( $swapped[2]['attrs']['builder_id'] === 'first' && $swapped[2]['attrs']['panelsData'] === $old, 'Unedited sibling settings changed during a swap.' );
	$store( $body( $old, 'first' ) );
	$expect( $write( $body( $changed, 'different' ) ) === 400, 'An unrelated block borrowed a historical map from the same slot.' );
	foreach ( array( 'ridge', '' ) as $following ) {
		$store( $body( $old, '' ) . $body( $inner, $following ) );
		$pair = $body( $shuffled, '' ) . $body( $changed, '' ) . $body( $inner, $following ) . $body( $inner, $following );
		$expect( $write( $pair ) === 200, 'A duplicate took the place of another original layout.' );
		$all = parse_blocks( $read() );
		$check( $all[0]['attrs']['panelsData'] );
		$check( $all[1]['attrs']['panelsData'] );
		$expect( array_keys( $all[3]['attrs']['panelsData']['widgets'] ) === array_keys( $inner['widgets'] ), 'A duplicate inherited keys from its neighbor.' );
		$revised                            = $inner;
		$revised['widgets']['tide']['text'] = 'Later tide';
		$after                              = $paragraph . $body( $shuffled, '' ) . $body( $old, '' ) . $body( $inner, $following ) . $body( $revised, $following );
		$expect( $write( $after ) === 200, 'A new paragraph ahead of two pairs caused a repeated document to be lost.' );
		$all = parse_blocks( $read() );
		$check( $all[1]['attrs']['panelsData'] );
		$expect( $all[3]['attrs']['panelsData']['widgets']['tide']['text'] === 'High tide' && $all[4]['attrs']['panelsData']['widgets']['tide']['text'] === 'Later tide', 'A moved copy replaced its neighbor.' );
	}
	foreach ( array( 'first', '' ) as $key ) {
		$store( $body( $old, $key ) );
		$copy = $shuffled;
		$copy['widgets']['details']['panels_data']['widgets']['flora']['text'] = 'A separate copy';
		$observed = array();
		$watch    = static function ( $result, $values, $prior ) use ( &$observed ) {
			if ( isset( $values['text'] ) && $values['text'] === 'A separate copy' ) {
				$observed[] = $prior;
			}
			return $result;
		};
		add_filter( 'widget_update_callback', $watch, 999, 3 );
		try {
			$expect( $write( $paragraph . $body( $changed, $key ) . $group( $body( $copy, $key ), true ) ) === 200, 'Moved and duplicated blocks could not save two edits.' );
		} finally {
			remove_filter( 'widget_update_callback', $watch, 999 );
		}
		$expect( $observed && array_filter( $observed ) === array(), 'A duplicate inherited the saved widget instance.' );
		$duplicates = parse_blocks( $read() );
		$check( $duplicates[1]['attrs']['panelsData'] );
		$second = $duplicates[2]['innerBlocks'][0];
		$expect( $second['innerHTML'] === '' && empty( $second['attrs']['contentPreview'] ), 'A private duplicate inherited its original public fallback.' );
		$copied = $second['attrs']['panelsData']['widgets']['details']['panels_data'];
		$expect( $copied['widgets']['flora']['text'] === 'A separate copy' && array_keys( $copied['widgets'] ) === array_keys( $inner['widgets'] ), 'The duplicate was not saved independently in source order.' );
		$copy['widgets']['details']['panels_data']['widgets']['flora']['text'] = 'Revised again';
		$expect( $write( $paragraph . $body( $changed, $key ) . $body( $copy, $key ) ) === 200, 'A subsequent save of the duplicate failed.' );
		$duplicates = parse_blocks( $read() );
		$check( $duplicates[1]['attrs']['panelsData'] );
		$expect( strpos( $duplicates[2]['innerHTML'], 'Revised again' ) !== false, 'A duplicate changed the wrong sibling.' );
		$store( $body( $old, $key ) );
		$initial = $read();
		$expect( $write( $body( $changed, $key ) . $body( $short, $key ) ) === 400 && $read() === $initial, 'An incomplete duplicate overwrote the original.' );
	}
	$prior = $GLOBALS['post'] ?? null;
	$store( $body( Layout::emptyLayout(), 'empty' ) . $group( $body( $old ) ) );
	$GLOBALS['post'] = get_post( $page );
	try {
		Editor::enqueue();
		$config   = implode( "\n", (array) wp_scripts()->get_data( Editor::SCRIPT, 'before' ) );
		$expected = wp_json_encode(
			array(
				null,
				array(
					'order'     => $order,
					'builderId' => 'layout-main',
				),
			)
		);
		$expect( strpos( $config, '"layoutOrders":' . $expected ) !== false, 'Gutenberg order data did not account for dense layouts.' );
	} finally {
		$GLOBALS['post'] = $prior;
	}
	WP_CLI::success( "$checks keyed layout checks passed." );
} finally {
	wp_delete_post( $classic, true );
	wp_delete_post( $page, true );
}
