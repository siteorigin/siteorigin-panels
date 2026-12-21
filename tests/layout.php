<?php
use SiteOrigin\Panels\Layout;
require_once __DIR__ . '/../src/Layout.php';

function expectLayout( $ok, string $case ) {
	if ( ! $ok ) {
		throw new RuntimeException( $case );
	}
}

$example = array(
	'grids'      => array( array( 'label' => 'intro' ), array( 'cells' => 1 ) ),
	'grid_cells' => array( array( 'grid' => 0 ), array( 'grid' => '0' ), array( 'grid' => 1 ) ),
	'widgets'    => array(
		array(
			'info' => array(
				'grid'  => '1',
				'cell'  => '0',
				'class' => 'Vendor&#92;Card',
			),
			'text' => '0',
		),
		array(
			'panels_info' => array(
				'grid'  => 0,
				'cell'  => 1,
				'class' => 'WP_Widget_Text',
			),
			'theme'       => array( 'custom' => true ),
		),
	),
	'future'     => array( 'extension' => array() ),
);
expectLayout( Layout::validate( $example ) === $example, 'Preserve extension fields and order' );
expectLayout( Layout::decode( json_encode( json_encode( $example ) ) ) === $example, 'Old JSON exports' );
$rows = Layout::tree( $example );
expectLayout( $rows[1]['cells'][0]['widgets'][0]['panels_info']['class'] === 'Vendor\\Card', 'Namespaced widget' );
expectLayout( $rows[0]['cells'][1]['widgets'][0]['panels_info']['widget_index'] === 1, 'Widget index' );
expectLayout( ! isset( $example['widgets'][0]['panels_info'] ), 'Rendering does not rewrite the input' );
expectLayout( Layout::validate( Layout::emptyLayout() ) !== null, 'Empty layout' );
expectLayout( Layout::validate( array( 'grids' => array() ) ) === null, 'No partial document' );
expectLayout( Layout::validate( $example + array( 'version' => 1 ) )['version'] === 1, 'Preserve version' );
foreach ( array( -1, 2, 1.25, null, '', '2', array(), 'text', true ) as $value ) {
	$doc                                      = $example;
	$doc['widgets'][1]['panels_info']['cell'] = $value;
	expectLayout( Layout::validate( $doc ) === null, 'No orphaned widget' );
}
$keyed = array(
	'grids'      => array( '旧' => array() ),
	'grid_cells' => array( array( 'grid' => '旧' ) ),
);
expectLayout( Layout::validate( $keyed ) === null && Layout::validate( $keyed, true ) !== null, 'Historical row IDs' );
expectLayout( Layout::forWrite( $keyed ) === null, 'No new arbitrary indexes' );
expectLayout( Layout::forWrite( $keyed, $keyed ) !== null, 'Allow a known layout to retain keys' );
$sparse = $example;
unset( $sparse['widgets'][0] );
expectLayout( Layout::forWrite( $sparse, $example ) === null, 'Never treat a partial submission as a widget deletion' );
expectLayout( Layout::forWrite( $sparse, $sparse ) === $sparse, 'Keep the numbering on an older sparse layout' );
expectLayout( Layout::identifier( 'a-b_4/東京' ) === 'a-b_4東京', 'Preserve Unicode selectors' );
echo "Layout tests passed\n";
