<?php
/** Validate configuration supplied to both editor shells by themes. */
use SiteOrigin\Panels\EditorDefaults;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a local administrator test account.' );
}
$checks   = 0;
$expect   = static function ( $ok, $message ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
$actions  = array( 'row' => array( 'copy' ) );
$defaults = EditorDefaults::options( $actions );
$expect( (float) array_sum( array_column( $defaults['default_columns'], 'weight' ) ) === 1.0, 'Default columns do not cover the row.' );
$expect( $defaults['contextual']['actions'] === $actions, 'Actions should be shared with old extensions.' );
$expect( $defaults['row_color']['migrations'][1] === $defaults['row_color']['default'], 'Missing numeric row migration.' );
$custom  = array(
	'default_row_columns'        => array( array( 'weight' => 1 ) ),
	'contextual_default_widgets' => array( 'WP_Widget_Text' ),
	'admin_row_colors_migration' => array( 6 => 'sunset' ),
	'admin_row_colors_default'   => 'sunset',
	'wpcolorpicker_options'      => array( 'palettes' => array( '#4922cc' ) ),
	'live_editor_swap_widgets'   => array( 'WP_Widget_Custom_HTML', false ),
	'column_sizes'               => array( 2 => array( array( 11.111, 88.889 ), array( 1 ), array( 'bad', -1 ) ) ),
);
$filters = array();
try {
	foreach ( $custom as $key => $value ) {
		$filters[ $key ] = static function () use ( $value ) {
			return $value;
		};
		add_filter( 'siteorigin_panels_' . $key, $filters[ $key ] );
	}
	$config = EditorDefaults::options();
	$expect( $config['default_columns'] === $custom['default_row_columns'], 'The default row selector was ignored.' );
	$expect( $config['contextual']['default_widgets'] === $custom['contextual_default_widgets'], 'Widget shortcuts were reset.' );
	$expect( $config['row_color']['migrations'][6] === $config['row_color']['default'], 'The custom row migration was lost.' );
	$expect( $config['wpColorPickerOptions'] === $custom['wpcolorpicker_options'], 'The theme palette was lost.' );
	$expect( $config['live_editor_swap_widgets'] === array( 'WP_Widget_Custom_HTML' ), 'Unusable preview targets should be dropped.' );
	$expect( $config['column_sizes'] === array( 2 => array( array( 11.11, 88.89 ) ) ), 'Incomplete choices were offered or ratios lost precision.' );
	WP_CLI::success( "$checks editor default checks passed." );
} finally {
	foreach ( $filters as $key => $callback ) {
		remove_filter( 'siteorigin_panels_' . $key, $callback );
	}
}
