<?php
/** Validate configuration supplied to both editor shells by themes. */
use SiteOrigin\Panels\Editor;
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
	// Premium may append its own swatches, but the theme's first color must remain first.
	$expect( ( $config['wpColorPickerOptions']['palettes'][0] ?? null ) === '#4922cc', 'The theme palette was lost.' );
	$expect( $config['live_editor_swap_widgets'] === array( 'WP_Widget_Custom_HTML' ), 'Unusable preview targets should be dropped.' );
	$expect( $config['column_sizes'] === array( 2 => array( array( 11.11, 88.89 ) ) ), 'Incomplete choices were offered or ratios lost precision.' );
	$settings = array();
	$observe  = static function ( $values ) use ( &$settings ) {
		$settings = $values;
		return $values;
	};
	add_filter( 'siteorigin_panels_editor_config', $observe, PHP_INT_MAX );
	Editor::enqueue();
	remove_filter( 'siteorigin_panels_editor_config', $observe, PHP_INT_MAX );
	$expect( isset( $settings['previewStyles'] ) && in_array( get_stylesheet_uri(), $settings['previewStyles'], true ), 'Theme CSS missing from preview.' );
	$expect( ! in_array( '', $settings['previewStyles'], true ), 'Previews must omit empty stylesheet URLs.' );
	if ( defined( 'SOW_BUNDLE_VERSION' ) && defined( 'SOW_BUNDLE_BASE_FILE' ) ) {
		$canvas    = plugins_url( 'assets/front.css', SOW_BUNDLE_BASE_FILE );
		$available = version_compare( SOW_BUNDLE_VERSION, '2.0.0-dev', '>=' );
		$expect( in_array( $canvas, $settings['previewStyles'], true ) === $available && Editor::bundleCss() === ( $available ? $canvas : '' ), 'Only the newer Bundle ships a shared iframe stylesheet.' );
	} else {
		$expect( Editor::bundleCss() === '', 'A standalone editor has no companion stylesheet.' );
	}
	$expected = function_exists( 'wp_get_global_stylesheet' ) ? wp_get_global_stylesheet() : '';
	$expect( isset( $settings['previewThemeCss'] ) && substr( $settings['previewThemeCss'], 0, strlen( $expected ) ) === $expected, 'Global styles missing from the editor frame.' );
	if ( function_exists( 'wp_print_font_faces' ) ) {
		$fonts = SiteOrigin\Panels\Html::capture( 'wp_print_font_faces' );
		$extra = substr( $settings['previewThemeCss'], strlen( $expected ) );
		$expect( strpos( $extra, '<' ) === false && substr_count( $extra, '@font-face' ) === substr_count( $fonts, '@font-face' ), 'The preview must receive only font rules, with no HTML wrapper.' );
	}
	WP_CLI::success( "$checks editor default checks passed." );
} finally {
	foreach ( $filters as $key => $callback ) {
		remove_filter( 'siteorigin_panels_' . $key, $callback );
	}
}
