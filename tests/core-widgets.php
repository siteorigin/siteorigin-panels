<?php
/** Exercise imports that did not originate in a complete WordPress widget form. */
use SiteOrigin\Panels\Html;
use SiteOrigin\Panels\Plugin;
use SiteOrigin\Panels\Widgets;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Run on an isolated local site as administrator.' );
}
$checks   = 0;
$expect   = static function ( $condition, $details ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( $details );
	}
	++$checks;
};
$warnings = array();
set_error_handler(
	static function ( $code, $message, $file, $line ) use ( &$warnings ) {
		if ( $code & ( E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE ) ) {
			$warnings[] = basename( $file ) . " $line $message";
		}
		return false;
	}
);
$names = array(
	'WP_Widget_Calendar',
	'WP_Widget_Archives',
	'WP_Widget_Meta',
	'WP_Widget_Recent_Comments',
	'WP_Widget_Categories',
	'WP_Widget_Text',
	'WP_Widget_Custom_HTML',
	'WP_Widget_Search',
	'WP_Widget_Pages',
	'WP_Widget_Recent_Posts',
	'WP_Widget_Tag_Cloud',
	'WP_Nav_Menu_Widget',
	'WP_Widget_Media_Image',
	'WP_Widget_Media_Video',
	'WP_Widget_Media_Audio',
	'WP_Widget_Media_Gallery',
	'WP_Widget_Block',
);
try {
	foreach ( $names as $class ) {
		$widget = Widgets::registered( $class );
		if ( ! $widget && $class === 'WP_Widget_Block' ) {
			continue;
		}
		$expect( $widget && is_array( Widgets::update( $class, array(), array(), true ) ), "$class could not normalize a sparse widget." );
	}
	$expect( ! $warnings, implode( ', ', $warnings ) );
	$result = Widgets::update( 'WP_Widget_Custom_HTML', array( 'content' => '<strong>Cliff path</strong>' ), array(), true );
	$expect( $result['content'] === '<strong>Cliff path</strong>' && $result['title'] === '', 'Classic HTML without a title was not preserved.' );
	try {
		Widgets::update( 'WP_Widget_Text', array( 'text' => array() ), array(), true );
		throw new RuntimeException( 'Structured text field accepted.' );
	} catch ( InvalidArgumentException $expected ) {
		++$checks;
	}
} finally {
	restore_error_handler();
}

// Some saved Text widgets have a visual editor but no automatic paragraphs.
// Core displays the setting on the page but normally forces it on at update.
$plain  = array(
	'title'  => 'Route',
	'text'   => "Bridge\n\nHill",
	'visual' => true,
	'filter' => false,
);
$rename = array( 'title' => '<em>Waypoints</em>' ) + $plain;
$result = Widgets::update( 'WP_Widget_Text', $rename, $plain, true );
$expect( $result['filter'] === false && $result['visual'] === true && $result['title'] === 'Waypoints', 'A title edit changed the historical paragraph mode or missed title sanitization.' );
$render = static function ( $settings ) {
	return Html::capture(
		static function () use ( $settings ) {
			Widgets::registered( 'WP_Widget_Text' )->widget(
				array(
					'before_widget' => '',
					'after_widget'  => '',
					'before_title'  => '',
					'after_title'   => '',
				),
				$settings
			);
		}
	);
};
$expect( strpos( $render( $plain ), '<p>' ) === false && strpos( $render( $result ), '<p>' ) === false, 'A title edit added paragraphs to existing text.' );
$flags  = array(
	'visual' => '1',
	'filter' => '0',
) + $plain;
$result = Widgets::update( 'WP_Widget_Text', array( 'text' => 'Cove' ) + $flags, $flags, true );
$expect( $result['filter'] === '0' && $result['visual'] === '1', 'A text edit cast historical flag strings.' );
foreach ( array( array(), array( 'visual' => false ) + $plain, array( 'filter' => true ) + $plain ) as $prior ) {
	$result = Widgets::update( 'WP_Widget_Text', $rename, $prior, true );
	$expect( $result['filter'] === true, 'A new or changed pair bypassed the WordPress visual editor setting.' );
}
class Panels_Test_Inherited_Text extends WP_Widget_Text {}
register_widget( 'Panels_Test_Inherited_Text' );
try {
	$result = Widgets::update( 'Panels_Test_Inherited_Text', $rename, $plain, true );
	$expect( $result['filter'] === true, 'A subclass lost control of its own update.' );
} finally {
	unregister_widget( 'Panels_Test_Inherited_Text' );
}
$override = static function ( $instance ) use ( $expect ) {
	$expect( $instance['filter'] === false, 'Extensions did not see the original paragraph mode.' );
	$instance['filter'] = true;
	return $instance;
};
add_filter( 'widget_update_callback', $override, 1000 );
try {
	$result = Widgets::update( 'WP_Widget_Text', $rename, $plain, true );
	$expect( $result['filter'] === true, 'An extension could not override the paragraph mode.' );
} finally {
	remove_filter( 'widget_update_callback', $override, 1000 );
}

