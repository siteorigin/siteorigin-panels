<?php
/** Validate configuration supplied to both editor shells by themes. */
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\EditorDefaults;
use SiteOrigin\Panels\StyleFields;
use SiteOrigin\Panels\Widgets;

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
	$gallery = static function ( $schema ) {
		$schema['link_type']['default'] = 'file';
		$schema['columns']['minimum']   = '2';
		$schema['columns']['maximum']   = 6;
		$schema['size']['enum'][]       = 'coastal-panorama';
		$schema['note']                 = array( 'description' => 'Private schema notes' );
		return $schema;
	};
	add_filter( 'widget_media_gallery_instance_schema', $gallery );
	$units        = array();
	$measurements = static function ( $available ) use ( &$units ) {
		$units = $available;
		return array(
			5           => 'cm',
			9           => 'lh',
			'custom'    => 'cqi',
			'ratio'     => '%',
			'duplicate' => 'cm',
			'invalid'   => '3px',
			'bad'       => array(),
		);
	};
	add_filter( 'siteorigin_panels_style_get_measurements_list', $measurements );
	$calls = 0;
	$extra = static function () use ( &$calls ) {
		++$calls;
	};
	add_action( 'in_widget_form', $extra );
	try {
		Editor::enqueue();
	} finally {
		remove_action( 'in_widget_form', $extra );
		remove_filter( 'siteorigin_panels_style_get_measurements_list', $measurements );
		remove_filter( 'widget_media_gallery_instance_schema', $gallery );
		remove_filter( 'siteorigin_panels_editor_config', $observe, PHP_INT_MAX );
	}
	$expect( $calls === 0, 'The catalog should not initialize every widget extension.' );
	$expect( ! array_diff( array( 'px', '%', 'cm', 'rem', 'dvh', 'cqw' ), $units ), 'The editor must use the registered measurement units.' );
	$expect( $settings['measurements'] === array( 'cm', 'lh', 'cqi', '%' ), 'Custom units should keep their order and omit invalid or repeated values.' );
	foreach ( array( 'row', 'cell', 'widget' ) as $scope ) {
		$fields = StyleFields::definitions( $scope );
		$expect( $fields['background']['alpha'] && empty( $fields['font_color']['alpha'] ), 'Offer opacity only for enabled color fields.' );
		foreach ( array(
			'box_shadow'       => 'rgba(0,0,0,0.15)',
			'box_shadow_hover' => 'rgba(0,0,0,0.30)',
		) as $shadow => $default ) {
			$color = $fields[ $shadow ]['fields']['color'];
			$expect( $color['alpha'] && $color['default'] === $default, 'Shadow controls should show the renderer’s starting opacity.' );
		}
	}
	$endpoint = $settings['widgetExtensionAjax'] ?? ( $settings['widgetFormAjax'] ?? array() );
	$expect( ( $endpoint['url'] ?? '' ) === admin_url( 'admin-ajax.php' ) && wp_verify_nonce( $endpoint['nonce'] ?? '', 'siteorigin-widget-input' ), 'Additional native fields have no checked admin endpoint.' );
	$media = (array) $settings['mediaWidgets'];
	$expect( $settings['canUpload'] === current_user_can( 'upload_files' ), 'Only accounts with media permission can open the library.' );
	$expect( count( $media ) === 4 && ! isset( $media['WP_Widget_Text'] ), 'Only core media controls should receive media defaults.' );
	$expect( $media['WP_Widget_Media_Gallery']['link_type']['default'] === 'file' && in_array( 'coastal-panorama', $media['WP_Widget_Media_Gallery']['size']['enum'], true ), 'A gallery lost its filtered link target or thumbnail size.' );
	$expect( ! isset( $media['WP_Widget_Media_Gallery']['note'] ) && $media['WP_Widget_Media_Gallery']['ids'] === array( 'default' => array() ), 'Unexpected schema information reached the editor.' );
	$columns = $media['WP_Widget_Media_Gallery']['columns'];
	$expect( $columns['minimum'] === 2 && $columns['maximum'] === 6, 'Use the range offered by a filtered gallery schema.' );
	$expect( $media['WP_Widget_Media_Gallery']['columns']['default'] === 3 && $media['WP_Widget_Media_Audio']['loop']['default'] === false && $media['WP_Widget_Media_Image']['width']['default'] === 0, 'Keep the original types for empty or numeric media settings.' );
	$expect( $media['WP_Widget_Media_Audio']['preload']['default'] === 'none' && $media['WP_Widget_Media_Video']['preload']['default'] === 'metadata', 'Audio and video use different preload defaults.' );
	$image = Widgets::registered( 'WP_Widget_Media_Image' )->get_instance_schema();
	$expect( $media['WP_Widget_Media_Image']['size']['enum'] === array_values( $image['size']['enum'] ), 'The Image widget should offer the registered image sizes.' );
	$registry = $GLOBALS['wp_widget_factory']->widgets;
	try {
		foreach ( $registry as $key => $widget ) {
			if ( $widget instanceof WP_Widget_Media_Gallery ) {
				unset( $GLOBALS['wp_widget_factory']->widgets[ $key ] );
			}
		}
		$available = EditorDefaults::mediaWidgets();
		$expect( ! isset( $available['WP_Widget_Media_Gallery'] ) && count( $available ) === 3, 'An unregistered media widget should be omitted from the editor.' );
	} finally {
		$GLOBALS['wp_widget_factory']->widgets = $registry;
	}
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
