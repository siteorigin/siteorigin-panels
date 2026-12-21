<?php
/** Reconnect only a complete set of column indexes in a separate draft. */
use SiteOrigin\Panels\Conversion;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Layout;
use SiteOrigin\Panels\PlacementRecovery;
use SiteOrigin\Panels\RowReferences;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a disposable administrator fixture.' );
}
$checks = 0;
$verify = static function ( $ok, $message ) use ( &$checks ) {
	if ( ! $ok || is_wp_error( $ok ) ) {
		throw new RuntimeException( $message . ( is_wp_error( $ok ) ? ' ' . $ok->get_error_message() : '' ) );
	}
	++$checks;
};
$item   = static function ( $label, $grid, $cell, $key = 'panels_info' ) {
	return array(
		'text' => $label,
		$key   => array(
			'class'     => 'WP_Widget_Text',
			'grid'      => $grid,
			'cell'      => $cell,
			'widget_id' => $label,
		),
	);
};
$good   = array(
	'grids'      => array(
		array(
			'cells' => 1,
			'label' => 'Dunes',
		),
		array(
			'cells' => '2',
			'style' => array( 'background' => '#0cf' ),
		),
	),
	'grid_cells' => array(
		'first'  => array(
			'grid'  => 0,
			'index' => 0,
		),
		'second' => array(
			'grid'   => 1,
			'index'  => 0,
			'weight' => 0.25,
		),
		'third'  => array(
			'grid'   => 1,
			'index'  => '1',
			'weight' => 0.75,
			'extra'  => array( 'tag' => '北' ),
		),
	),
	'widgets'    => array(
		7      => $item( 'Rocks', 0, 0 ),
		'cape' => $item( 'Cape', 1, '0' ),
		18     => $item( 'Bay', 1, 1, 'info' ),
	),
	'addon'      => array( 3 => array( false, '٠', '07' ) ),
);
$draft  = static function ( $doc ) {
	return PlacementRecovery::review( 'builder', array( 'layout' => $doc ) );
};
$verify( ! RowReferences::reconnect( $good ) && ! $draft( $good ), 'A complete document has no repair.' );
$named = $good;
foreach ( array( 'second', 'third' ) as $key ) {
	$named['grid_cells'][ $key ]['grid'] = '岬-2';
}
$named['widgets']['cape']['panels_info']['grid'] = '岬-2';
$named['widgets'][18]['info']['grid']            = '岬-2';
$verify( $good === RowReferences::reconnect( $named ), 'Resolve both widget generations without reindexing records.' );
$verify( ! Layout::forWrite( $named, $named ) && ! Layout::validate( $named, true ), 'Ordinary saves must still refuse orphan references.' );
$one = $good;
unset( $one['grid_cells']['third']['grid'] );
$restored                                = $one;
$restored['grid_cells']['third']['grid'] = 1;
$verify( $restored === RowReferences::reconnect( $one ), 'Append the missing reference without changing the order of surviving fields.' );
foreach ( array( 'width', 'gap', 'missing', 'column', 'index', 'partial', 'ambiguous', 'conflict', 'invalid', 'marker', 'field', 'name', 'audience' ) as $case ) {
	$bad = $named;
	switch ( $case ) {
		case 'width':
			$bad['grids'][1]['cells'] = '400000000000000000000';
			break;
		case 'gap':
			unset( $bad['grid_cells']['second'] );
			break;
		case 'missing':
			unset( $bad['grid_cells']['third']['index'] );
			break;
		case 'column':
			$bad['grid_cells']['third']['index'] = 0;
			break;
		case 'index':
			$bad['grid_cells']['second']['index'] = '00';
			break;
		case 'partial':
			$bad['grid_cells']['second']['grid'] = 'south';
			break;
		case 'ambiguous':
			$bad['grid_cells']['first']['grid'] = '岬-2';
			break;
		case 'conflict':
			$bad['grid_cells']['third']['grid'] = 0;
			break;
		case 'invalid':
			$bad['widgets']['cape']['panels_info']['cell'] = '1e0';
			break;
		case 'marker':
			$bad['widgets'][18]['panels_info'] = null;
			break;
		case 'field':
			$bad['grid_cells']['third']['grid'] = array( '岬-2' );
			break;
		case 'name':
			$bad['widgets'][18]['info']['grid'] = 'north';
			break;
		case 'audience':
			$bad['grids'][1]['style']['disable_logged_in'] = true;
			break;
	}
	$verify( ! $draft( $bad ), 'Recovery must reject ' . $case );
}
$ordinal          = $good;
$ordinal['grids'] = array(
	4      => $good['grids'][0],
	'wide' => $good['grids'][1],
);
$copy             = $draft( $ordinal );
$verify( $copy && $copy->reconnected() && 0 === $copy->count(), 'A complete ordinal map needs no review row.' );
$resolved = $copy->document();
$verify(
	$resolved['grids'] === $ordinal['grids'] && $resolved['grid_cells']['first']['grid'] === 4 &&
	$resolved['widgets'][18]['info']['grid'] === 'wide' && $resolved['widgets'][7]['panels_info']['grid'] === 4,
	'Keep original row keys and translate every ordinal reference.'
);
$verify( ! $draft( $resolved ), 'A corrected layout must be idempotent.' );
$nested                 = Layout::emptyLayout();
$nested['grids'][]      = array( 'cells' => 1 );
$nested['grid_cells'][] = array(
	'grid'   => 0,
	'weight' => 1,
);
$nested['widgets'][]    = array(
	'panels_info' => array(
		'grid'      => 0,
		'cell'      => 0,
		'class'     => 'SiteOrigin_Panels_Widgets_Layout',
		'widget_id' => 'shore',
	),
	'panels_data' => wp_json_encode( $named ),
	'builder_id'  => 'shore',
);
$verify( $draft( $nested )->hidden() && $draft( $nested )->document()['widgets'][0]['panels_data'] === $good, 'Nested placement stays dormant after a row repair.' );
$block  = static function ( $doc ) {
	return '<!-- wp:' . Editor::BLOCK . ' ' . wp_json_encode( array( 'panelsData' => $doc ) ) . ' /-->';
};
$prefix = "<!-- wp:paragraph -->\n<p>Coast</p>\n<!-- /wp:paragraph -->\n";
$other  = "\n" . $block( $good );
$ids    = array();
try {
	foreach ( array( 'builder', 'block', 'mixed', 'combined', 'restricted' ) as $case ) {
		$body = $block( $named );
		if ( 'builder' === $case ) {
			$body = '<p>Saved text</p>';
		} elseif ( 'restricted' === $case ) {
			$body = '<!-- wp:group {"siteoriginPremium":{"disable_logged_out":true}} --><div class="wp-block-group">' . $body . '</div><!-- /wp:group -->';
		} elseif ( 'mixed' === $case || 'combined' === $case ) {
			$body = $prefix . $body . $other;
		}
		if ( 'combined' === $case ) {
			$lost                                      = $good;
			$lost['widgets'][7]['panels_info']['cell'] = 44;
			$body                                     .= "\n" . $block( $lost );
		}
		$id    = wp_insert_post(
			array(
				'post_title'  => 'Column review',
				'post_type'   => 'page',
				'post_status' => 'draft',
			)
		);
		$ids[] = $id;
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_content' => $body ), array( 'ID' => $id ) );
		clean_post_cache( $id );
		if ( 'builder' === $case ) {
			update_post_meta( $id, 'panels_data', wp_slash( $named ) );
		}
		$source = Documents::read( $id );
		$plan   = Conversion::describe( $id );
		$verify( $plan, 'Plan ' . $case );
		if ( 'restricted' === $case ) {
			$verify( ! $plan['placement'] && is_wp_error( Conversion::run( $id, 'references' ) ), 'A restricted ancestor blocks reconnection.' );
			continue;
		}
		$target = 'combined' === $case ? 'unplaced' : 'references';
		$verify( isset( $plan['choices'][ $target ] ) && $plan['placement']->reconnected() && ! isset( $plan['choices']['portable'] ), 'Missing draft option for ' . $case );
		$verify( is_wp_error( Conversion::run( $id, $target, true, $plan['token'] ) ), 'No in-place repair.' );
		$verify( is_wp_error( Conversion::run( $id, $target, false, 'outdated' ) ), 'No repair from a stale view.' );
		$copy = Conversion::run( $id, $target, false, $plan['token'] );
		$verify( $copy, 'Create a ' . $case . ' draft.' );
		$ids[] = $copy;
		$verify( 'draft' === get_post_status( $copy ) && $source === Documents::read( $id ) && $copy !== $id, 'Never overwrite the source.' );
		$review = Conversion::describe( $copy );
		$verify( ! $review['placement'] && isset( $review['choices']['refresh'] ), 'A repaired draft opens as an editable layout.' );
		$doc = $review['layout'] ?? $review['copies']->layouts()[0];
		// A classic save allocates sidebar identities for the new page.
		if ( 'builder' === $case ) {
			foreach ( $doc['widgets'] as $key => $widget ) {
				unset( $doc['widgets'][ $key ]['so_sidebar_emulator_id'], $doc['widgets'][ $key ]['option_name'] );
			}
		}
		$verify( $doc === $good, 'Retain row data, column order, placement keys and extension fields in ' . $case );
		if ( 'mixed' === $case ) {
			$verify( 0 === strpos( $review['state']['content'], $prefix ) && substr( $review['state']['content'], -strlen( $other ) ) === $other, 'Preserve unrelated content verbatim.' );
		}
		if ( 'combined' === $case ) {
			$verify( 3 === count( $review['copies']->layouts()[2]['grids'] ), 'Restore the other block in a separate review row.' );
		}
	}
} finally {
	foreach ( $ids as $id ) {
		wp_delete_post( $id, true );
	}
}
WP_CLI::success( $checks . ' checks for column recovery in separate drafts.' );
