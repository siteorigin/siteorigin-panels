<?php
/** Empty pane values are accepted only where old Layout Builder forms produced them. */
use SiteOrigin\Panels\Layout;
use SiteOrigin\Panels\Widgets;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a local administrator test account.' );
}
$checks   = 0;
$expect   = static function ( $ok, $note ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $note );
	}
	++$checks;
};
$document = static function ( $payload ) {
	return array(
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
					'class'     => 'SiteOrigin_Panels_Widgets_Layout',
					'grid'      => 0,
					'cell'      => 0,
					'widget_id' => 'bay',
				),
				'builder_id'  => 'shore',
				'panels_data' => $payload,
			),
		),
	);
};
$reject   = static function ( $payload, $old = null ) use ( $expect, $document ) {
	$refused = false;
	try {
		Widgets::prepare( $document( $payload ), $old );
	} catch ( InvalidArgumentException $bad ) {
		$refused = true;
	}
	$expect( $refused, 'Invalid nested replacement was accepted.' );
};
$expect( Layout::decode( '""' ) === null, 'No empty sentinel in a page or import.' );
$empty   = Layout::emptyLayout();
$created = Widgets::prepare( $document( '""' ) );
$expect( $created['widgets'][0]['panels_data'] === $empty, 'Nested form did not start empty.' );
$expect( Widgets::prepare( $created, $created ) === $created, 'Second save changed the empty pane.' );
$loaded = $document( wp_json_encode( $created ) );
$reject( '""', $loaded );
$expect( Widgets::prepare( $document( $empty ), $loaded )['widgets'][0]['panels_data'] === $empty, 'An explicit clear must still work.' );
foreach ( array( null, 'null', '', false, 'false', ' "" ', '{"grids":', array( 'widgets' => array() ), 'legacy "<aside>opaque</aside>" \\ item' ) as $invalid ) {
	$reject( $invalid );
	$reject( $invalid, $loaded );
	$old                                       = $document( $invalid );
	$new                                       = $old;
	$new['widgets'][0]['panels_info']['label'] = 'Renamed';
	foreach ( array( true, false ) as $restricted ) {
		$kept = Widgets::prepare( $new, $old, $restricted );
		$expect( $kept === $new, 'Editing outer metadata changed unreadable pane bytes.' );
	}
	$new['widgets'][0]['panels_info']['widget_id'] = 'different';
	$refused                                       = false;
	try {
		Widgets::prepare( $new, $old );
	} catch ( InvalidArgumentException $error ) {
		$refused = true;
	}
	$expect( $refused, 'Unrelated widget reused an unreadable pane.' );
}
$instance = new SiteOrigin_Panels_Widgets_Layout();
$test     = array( 'panels_data' => '""' );
$expect( $instance->update( $test, array() )['panels_data'] === $empty, 'New WordPress widget cannot open an empty pane.' );
$expect( $instance->update( $test, $loaded['widgets'][0] ) === $loaded['widgets'][0], 'An empty sentinel erased an existing WordPress widget.' );
WP_CLI::success( "$checks nested layout checks passed." );
