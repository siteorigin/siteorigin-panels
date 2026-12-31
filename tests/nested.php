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
// A new block submitted twice without reloading has not seen its generated
// nested ID. A later duplicate may occur before or after the original.
$unsaved = $document( $empty );
unset( $unsaved['widgets'][0]['builder_id'] );
$first = Widgets::prepare( $unsaved );
$id    = $first['widgets'][0]['builder_id'];
$expect( is_string( $id ) && $id !== '' && Layout::identifier( $id ) === $id, 'No valid nested ID on first save.' );
$expect( Widgets::prepare( $unsaved, $first ) === $first, 'A subsequent save rotated the original ID.' );
$blank                             = $unsaved;
$blank['widgets'][0]['builder_id'] = '';
$expect( Widgets::prepare( $blank, $first )['widgets'][0]['builder_id'] !== $id, 'Explicitly resetting the ID reused the prior value.' );
$moved                          = $unsaved;
$moved['widgets']               = array( 103 => $unsaved['widgets'][0] );
$moved['widgets'][103]['title'] = 'Coast path';
$prior                          = $first;
$prior['widgets']               = array( 103 => $first['widgets'][0] );
$sparse                         = Widgets::prepare( $moved, $prior );
$expect( $sparse['widgets'][103]['builder_id'] === $id, 'An edit to a sparse layout lost the original ID.' );
$expect( Widgets::prepare( $unsaved, $sparse ) === $first, 'Moving a sparse widget into a list rotated its ID.' );
foreach ( array( false, true ) as $reverse ) {
	$original          = $reverse ? 1 : 0;
	$copy              = 1 - $original;
	$pair              = $unsaved;
	$pair['widgets'][] = $unsaved['widgets'][0];
	$pair['widgets'][ $copy ]['panels_info']['widget_id'] = 'sand';
	$added = Widgets::prepare( $pair, $sparse );
	$expect( $added['widgets'][ $original ]['builder_id'] === $id && $added['widgets'][ $copy ]['builder_id'] !== $id, 'A new copy and the original shared an ID.' );
	$expect( Widgets::prepare( $pair, $added ) === $added, 'A subsequent copy edit changed either generated ID.' );
	// Some older clipboard implementations duplicate the widget_id too.
	$pair['widgets'][ $copy ]['panels_info']['widget_id'] = 'bay';
	$clones = Widgets::prepare( $pair, $sparse );
	$expect( $clones['widgets'][ $original ]['builder_id'] !== $clones['widgets'][ $copy ]['builder_id'], 'Repeated widget IDs allocated the same builder ID.' );
	$pair['widgets'][ $copy ]['builder_id'] = $id;
	$explicit                               = Widgets::prepare( $pair, $sparse );
	$expect( $explicit['widgets'][ $copy ]['builder_id'] === $id && $explicit['widgets'][ $original ]['builder_id'] !== $id, 'A generated ID collided with an explicit ID.' );
}
$untrusted                             = $first;
$untrusted['widgets'][0]['builder_id'] = 'invalid id';
$expect( Widgets::prepare( $unsaved, $untrusted )['widgets'][0]['builder_id'] !== 'invalid id', 'An invalid historical ID was reused.' );
$expect( Widgets::prepare( $unsaved, null, false, 0, array(), null, $first )['widgets'][0]['builder_id'] !== $id, 'A new block borrowed an ID from its order source.' );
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
// A disabled child field is omitted by the browser. Outer extension
// controls should still be editable, even if the child can only be read
// by an older plugin on a different site.
$settings = array(
	'title'       => 'New survey',
	'builder_id'  => 'client-supplied',
	'panel_label' => 'Bay <iframe src="https://example.org/"></iframe>',
	'notes'       => array( 'featured' => false ),
);
foreach ( array( $loaded, wp_json_encode( $loaded ), '{"grids":', '""', array() ) as $protected ) {
	$existing = array(
		'builder_id'  => 'earlier',
		'panels_data' => $protected,
		'archived'    => array( 'key' => 'Older add-on' ),
	);
	$result   = $instance->update( $settings, $existing );
	$expect( $result['panels_data'] === $protected && $result['archived'] === $existing['archived'], 'The hidden child or an absent extension value changed.' );
	$expect( ( $result['title'] ?? null ) === 'New survey' && $result['notes'] === $settings['notes'], 'A disabled inner builder discarded an unrelated setting.' );
	$expect( $result['panel_label'] === 'Bay ', 'Sanitize new settings without running the hidden layout through widget updates.' );
	$expect( ! empty( $result['builder_id'] ) && ! in_array( $result['builder_id'], array( 'earlier', 'client-supplied' ), true ), 'A Widgets screen update needs an independent builder ID.' );
	foreach ( array( 'false', '{', false, null, '1234' ) as $invalid ) {
		$expect( $instance->update( $settings + array( 'panels_data' => $invalid ), $existing ) === $existing, 'An explicitly broken submission changed a widget.' );
	}
}
$created = $instance->update( $settings + array( 'panels_data' => $empty ), array() );
$expect( $created['panels_data'] === $empty && $created['title'] === 'New survey' && $created['builder_id'] !== $settings['builder_id'], 'New widgets should retain validated outer fields.' );
$expect( $instance->update( array( 'title' => 'No child' ), array() )['panels_data'] === array(), 'A new locked widget can be saved before it has a layout.' );
// Exercise WordPress's real Widgets screen callback. Keep its option
// in memory so the test cannot alter an installed sidebar.
$priorPost = $_POST;
$record    = array(
	'builder_id'  => 'south',
	'panels_data' => wp_json_encode( $loaded ),
	'caption'     => 'Old notes',
);
$saved     = null;
$read      = static function () use ( $record ) {
	return array(
		250            => $record,
		251            => $record,
		'_multiwidget' => 1,
	);
};
$save      = static function ( $new, $old ) use ( &$saved ) {
	$saved = $new;
	return $old;
};
$input     = 'widget-' . $instance->id_base;
$name      = $instance->option_name;
add_filter( 'pre_option_' . $name, $read, 100 );
add_filter( 'pre_update_option_' . $name, $save, 100, 2 );
try {
	$label = "Sea captain's log \\ 霧";
	$_POST = array( $input => array( 250 => array( 'caption' => wp_slash( $label ) ) ) );
	$instance->update_callback();
	$expect( isset( $saved[250] ) && $saved[250]['caption'] === $label, 'WordPress must persist changes to the unlocked extension control.' );
	$expect( $saved[250]['panels_data'] === $record['panels_data'] && $saved[251] === $record, 'Preserve the exact disabled field and leave adjacent instances alone.' );
	$expect( $saved[250]['builder_id'] !== $saved[251]['builder_id'], 'Edited duplicates must render under separate IDs.' );
} finally {
	$_POST = $priorPost;
	remove_filter( 'pre_option_' . $name, $read, 100 );
	remove_filter( 'pre_update_option_' . $name, $save, 100 );
}
WP_CLI::success( "$checks nested layout checks passed." );
