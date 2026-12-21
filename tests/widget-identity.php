<?php
/** Stored PHP class names can differ in case. Factory aliases remain exact. */
use SiteOrigin\Panels\EditorCopy;
use SiteOrigin\Panels\Layout;
use SiteOrigin\Panels\NestedPlacement;
use SiteOrigin\Panels\PlacementRecovery;
use SiteOrigin\Panels\Portable;
use SiteOrigin\Panels\PortableBlocks;
use SiteOrigin\Panels\Sidebars;
use SiteOrigin\Panels\WidgetHistory;
use SiteOrigin\Panels\Widgets;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Requires a disposable WordPress site and a local administrator.' );
}
$checks  = 0;
$expect  = static function ( $test, $note ) use ( &$checks ) {
	if ( ! $test ) {
		throw new RuntimeException( $note );
	}
	++$checks;
};
$place   = static function ( $class ) {
	return array(
		'class' => $class,
		'grid'  => 0,
		'cell'  => 0,
	);
};
$sheet   = static function ( $widgets ) {
	return array(
		'grids'      => array( array( 'cells' => 1 ) ),
		'grid_cells' => array(
			array(
				'grid'   => 0,
				'weight' => 1,
			),
		),
		'widgets'    => $widgets,
	);
};
$body    = '<!-- wp:paragraph --><p>Returning tide</p><!-- /wp:paragraph --><!-- wp:latest-posts /-->';
$plain   = array(
	'panels_info' => $place( 'wp_widget_text' ),
	'text'        => 'Oyster beds',
	'title'       => '',
	'filter'      => false,
);
$html    = array(
	'panels_info' => $place( 'wP_wiDgEt_Custom_html' ),
	'content'     => '<p>Whale watching</p>',
	'title'       => '',
);
$block   = array(
	'panels_info' => $place( 'Wp_Widget_block' ),
	'content'     => $body,
);
$hidden  = array(
	'info' => $place( 'wp_widget_text' ),
	'text' => 'Old hidden note',
);
$child   = $sheet( array( $plain, $html, $block, $hidden ) );
$name    = 'SiteOrigin_panels_widgets_LayOut';
$wrapper = array(
	'panels_info' => $place( $name ),
	'builder_id'  => 'tide',
	'panels_data' => wp_json_encode( $child ),
);
$doc     = $sheet( array( $wrapper ) );
$expect( Layout::isBuilderWidget( '\\' . $name ) && Layout::isBuilderWidget( '&#92;' . $name ), 'A leading namespace marker hid a builder.' );
$expect( ! Layout::isBuilderWidget( '' ) && ! Layout::isBuilderWidget( null ) && ! Layout::isBuilderWidget( 'Company\\' . $name ), 'An unrelated widget was interpreted as a builder.' );
$expect( Widgets::registered( 'wp_widget_text' ) instanceof WP_Widget_Text && Widgets::registered( $name ) instanceof SiteOrigin_Panels_Widgets_Layout, 'The PHP registry did not resolve the original class.' );
$expect( PortableBlocks::contains( $sheet( array( $block ) ) ), 'A case variant bypassed the live-content check.' );
$expect( PortableBlocks::contains( $doc ), 'The check missed a nested Block widget.' );
$expect( NestedPlacement::available( $doc ), 'The recovery tool missed the historic child.' );
$expect( ! NestedPlacement::available( NestedPlacement::recover( $doc ) ), 'The explicit recovery did not update the child.' );
$expect( ( new WidgetHistory( array( 16 => $wrapper ) ) )->previous( 0, $wrapper ) === $wrapper, 'A builder moved from an earlier keyed entry lost its history.' );
$view = EditorCopy::layout( $doc );
$expect( $view['widgets'][0]['panels_data'] === $child, 'The editor did not receive the original nested layout.' );
$copy = Portable::layout( $doc );
foreach ( array( 'Oyster beds', 'Whale watching', 'Returning tide' ) as $label ) {
	$expect( strpos( $copy, $label ) !== false, 'An inactive widget lost ' . $label );
}
$expect( strpos( $copy, 'Old hidden note' ) === false, 'The inactive copy surfaced a dormant child.' );
$changed                                      = $doc;
$invalid                                      = $child;
$invalid['widgets'][0]['panels_info']['grid'] = 14;
$changed['widgets'][0]['panels_data']         = $invalid;
$expect( ! Layout::complete( $changed ), 'A malformed child was considered complete.' );
$review = PlacementRecovery::review( 'builder', array( 'layout' => $changed ) );
$expect( $review && $review->changes() && Layout::complete( $review->document() ), 'An old builder name prevented a placement review.' );
$expect( $changed['widgets'][0]['panels_data'] === $invalid, 'The placement review altered the original child.' );
$changed['widgets'][0]['panels_info']['class'] = 'Company_Layout';
$expect( Layout::complete( $changed ) === $changed, 'An unrelated plugin owns its own panels_data field.' );
$prepared = Widgets::prepare( $doc );
$item     = $prepared['widgets'][0];
$expect( $item['panels_info']['class'] === $name && $item['builder_id'] === 'tide', 'A validated write renamed the wrapper.' );
$expect( $item['panels_data']['widgets'][0]['panels_info']['class'] === 'wp_widget_text' && $item['panels_data']['widgets'][2]['content'] === $body, 'A prepared child lost its original class or block document.' );
$expect( NestedPlacement::available( $prepared ), 'Validating the layout published an old hidden widget.' );
$ids = Sidebars::single()->generate_sidebar_widget_ids( $prepared['widgets'], 42 );
$expect( ( $ids[0]['panels_data']['widgets'][0]['so_sidebar_emulator_id'] ?? '' ) === 'text-4220000', 'A child was missing from the projected sidebar.' );
$expect( ! isset( $ids[0]['panels_data']['widgets'][3]['so_sidebar_emulator_id'] ), 'A dormant child was registered.' );
$variant                            = $child;
$variant['widgets']                 = array(
	5 => $plain,
	3 => $html,
);
$keyed                              = $doc;
$keyed['widgets'][0]['panels_data'] = $variant;
$expect( isset( Layout::order( $keyed )['nested'] ), 'No nested order was recorded.' );
$button   = array(
	'text' => 'Board the ferry',
	'url'  => 'https://example.org/ferry/',
);
$expected = Portable::widget( 'SiteOrigin_Widget_Button_Widget', $button );
$expect( strpos( $expected, 'Board the ferry' ) !== false && Portable::widget( 'siteorigin_widget_button_widget', $button ) === $expected, 'The fallback needs the same link when the provider is off.' );
$expect( Portable::widget( 'example_siteorigin_widget_button_widget', $button ) === '', 'A different provider must own its own display fields.' );
$expect( Widgets::displayClass( 'siteorigin_panels_widgets_image' ) === 'SiteOrigin_Panels_Widgets_Image', 'A hidden original widget lost its class.' );
$expect( Widgets::registered( 'amp_widget_text' ) === Widgets::registered( 'AMP_Widget_Text' ), 'The earlier AMP Text alias lost its replacement.' );
foreach ( Widgets::CALENDARS as $calendar ) {
	$expected = Widgets::registered( $calendar );
	$expect( $expected && Widgets::registered( strtolower( $calendar ) ) === $expected, 'A translated calendar lost its alias.' );
}
$factory = $GLOBALS['wp_widget_factory'];
$key     = 'WP_wIDGET_custom_html';
$alias   = $factory->widgets[ $key ] ?? null;
try {
	$factory->widgets[ $key ] = new WP_Widget_Calendar();
	$expect( Widgets::registered( $key ) === $factory->widgets[ $key ], 'An exact factory key must still win over a similar PHP class.' );
	$expect( Widgets::displayClass( $key ) === $key && strpos( Portable::widget( $key, array( 'content' => 'Wrong widget' ) ), 'Wrong widget' ) === false, 'An explicit alias used the wrong portable content.' );
} finally {
	if ( $alias === null ) {
		unset( $factory->widgets[ $key ] );
	} else {
		$factory->widgets[ $key ] = $alias;
	}
}
WP_CLI::success( "$checks widget identity checks passed." );