class Panels_Test_Registry_Instance extends WP_Widget {
	public function __construct() {
		parent::__construct( 'panel-test-registry', 'Registry example' );
	}
	public function form( $instance ) {
		echo '<input name="', esc_attr( $this->get_field_name( 'title' ) ), '">';
		$this->updated = true;
		$this->_set( 123 );
	}
	public function widget( $args, $instance ) {
		$this->updated = true;
		$this->_set( 987 );
		throw new RuntimeException( 'Stop rendering' );
	}
	public function update( $input, $prior ) {
		$this->_set( 456 );
		return $input;
	}
}
$object = new Panels_Test_Registry_Instance();
$object->_set( 23 );
$class = get_class( $object );
register_widget( $object );
$before   = get_object_vars( $object );
$events   = array();
$hook     = static function ( $widget, $values ) use ( &$events ) {
	$events[] = array( current_filter(), $widget->id_base, $values['title'] );
};
$override = static function ( $output, $widget, $args, $instance ) use ( $expect, $class ) {
	$expect( ( $instance['panels_info']['class'] ?? '' ) === $class, 'The single widget renderer supplies placement to extensions.' );
	return '<strong>Waterfront</strong>';
};
add_action( 'siteorigin_panels_before_widget_form', $hook, 10, 2 );
add_action( 'siteorigin_panels_after_widget_form', $hook, 10, 2 );
try {
	$form = Widgets::form( $class, array( 'title' => 'Side path' ) );
	$expect( strpos( $form['html'], $form['prefix'] . '[title]' ) !== false && $before === get_object_vars( $object ), 'Widget form did not restore ID and number.' );
	$expect( array_column( $events, 0 ) === array( 'siteorigin_panels_before_widget_form', 'siteorigin_panels_after_widget_form' ) && $events[0][2] === 'Side path', 'Widget form extension hooks are out of sequence.' );
	$expect( Widgets::update( $class, array(), array(), true ) === array() && $before === get_object_vars( $object ), 'Extension fields or identity changed on update.' );
	$show = static function () use ( $class ) {
		Plugin::renderer()->the_widget( array( 'class' => $class ), array(), 0, 0, 1, true, true, 'fixed' );
	};
	try {
		Html::capture( $show );
		throw new RuntimeException( 'The custom widget did not render.' );
	} catch ( RuntimeException $exception ) {
		$expect( $exception->getMessage() === 'Stop rendering' && $before === get_object_vars( $object ), 'A widget exception leaked registry state.' );
	}
	add_filter( 'siteorigin_panels_the_widget_html', $override, 10, 4 );
	$html = Html::capture( $show );
	$expect( strpos( $html, 'id="panel-fixed-0-0-1"' ) !== false && strpos( $html, '<strong>Waterfront</strong></div>' ) !== false, 'Plugin-provided content must stay inside its widget wrapper.' );
	WP_CLI::success( "$checks widget registry and sparse import checks passed." );
} finally {
	remove_action( 'siteorigin_panels_before_widget_form', $hook );
	remove_action( 'siteorigin_panels_after_widget_form', $hook );
	remove_filter( 'siteorigin_panels_the_widget_html', $override );
	unregister_widget( $class );
}
