<?php
/** The widget route can explain an absent provider without accepting edits. */
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Routes;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Run on a disposable WordPress site as an administrator.' );
}

$checks  = 0;
$expect  = static function ( $ok, $message ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
$call    = static function ( $name, $data ) {
	$request = new WP_REST_Request( 'POST', '/' . Routes::API . '/' . $name );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_body( wp_json_encode( $data ) );
	return rest_do_request( $request );
};
$owner   = get_current_user_id();
$slug    = 'SiteOrigin_Absent_Guide_Test';
$values  = array(
	'port'    => 'Praia',
	'version' => 0,
);
$data    = array(
	'widgetClass' => $slug,
	'instance'    => $values,
);
$review  = $data + array( 'allowMissing' => true );
$factory = $GLOBALS['wp_widget_factory'];
$prior   = $factory->widgets;
$seen    = 0;
$filter  = static function ( $html, $name, $settings ) use ( &$seen, $expect, $slug, $values ) {
	++$seen;
	$expect( $name === $slug && $settings === $values, 'The missing form filter lost the class, values or scalar types.' );
	$expect( strpos( $html, $slug ) !== false, 'The default guidance did not identify the unavailable widget.' );
	return $html . '<p><a href="/wp-admin/plugins.php">Guide plugin</a></p><input name="port" value="Changed">';
};
add_filter( 'siteorigin_panels_missing_widget_form', $filter, 10, 3 );
try {
	wp_set_current_user( 0 );
	$expect( in_array( $call( 'form', $review )->get_status(), array( 401, 403 ), true ), 'Anonymous form guidance was available.' );
	wp_set_current_user( $owner );
	$expect( $call( 'form', $data )->get_status() === 400, 'Historic REST clients expect a missing form to be unavailable.' );
	$expect( $call( 'form', array( 'allowMissing' => 'yes' ) + $data )->get_status() === 400, 'Only a boolean can request guidance.' );
	$expect( $call( 'form', array( 'instance' => 'bad' ) + $review )->get_status() === 400, 'The editor accepted malformed settings.' );
	$expect( $call( 'form', array( 'widgetClass' => 'Bad class' ) + $review )->get_status() === 400, 'The editor accepted an invalid widget name.' );
	$expect( $call( 'widget', $review )->get_status() === 400, 'The update endpoint accepted an unavailable widget.' );
	$expect( $seen === 0, 'An invalid or unauthorized request ran the guidance filter.' );
	$reply = $call( 'form', $review );
	$body  = $reply->get_data();
	$expect( $reply->get_status() === 200 && $seen === 1 && $body['missing'] === true && $body['prefix'] === '', 'The editor did not receive a read-only response.' );
	$expect( strpos( $body['html'], 'href="/wp-admin/plugins.php"' ) !== false, 'The provider link was removed.' );
	$expect( strpos( $body['html'], '<input' ) === false, 'The provider could replace settings while unavailable.' );

	$factory->widgets[ $slug ] = new class() extends WP_Widget {
		public function __construct() {
			parent::__construct( 'test-provider', 'Test provider' );
		}

		public function form( $instance ) {
			echo '<input name="', esc_attr( $this->get_field_name( 'port' ) ), '">';
		}

		public function update( $new_instance, $old_instance ) {
			unset( $new_instance['retired'] );
			$new_instance['regions']['en'][0] = 'Coast';
			$new_instance['port']             = 'Maputo';
			return $new_instance;
		}
	};
	$active                    = $call( 'form', $review )->get_data();
	$expect( ! empty( $active['prefix'] ) && ! isset( $active['missing'] ) && $seen === 1, 'A provider that returned still received missing-widget guidance.' );
	$expect( $active['provider'] === 'Test provider' && ! isset( $call( 'form', $data )->get_data()['provider'] ), 'The active provider name should only appear in opt-in form replies.' );
	$expect( Editor::widgets()[ $slug ]['registeredClass'] === false, 'An anonymous registration exposed its source path.' );
	$review['instance']['regions'] = array(
		'fr' => (object) array(),
		'en' => (object) array( 'Harbour' ),
		'ar' => array(),
	);
	$review['instance']['retired'] = (object) array( 'Gone' );
	$updated                       = $call( 'widget', $review )->get_data()['instance'];
	$expect( wp_json_encode( $updated['regions'] ) === '{"fr":{},"en":{"0":"Coast"},"ar":[]}', 'The update lost a map or restored pre-validation values.' );
	$expect( ! isset( $updated['retired'] ) && $updated['port'] === 'Maputo' && $updated['version'] === 0, 'The update restored removed keys or lost normalized scalar data.' );
} finally {
	remove_filter( 'siteorigin_panels_missing_widget_form', $filter );
	$factory->widgets = $prior;
	wp_set_current_user( $owner );
}

WP_CLI::success( $checks . ' unavailable provider checks passed.' );
