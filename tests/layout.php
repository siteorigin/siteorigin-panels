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
set_error_handler(
	static function ( $severity, $message ) {
		throw new RuntimeException( $message );
	},
	E_WARNING
);
try {
	$limit = (string) PHP_INT_MAX;
	$above = substr( $limit, 0, -1 ) . '8';
	foreach ( array( $above, $limit . '0', '0', -1, true, 1.5, ' 12', '12 ', '2e2', '+10', "10\n", '12.0', array( 12 ) ) as $value ) {
		expectLayout( Layout::positiveInt( $value ) === 0 && Layout::positiveInt( $value, true ) === 0, 'Ignore malformed or out-of-range numbers without conversion warnings.' );
	}
	expectLayout( Layout::positiveInt( '00012' ) === 0 && Layout::positiveInt( '00012', true ) === 12, 'Only old media fields allow padded numbers.' );
	expectLayout( Layout::positiveInt( $limit ) === PHP_INT_MAX && Layout::positiveInt( '000' . $limit, true ) === PHP_INT_MAX, 'Accept the largest integer supported by this PHP build.' );
} finally {
	restore_error_handler();
}
echo "Layout tests passed\n";
