<?php
/** Provider scripts belong only to editors which have the matching widget. */
use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Widgets;
use SiteOrigin\Panels\WidgetControls;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a local administrator on a disposable site.' );
}
$checks      = 0;
$expect      = static function ( $ok, $message ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
$name        = 'WP_Widget_Black_Studio_TinyMCE';
$active      = Widgets::registered( $name );
$counterfeit = 'Not_A_Widget';
$config      = array(
	'widgets' => array(
		'WP_Widget_Archives' => array(),
		$counterfeit         => array(),
		$name                => array(),
	),
);
$info        = WidgetControls::adminForms( $config );
$expect( ! $active ? $info === $config : $info['widgetFormAjax']['only'] === array( $name ), 'Only an active Black Studio widget should opt in by default' );
$expect( WidgetControls::adminForms( array() ) === array(), 'The editor may omit its widget picker' );
$filter = static function () use ( $counterfeit ) {
	return array( 'WP_Widget_Archives', 'WP_Widget_Archives', 'WP_Widget_Calendar', $counterfeit, array(), false );
};
add_filter( 'siteorigin_panels_admin_widget_forms', $filter );
try {
	$routes = WidgetControls::adminForms( $config );
	$ajax   = $routes['widgetFormAjax'];
	$expect( $ajax['only'] === array( 'WP_Widget_Archives' ), 'Opt-in requires a registered and available widget' );
	$expect( $ajax['url'] === admin_url( 'admin-ajax.php' ), 'Use the WordPress admin form endpoint' );
	$expect( wp_verify_nonce( $ajax['nonce'], 'siteorigin-widget-input' ), 'The form action requires its nonce' );
	$all = $config + array( 'widgetFormAjax' => array( 'url' => admin_url( 'admin-ajax.php' ) ) );
	$expect( WidgetControls::adminForms( $all ) === $all, 'Preserve Widget Options site-wide selection' );
} finally {
	remove_filter( 'siteorigin_panels_admin_widget_forms', $filter );
}
$social = Widgets::registered( 'Jetpack_Widget_Social_Icons' );
WidgetControls::enqueue();
$expect( wp_script_is( 'jetpack-widget-social-icons-script', 'enqueued' ) === (bool) $social, 'Load the provider script only with its widget' );
$expect( wp_style_is( 'jetpack-widget-social-icons-admin', 'enqueued' ) === (bool) $social, 'Load the provider style with its widget' );
if ( $social ) {
	$expect( false !== has_action( 'admin_print_footer_scripts', array( $social, 'render_admin_js' ) ), 'Register the provider template' );
}

// Activate the real 1.x bundle to exercise a staged upgrade without Premium.
$bundle    = Widgets::registered( 'SiteOrigin_Widget_Editor_Widget' );
$older     = $bundle && defined( 'SOW_BUNDLE_VERSION' ) && version_compare( SOW_BUNDLE_VERSION, '2.0.0', '<' );
$event     = 'siteorigin_widgets_enqueue_admin_scripts_sow-editor';
$calls     = 0;
$secondary = static function () use ( &$calls ) {
	++$calls;
	echo 'Secondary widget output';
};
add_action( $event, $secondary );
try {
	$expect( ! wp_script_is( Editor::SCRIPT, 'enqueued' ), 'Run before opening the Page Builder editor' );
	WidgetControls::legacyBundle();
	$expect( ! $calls && ! wp_script_is( 'siteorigin-widget-admin', 'enqueued' ), 'Leave unrelated screens untouched' );
	wp_enqueue_script( Editor::SCRIPT );
	$level = ob_get_level();
	ob_start();
	WidgetControls::legacyBundle();
	$output = ob_get_clean();
	$expect( ob_get_level() === $level && $output === '', 'Field registration restores the output buffer and discards provider markup' );
	$expect( $calls === ( $older ? 1 : 0 ), 'Only the earlier bundle needs its widget scripts requested' );
	if ( $older ) {
		$expect( wp_script_is( 'siteorigin-widget-admin', 'enqueued' ) && wp_style_is( 'siteorigin-widget-admin', 'enqueued' ), 'The form can be opened without saving and reloading' );
		$expect( wp_script_is( 'so-tinymce-field', 'enqueued' ), 'Request scripts for the fields inside each registered widget' );
	}
} finally {
	wp_dequeue_script( Editor::SCRIPT );
	remove_action( $event, $secondary );
}

$key    = 'black_studio_tinymce_widget_additional_fields';
$legacy = static function () {
	return array( 'panels_info', 'route_guide' );
};
$probe  = new class() extends WP_Widget {
	public function __construct() {
		parent::__construct( 'route-control', 'Route control' );
	}

	public function update( $fields, $old ) {
		if ( ! empty( $fields['exception'] ) ) {
			throw new DomainException( 'Simulated field error.' );
		}
		$keep = apply_filters( 'black_studio_tinymce_widget_additional_fields', array() );
		return array_intersect_key( $fields, array_flip( $keep ) );
	}
};
add_filter( $key, $legacy );
try {
	$sample = array(
		'panels_info' => array( 'class' => 'Pretend_Class' ),
		'route_guide' => '0',
		'text'        => 'A public path',
	);
	$saved  = WidgetControls::blackStudioUpdate( $probe, $sample, array() );
	$expect( $saved === array( 'route_guide' => '0' ), 'Preserve provider fields but keep layout metadata separate' );
	$expect( apply_filters( $key, array() ) === $legacy(), 'Restore normal provider settings after updating a widget' );
	try {
		WidgetControls::blackStudioUpdate( $probe, array( 'exception' => true ), array() );
		throw new RuntimeException( 'The widget exception was swallowed' );
	} catch ( DomainException $error ) {
		$expect( apply_filters( $key, array() ) === $legacy(), 'Remove the scoped filter after a rejected write' );
	}
	if ( $active ) {
		$saved = Widgets::update( $name, $sample, array(), false );
		$expect( ! isset( $saved['panels_info'] ) && $saved['route_guide'] === '0' && $saved['text'] === $sample['text'], 'Black Studio updates the text and its extra fields' );
	}
} finally {
	remove_filter( $key, $legacy );
}

/** A validated editor response is also validated on the eventual page
 * save, duplication, and conversion. No setting should flip on each pass. */
$checkForm = static function ( $class, $raw ) use ( $expect ) {
	$instance = Widgets::update( $class, $raw, array(), false );
	// Page saves keep the field order chosen by the author. Compare all
	// keys and value types strictly while retaining the order of every list.
	ksort( $instance );
	$prepare = static function ( $values, $origin ) use ( $class, $expect ) {
		$values['panels_info'] = array(
			'class' => $class,
			'grid'  => 0,
			'cell'  => 0,
		) + $origin;
		$doc                   = Widgets::prepare(
			array(
				'grids'      => array( array( 'cells' => 1 ) ),
				'grid_cells' => array(
					array(
						'grid'   => 0,
						'weight' => 1,
					),
				),
				'widgets'    => array( $values ),
			)
		);
		$prepared              = Widgets::values( $doc['widgets'][0] );
		$public                = SiteOrigin\Panels\Admin::single()->process_raw_widgets( array( $values ) );
		$legacy                = Widgets::values( $public[0] );
		ksort( $legacy );
		ksort( $prepared );
		$expect( $prepared === $legacy, "$class was normalized differently by the compatibility API" );
		return $prepared;
	};
	$expect( $prepare( $raw, array( 'raw' => true ) ) === $instance, "$class accepts original form controls" );
	$saved = $prepare( $instance, array( 'raw' => false ) );
	$expect( $saved === $instance, "$class values changed between Apply and Save" );
	$expect( $prepare( $saved, array() ) === $instance, "$class values changed on duplication" );
	return $saved;
};
if ( Widgets::registered( 'Jetpack_Twitter_Timeline_Widget' ) ) {
	$timeline = $checkForm(
		'Jetpack_Twitter_Timeline_Widget',
		array(
			'title'         => 'Trail reports',
			'widget-id'     => 'siteorigin',
			'width'         => 360,
			'height'        => 480,
			'tweet-display' => 'dynamic',
			'border-color'  => '#abcdef',
			'theme'         => 'light',
			'chrome'        => array( 'noheader', 'noscrollbar', 'transparent' ),
		)
	);
	$expect( $timeline['chrome'] === array( 'nofooter', 'noborders', 'transparent' ), 'Timeline checkboxes represent visible sections' );
}
if ( Widgets::registered( 'WPCOM_Widget_Facebook_LikeBox' ) ) {
	$box = $checkForm(
		'WPCOM_Widget_Facebook_LikeBox',
		array(
			'title'      => 'Route photos',
			'href'       => 'https://www.facebook.com/siteorigin',
			'show_faces' => 'on',
		)
	);
	$expect( ! $box['link_title'] && $box['like_args']['show_faces'], 'Only the selected Facebook options remain checked' );
}
$translate = Widgets::registered( 'Jetpack_Google_Translate_Widget' );
if ( $translate && isset( $translate->default_title ) ) {
	$auto = $checkForm( get_class( $translate ), array( 'title' => $translate->default_title ) );
	$none = $checkForm( get_class( $translate ), array( 'title' => '' ) );
	$expect( $auto['title'] === false && $none['title'] === '', 'The translatable default title is distinct from an empty one' );
}
if ( Widgets::registered( 'EM_Widget_Calendar' ) ) {
	$calendar = array(
		'title'                => 'Guided walks',
		'category'             => '',
		'scope'                => 'future',
		'calendar_size'        => 'medium',
		'calendar_event_style' => 'pill',
		'limit'                => '3',
		'event_archetype'      => EM_POST_TYPE_EVENT,
	);
	$off      = $checkForm( 'EM_Widget_Calendar', $calendar );
	$on       = $checkForm( 'EM_Widget_Calendar', $calendar + array( 'long_events' => '1' ) );
	$expect( empty( $off['long_events'] ) && ! empty( $on['long_events'] ), 'Events Manager retains both long-event checkbox states' );
	$embedded = $on + array(
		'panels_info' => array(
			'class' => 'EM_Widget_Calendar',
			'style' => array( 'background' => '#abcdef' ),
		),
	);
	$expect( apply_filters( 'em_widget_calendar_get_args', $embedded ) === $on, 'Calendar navigation should not flatten the nested widget metadata' );
	$embedded['panels_info']['class'] = 'Other_Widget';
	$expect( apply_filters( 'em_widget_calendar_get_args', $embedded ) === $embedded, 'Leave unrelated calendar arguments alone' );
}
// Existing extensions customize the authenticated AJAX response for the
// original editor. Intercept only the terminal wp_die inside this request.
$previousPost = $_POST;
$request      = $_REQUEST;
$complete     = new RuntimeException( 'Finished the widget request.' );
$finish       = static function () use ( $complete ) {
	return static function () use ( $complete ) {
		throw $complete;
	};
};
$seen         = array();
$custom       = static function ( $form, $class, $instance ) use ( &$seen ) {
	$seen[] = array( $class, $instance );
	return $form . '<p data-extension="walk">Trail index</p>';
};
$ask          = static function ( $fields ) use ( $complete ) {
	$_REQUEST = wp_slash( $fields );
	$_POST    = $_REQUEST;
	ob_start();
	try {
		Admin::single()->action_widget_form();
	} catch ( RuntimeException $stop ) {
		if ( $stop !== $complete ) {
			throw $stop;
		}
		return ob_get_contents();
	} finally {
		ob_end_clean();
	}
	throw new RuntimeException( 'Expected an AJAX response.' );
};
add_filter( 'wp_doing_ajax', '__return_true', 100 );
add_filter( 'wp_die_ajax_handler', $finish, 100 );
add_filter( 'siteorigin_panels_ajax_widget_form', $custom, 10, 3 );
try {
	$fields = array(
		'postId'       => '0',
		'widget'       => 'WP_Widget_Archives',
		'instance'     => wp_json_encode( array( 'title' => "Walker's notes" ) ),
		'_panelsnonce' => wp_create_nonce( 'panels_action' ),
	);
	$ask( array( '_panelsnonce' => '' ) + $fields );
	$expect( ! $seen, 'Do not call the form filter before checking the nonce.' );
	$ask( array( 'postId' => '-99' ) + $fields );
	$expect( ! $seen, 'Do not call the form filter with an invalid edit context.' );
	$output = $ask( $fields );
	$expect( $seen === array( array( 'WP_Widget_Archives', array( 'title' => "Walker's notes" ) ) ), 'Pass the registered widget class and unslashed fields exactly once.' );
	$expect( strpos( $output, 'widget-archives' ) !== false && strpos( $output, 'data-extension="walk"' ) !== false, 'Include the custom markup next to the original controls.' );
} finally {
	remove_filter( 'siteorigin_panels_ajax_widget_form', $custom, 10 );
	remove_filter( 'wp_die_ajax_handler', $finish, 100 );
	remove_filter( 'wp_doing_ajax', '__return_true', 100 );
	$_POST    = $previousPost;
	$_REQUEST = $request;
}
WP_CLI::success( sprintf( '%d widget form controls verified.', $checks ) );
