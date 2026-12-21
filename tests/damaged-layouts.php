<?php
/** A damaged entry must not erase its readable neighbours or become a writable replacement. */
use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Conversion;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\Layout;
use SiteOrigin\Panels\Plugin;
use SiteOrigin\Panels\Portable;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Run as a local administrator on a disposable site.' );
}

$checks   = 0;
$expect   = static function ( $condition, $message ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
$widget   = static function ( $row, $column, $name ) {
	return array(
		'panels_info' => array(
			'class' => 'WP_Widget_Text',
			'grid'  => $row,
			'cell'  => $column,
		),
		'text'        => $name,
	);
};
$doc      = array(
	'grids'      => array(
		array( 'cells' => 1 ),
		array( 'cells' => 2 ),
	),
	'grid_cells' => array(
		array(
			'grid'  => 0,
			'index' => 0,
		),
		array(
			'grid'  => 1,
			'index' => 0,
		),
		array(
			'grid'  => 1,
			'index' => 1,
			'style' => array( 'background' => '#142866' ),
		),
	),
	'widgets'    => array(
		$widget( 0, 0, 'Rock pools' ),
		$widget( 1, 0, 'Seal island' ),
		$widget( '1', '1', 'Coastal birds' ),
	),
);
$id       = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'draft',
		'post_title'   => 'Recovered neighbours',
		'post_content' => '<p>An old copy</p>',
	)
);
$prior    = $GLOBALS['post'] ?? null;
$original = wp_json_encode( $doc );
$renderer = Plugin::renderer();
try {
	$GLOBALS['post'] = get_post( $id );
	$expect( Layout::forDisplay( $original ) === $doc, 'A complete layout changed.' );
	// PHP callers frequently decode only the outer layout as an associative array.
	$objects                             = json_decode( $original );
	$partial                             = (array) $objects;
	$hybrid                              = $doc;
	$hybrid['grid_cells'][2]['style']    = $objects->grid_cells[2]->style;
	$hybrid['widgets'][2]['panels_info'] = $objects->widgets[2]->panels_info;
	foreach ( array( $partial, $objects, $hybrid ) as $index => $input ) {
		$before = wp_json_encode( $input );
		$name   = 'provider-' . $index;
		$view   = $renderer->render( $name, false, $input );
		$expect( false !== strpos( $view, 'Rock pools' ) && false !== strpos( $view, 'Coastal birds' ), 'An object-backed layout lost a column.' );
		$expect( false !== strpos( $renderer->generate_css( $name, $input ), '#142866' ), 'An object-backed layout lost its styles.' );
		$expect( Layout::forDisplay( $input ) === $doc && wp_json_encode( $input ) === $before, 'Object conversion altered the PHP caller’s values.' );
	}
	$expect( ! Layout::validate( $partial, true ) && ! Layout::decode( $objects ), 'The read-only projection must not relax the write contract.' );
	$nested               = $doc;
	$nested['widgets'][0] = array(
		'panels_info' => array(
			'class' => 'SiteOrigin_Panels_Widgets_Layout',
			'grid'  => 0,
			'cell'  => 0,
		),
		'panels_data' => $objects,
		'builder_id'  => 'shells',
	);
	$view                 = $renderer->render( 'collector', false, $nested );
	$expect( false !== strpos( $view, 'Rock pools' ) && false !== strpos( $view, 'pl-wshells' ) && wp_json_encode( $objects ) === $original, 'A nested object must use the normal layout path.' );
	$bridge = SiteOrigin\Panels\StyleFields::single();
	$expect( $bridge->convert_data( $objects ) === $objects && $bridge->convert_data( $partial ) === $partial, 'The legacy style hook must leave other providers’ objects untouched.' );
	$loop       = clone $objects;
	$loop->self = $loop;
	$expect( $renderer->render( 'cyclic', false, $loop ) === '', 'A cyclic object cannot represent JSON.' );
	unset( $loop->self );
	$unsupported             = $partial;
	$unsupported['grids'][0] = new ArrayObject( array( 'cells' => 1 ) );
	$expect( $renderer->render( 'unsupported', false, $unsupported ) === '', 'A provider class is not a JSON record.' );
	$keyed          = $doc;
	$keyed['grids'] = array(
		0 => $doc['grids'][0],
		4 => $doc['grids'][1],
	);
	$expect( ! Layout::validate( $keyed, true ) && Layout::forDisplay( $keyed ) === $doc, 'Sparse row keys lost their ordinal cell and widget references.' );
	$named = $doc;
	foreach ( array( 1, 2 ) as $index ) {
		$named['grid_cells'][ $index ]['grid']             = '岬-2';
		$named['widgets'][ $index ]['panels_info']['grid'] = '岬-2';
	}
	$named['widgets'][2]['info'] = $named['widgets'][2]['panels_info'];
	unset( $named['widgets'][2]['panels_info'] );
	$view = Layout::forDisplay( $named );
	$expect( count( $view['widgets'] ) === 3 && $view['widgets'][1]['panels_info']['grid'] === 1 && $view['widgets'][2]['info']['grid'] === 1, 'A complete named row lost its widgets after the row keys were reset.' );
	$expect( ! Layout::forWrite( $named, $named ) && ! Layout::validate( $named, true ) && $named['widgets'][2]['info']['grid'] === '岬-2', 'A recovered name reached storage.' );
	$tree = $renderer->get_panels_layout_data( $named );
	$expect( $tree[1]['cells'][1]['widgets'][0]['text'] === 'Coastal birds' && count( $tree[0]['cells'][0]['widgets'] ) === 1, 'A non-ASCII row name was cast to row zero.' );
	$conflict                          = $named;
	$conflict['grid_cells'][2]['grid'] = 'South';
	$expect( count( Layout::forDisplay( $conflict )['widgets'] ) === 1, 'Only part of a row agreed on its original name.' );
	$conflict                          = $named;
	$conflict['grid_cells'][0]['grid'] = '岬-2';
	$expect( count( Layout::forDisplay( $conflict )['widgets'] ) === 1, 'A name repeated across two rows is ambiguous.' );
	$conflict = $named;
	$conflict['grids'][0]['style']['disable_logged_out'] = true;
	$expect( ! Layout::forDisplay( $conflict ), 'A conditional layout had its row names guessed.' );
	$broken                          = $doc;
	$broken['grid_cells'][2]['grid'] = 'lost-row';
	$expect( Layout::forDisplay( $broken ) === $doc, 'Unambiguous row counts and column indexes did not recover a cell.' );
	$expect( ! Layout::forWrite( $broken, $broken ) && ! Layout::validate( $broken, true ) && Portable::layout( $broken ) === '', 'Partial display data reached the save or static copy path.' );
	$unknown                           = $broken;
	$unknown['grid_cells'][2]['index'] = 0;
	$expect( count( Layout::forDisplay( $unknown )['widgets'] ) === 2, 'A conflicting cell index must not be guessed.' );
	$unknown['grids'][1]['cells'] = '9999999999999999999999';
	$expect( count( Layout::forDisplay( $unknown )['widgets'] ) === 2, 'An oversized count was trusted.' );
	foreach ( array( '9999999999999999999999999', '03', true, 'coast', -1, array(), null ) as $invalid ) {
		$item                                      = $doc;
		$item['widgets'][1]['panels_info']['cell'] = $invalid;
		$recovered                                 = Layout::forDisplay( $item );
		$expect( ! Layout::validate( $item, true ) && array_keys( $recovered['widgets'] ) === array( 0, 2 ), 'An unknown widget position hid a valid neighbour or changed its index.' );
	}
	$broken['widgets'][] = $widget( 245, 0, 'Orphaned address' );
	$broken['widgets'][] = 'partial';
	$encoded             = wp_json_encode( $broken, JSON_PRETTY_PRINT );
	update_post_meta( $id, 'panels_data', wp_slash( $encoded ) );
	$before = Documents::read( $id );
	$expect( $renderer->get_panels_layout_data( $broken )[1]['cells'][1]['widgets'][0]['text'] === 'Coastal birds', 'The renderer lost a recoverable widget.' );
	$rendered = Plugin::single()->generate_post_content( $before['content'] );
	$attrs    = array(
		'panelsData' => $broken,
		'builder_id' => 'gb_old-map',
	);
	foreach ( array( $rendered, Blocks::render( $attrs ) ) as $body ) {
		$expect( strpos( $body, 'Rock pools' ) !== false && strpos( $body, 'Coastal birds' ) !== false && strpos( $body, 'Seal island' ) !== false, 'A readable widget disappeared from the classic page or Layout block.' );
		$expect( strpos( $body, 'Orphaned address' ) === false, 'A broken widget was moved to another row.' );
	}
	$expect( strpos( $renderer->generate_css( $id ), '#142866' ) !== false, 'Styles did not use the same cell as the renderer.' );
	$expect( Documents::read( $id ) === $before, 'Rendering changed the stored layout.' );
	$plan = Conversion::describe( $id );
	$expect( empty( $plan['choices'] ) && ! empty( $plan['warnings'] ), 'Conversion accepted a partially readable layout.' );
	$expect( is_wp_error( Documents::write( $id, $broken, 'replace' ) ) && Documents::read( $id ) === $before, 'Writing an incomplete layout replaced the original.' );
	$refused = false;
	try {
		Admin::single()->save( $id, $broken );
	} catch ( InvalidArgumentException $error ) {
		$refused = true;
	}
	$expect( $refused && Documents::read( $id ) === $before, 'The editor accepted a partial save.' );
	$restricted = $broken;
	$restricted['grid_cells'][2]['style']['disable_logged_out'] = true;
	$expect( ! Layout::forDisplay( $restricted ), 'Visibility rules must block structural guesses.' );
	$attrs['panelsData'] = $restricted;
	$expect( Blocks::render( $attrs, '<p>Stale restricted copy</p>' ) === '', 'A restricted block printed a stale fallback.' );
	update_post_meta( $id, 'panels_data', wp_slash( $restricted ) );
	$expect( Plugin::single()->generate_post_content( $before['content'] ) === '', 'A restricted page printed a stale fallback.' );
	$empty            = $broken;
	$empty['widgets'] = array( $widget( 37, 301, 'Unplaced' ) );
	$expect( ! Layout::forDisplay( $empty ), 'A layout containing no placeable widgets was presented as recovered.' );
	$expect( strpos( Blocks::render( array( 'panelsData' => $empty ), $before['content'] ), 'An old copy' ) !== false, 'A regular fallback should remain available.' );
} finally {
	$GLOBALS['post'] = $prior;
	wp_delete_post( $id, true );
}
WP_CLI::success( "$checks read-only layout recovery checks passed." );
