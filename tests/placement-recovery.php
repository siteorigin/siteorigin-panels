<?php
/** A repair draft must retain every record without guessing a damaged widget's old position. */
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Conversion;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Layout;
use SiteOrigin\Panels\PlacementRecovery;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a local administrator on a disposable site.' );
}

$checks                         = 0;
$assert                         = static function ( $condition, $message ) use ( &$checks ) {
	if ( ! $condition || is_wp_error( $condition ) ) {
		throw new RuntimeException( $message . ( is_wp_error( $condition ) ? ' ' . $condition->get_error_message() : '' ) );
	}
	++$checks;
};
$note                           = static function ( $name, $grid, $cell ) {
	return array(
		'text'        => 'Marker ' . $name,
		'title'       => '',
		'panels_info' => array(
			'class'      => 'WP_Widget_Text',
			'grid'       => $grid,
			'cell'       => $cell,
			'cell_index' => 12,
			'widget_id'  => $name,
			'style'      => array( 'padding' => '13px' ),
		),
	);
};
$original                       = array(
	'grids'      => array(
		'bay' => array(
			'cells' => 1,
			'label' => 'Bay',
		),
		2     => array(
			'cells' => '1',
			'label' => 'Headland',
		),
	),
	'grid_cells' => array(
		'west' => array(
			'grid'   => 'bay',
			'weight' => 1,
		),
		2      => array(
			'grid'   => 2,
			'weight' => 1,
		),
	),
	'widgets'    => array(
		'pier'    => $note( 'pier', 'bay', 0 ),
		7         => $note( 'boat', 2, '0' ),
		'unknown' => $note( 'buoy', 2, 'cove' ),
		9         => $note( 'rock', 'lost', 2 ),
	),
	'extension'  => array(
		'label'   => '岬',
		'enabled' => false,
	),
);
$original['widgets'][9]['info'] = $original['widgets'][9]['panels_info'];
unset( $original['widgets'][9]['panels_info'] );
$review = static function ( $doc ) {
	return PlacementRecovery::review( 'builder', array( 'layout' => $doc ) );
};
$check  = $review( $original );
$assert( $check && $check->count() === 2 && $check->totals() === array( 2, 4 ), 'Incorrect review counts.' );
$expected = $check->document();
$assert( ! Layout::validate( $original, true ) && Layout::validate( $expected, true ), 'A partial document became valid on read.' );
$assert( array_keys( $expected['widgets'] ) === array_keys( $original['widgets'] ) && $expected['extension'] === $original['extension'], 'Review changed an extension value or widget key.' );
$assert( $expected['widgets']['pier'] === $original['widgets']['pier'] && $expected['widgets'][7] === $original['widgets'][7], 'A valid widget was changed.' );
$assert( array_keys( $expected['grids'] ) === array( 'bay', 2, 3 ) && $expected['grid_cells'][3]['grid'] === 3, 'Review row collided with an existing map key.' );
foreach ( array( 'unknown', 9 ) as $index => $key ) {
	$meta = Layout::info( $expected['widgets'][ $key ] );
	$assert( $meta['grid'] === 3 && $meta['cell'] === 0 && $meta['cell_index'] === $index, 'A lost widget was put into an existing column.' );
}
$assert( ! $review( $expected ), 'A valid layout was offered a second repair.' );
foreach ( array( -1, 0.5, false, null, '00', '1e0', '250000000000000000000000', '수평선' ) as $reference ) {
	$bad                                      = $expected;
	$bad['widgets'][7]['panels_info']['cell'] = $reference;
	$found                                    = $review( $bad );
	$assert( $found && $found->count() === 1 && count( $found->document()['widgets'] ) === 4, 'A scalar damaged reference must be recoverable.' );
}
$bad = $original;
unset( $bad['widgets'][7]['panels_info']['grid'] );
$assert( $review( $bad )->count() === 3, 'Missing row reference was guessed.' );
foreach ( array( 'cell', 'row', 'value', 'field', 'class', 'reference', 'conditional', 'style' ) as $case ) {
	$bad = $original;
	switch ( $case ) {
		case 'cell':
			unset( $bad['grid_cells'][2] );
			break;
		case 'row':
			$bad['grids']['bay']['cells'] = 2;
			break;
		case 'value':
			$bad['widgets'][] = 'partial';
			break;
		case 'field':
			$bad['widgets'][7]['panels_info'] = new stdClass();
			break;
		case 'class':
			unset( $bad['widgets'][7]['panels_info']['class'] );
			break;
		case 'reference':
			$bad['widgets'][7]['panels_info']['grid'] = array( 'unreadable' );
			break;
		case 'conditional':
			$bad['grid_cells'][2]['style']['disable_logged_out'] = true;
			break;
		case 'style':
			$bad['widgets']['unknown']['panels_info']['style']['disable_logged_in'] = true;
			break;
	}
	$assert( ! $review( $bad ), 'Unsafe recovery offered for ' . $case );
}
$nested    = array(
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
				'grid'      => 0,
				'cell'      => 0,
				'class'     => 'SiteOrigin_Panels_Widgets_Layout',
				'widget_id' => 'map',
			),
			'panels_data' => wp_json_encode( $original ),
			'builder_id'  => 'cove',
		),
	),
);
$serialize = static function ( $layout, $settings = array() ) {
	return '<!-- wp:' . Editor::BLOCK . ' ' . wp_json_encode(
		array(
			'panelsData' => $layout,
			'builder_id' => 'estuary',
		) + $settings
	) . ' /-->';
};
$prefix    = "<!-- wp:paragraph  -->\n<p>Before</p>\n<!-- /wp:paragraph -->\n<!-- wp:group --><div class=\"wp-block-group\">";
$suffix    = '</div><!-- /wp:group -->' . "\n\n" . $serialize( Layout::emptyLayout() );
$blocks    = array(
	'block'     => $serialize( wp_json_encode( $original ) ),
	'mixed'     => $prefix . $serialize( $original ) . $suffix,
	'recursive' => $prefix . $serialize( $nested ) . $suffix,
	'parent'    => str_replace( 'wp:group -->', 'wp:group {"siteoriginPremium":{"disable_logged_out":true}} -->', $prefix ) . $serialize( $original ) . $suffix,
	'hidden'    => $serialize( $original, array( 'siteoriginPremium' => array( 'disable_logged_out' => true ) ) ),
);
$ids       = array();
try {
	foreach ( array( 'classic', 'nested', 'block', 'mixed', 'recursive', 'parent', 'hidden' ) as $case ) {
		$id = wp_insert_post(
			array(
				'post_title'    => 'Placement ' . $case,
				'post_type'     => 'page',
				'post_status'   => 'draft',
				'post_password' => 'map',
				'post_content'  => 'Saved copy',
			),
			true
		);
		$assert( $id, 'Cannot create test post.' );
		$ids[] = $id;
		if ( isset( $blocks[ $case ] ) ) {
			$assert( Blocks::storePrepared( $id, $blocks[ $case ] ), 'Cannot seed the Layout block.' );
		} else {
			$value = $case === 'classic' ? wp_json_encode( wp_json_encode( $original ) ) : $nested;
			update_post_meta( $id, 'panels_data', wp_slash( $value ) );
		}
		$source = Documents::read( $id );
		$dates  = get_post_field( 'post_modified_gmt', $id );
		$plan   = Conversion::describe( $id );
		$assert( $plan, 'Cannot review ' . $case );
		if ( in_array( $case, array( 'parent', 'hidden' ), true ) ) {
			$assert( ! isset( $plan['choices']['unplaced'] ) && is_wp_error( Conversion::run( $id, 'unplaced' ) ), 'A restricted parent allowed recovery.' );
			continue;
		}
		$assert( isset( $plan['choices']['unplaced'] ) && $plan['placement']->count() === 2 && ! isset( $plan['choices']['portable'] ), 'Review option missing for ' . $case );
		$assert( $plan['placement']->hidden() === in_array( $case, array( 'nested', 'recursive' ), true ), 'Distinguish nested markers from visible root widgets.' );
		$denied = Conversion::run( $id, 'unplaced', true, $plan['token'] );
		$assert( is_wp_error( $denied ) && $denied->get_error_code() === 'so_recover_draft', 'The request could overwrite the original.' );
		$stale = Conversion::run( $id, 'unplaced', false, 'stale' );
		$assert( is_wp_error( $stale ) && $stale->get_error_code() === 'so_conversion_stale', 'The request could use an outdated review.' );
		$target = Conversion::run( $id, 'unplaced', false, $plan['token'] );
		$assert( $target, 'No recovery draft for ' . $case );
		$ids[] = $target;
		$assert( $target !== $id && get_post_status( $target ) === 'draft' && get_post( $target )->post_password === 'map', 'Recovery must preserve the password and make a separate draft.' );
		$assert( Documents::read( $id ) === $source && get_post_field( 'post_modified_gmt', $id ) === $dates && ! metadata_exists( 'post', $id, Documents::BACKUP ), 'Original document was changed.' );
		$copy = Conversion::describe( $target );
		$assert( ! isset( $copy['choices']['unplaced'] ) && ! empty( $copy['choices']['refresh'] ), 'Draft cannot be edited normally.' );
		$saved = $copy['layout'] ?? $copy['copies']->layouts()[0];
		if ( $case === 'nested' || $case === 'recursive' ) {
			$saved = Layout::decode( $saved['widgets'][0]['panels_data'] );
			$assert( isset( $saved['widgets'][9]['info'], $copy['choices']['nested'] ) && ! isset( $saved['widgets'][9]['panels_info'] ), 'The review draft must leave a dormant child hidden until requested.' );
			$restored = Conversion::run( $target, 'nested', false, $copy['token'] );
			$assert( $restored, 'A second, explicit recovery should display the hidden child.' );
			$ids[]  = $restored;
			$after  = Conversion::describe( $restored );
			$active = $after['layout'] ?? $after['copies']->layouts()[0];
			$child  = Layout::decode( $active['widgets'][0]['panels_data'] );
			$assert( $child['widgets'][9]['panels_info'] === $saved['widgets'][9]['info'] && ! isset( $after['choices']['nested'] ), 'The second draft should preserve the recovered position and activate only the hidden marker.' );
			$assert( $copy['state'] === Documents::read( $target ) && $source === Documents::read( $id ), 'Explicit recovery must preserve both earlier documents.' );
		}
		$assert( $saved['grids'][3]['label'] === $expected['grids'][3]['label'] && $saved['extension'] === $original['extension'], 'The review row or its extension data did not round-trip.' );
		foreach ( $original['widgets'] as $key => $widget ) {
			$actual = $saved['widgets'][ $key ] ?? array();
			$assert( $actual['text'] === $widget['text'] && Layout::info( $actual )['widget_id'] === Layout::info( $widget )['widget_id'], 'Lost widget ' . $key . ' in ' . $case );
		}
		if ( in_array( $case, array( 'mixed', 'recursive' ), true ) ) {
			$body = $copy['state']['content'];
			$assert( strpos( $body, $prefix ) === 0 && substr( $body, -strlen( $suffix ) ) === $suffix, 'Other blocks changed.' );
		}
	}
} finally {
	foreach ( $ids as $id ) {
		wp_delete_post( $id, true );
	}
}
WP_CLI::success( $checks . ' widget placement recovery checks passed.' );
