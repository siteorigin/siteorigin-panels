<?php
/** Run with wp eval-file tests/home.php --user=<administrator> on a disposable test site. */
use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\Home;
use SiteOrigin\Panels\Settings;
use SiteOrigin\Panels\Layout;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a disposable test site and an administrator account.' );
}
$checks  = 0;
$expect  = static function ( $ok, $name ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $name );
	}
	++$checks;
};
$options = array();
foreach ( array( Home::PAGE, Home::HISTORY, 'page_on_front', 'show_on_front', Settings::OPTION ) as $name ) {
	$options[ $name ] = get_option( $name, null );
}
$input     = $_POST;
$owner     = get_current_user_id();
$created   = array();
$admin     = Admin::single();
$announced = array();
$observe   = static function ( $page ) use ( &$announced ) {
	$announced[] = array( (int) $page, (int) get_option( Home::PAGE ), (int) get_option( 'page_on_front' ), get_post_status( $page ) );
};
add_action( 'siteorigin_panels_create_home_page', $observe );
try {
	Settings::single()->set( 'home-page', true );
	Settings::single()->set( 'copy-content', true );
	delete_option( Home::PAGE );
	delete_option( Home::HISTORY );
	$front     = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'Previous home',
			'post_content' => 'Original front page',
		)
	);
	$created[] = $front;
	update_option( 'page_on_front', $front );
	update_option( 'show_on_front', 'page' );
	$expect( ! Home::single()->target(), 'An existing non-builder home page is not adopted' );
	$_POST = array(
		'_sopanels_home_nonce'           => wp_create_nonce( 'save' ),
		'panels_data'                    => '{}',
		'siteorigin_panels_home_enabled' => '1',
	);
	$admin->save_home_page();
	$expect( ! $admin->home_page_saved() && ! get_option( Home::PAGE ) && (int) get_option( 'page_on_front' ) === $front, 'Invalid home layout leaves all settings alone' );
	$doc                  = array(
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
					'class' => 'WP_Widget_Text',
					'grid'  => 0,
					'cell'  => 0,
				),
				'title'       => 'Welcome',
				'text'        => 'Coastal walks',
			),
		),
	);
	$_POST['panels_data'] = wp_slash( wp_json_encode( $doc ) );
	$admin->save_home_page();
	$id = (int) get_option( Home::PAGE );
	if ( $id && $id !== $front ) {
		$created[] = $id;
	}
	$expect( $admin->home_page_saved() && $id && $id !== $front, 'New home page id' );
	$expect( $announced === array( array( $id, $id, $id, 'publish' ) ), 'Create action runs once after the page and options have been saved.' );
	$expect( (int) get_option( 'page_on_front' ) === $id && get_post_status( $id ) === 'publish', 'New home page active' );
	$expect( strpos( get_post_field( 'post_content', $id ), 'Coastal walks' ) !== false, 'Portable copy saved' );
	$expect( get_post_field( 'post_content', $front ) === 'Original front page' && get_post_status( $front ) === 'publish', 'Previous front page untouched' );
	$expect( has_action( 'after_switch_theme', array( $admin, 'update_home_on_theme_change' ) ) === 10, 'Extensions must be able to remove the home template callback.' );
	$homeData = get_post_meta( $id, 'panels_data', true );
	$encoded  = wp_json_encode( wp_json_encode( $homeData ) );
	update_post_meta( $id, 'panels_data', wp_slash( $encoded ) );
	$expect( SiteOrigin_Panels::single()->get_home_page_data() === $homeData, 'Themes must receive the decoded home layout.' );
	$_POST['panels_data'] = 'null';
	$admin->save_home_page();
	$expect( ! $admin->home_page_saved(), 'A later invalid submission resets the saved flag' );
	unset( $_POST['siteorigin_panels_home_enabled'], $_POST['panels_data'] );
	$_POST['so_home_id'] = '0';
	$admin->save_home_page();
	$expect( ! $admin->home_page_saved() && get_post_status( $id ) === 'publish', 'Stale home screen fails safely' );
	$_POST['so_home_id'] = (string) $id;
	wp_set_current_user( 0 );
	$_POST['_sopanels_home_nonce'] = wp_create_nonce( 'save' );
	$admin->save_home_page();
	$expect( ! $admin->home_page_saved() && get_post_status( $id ) === 'publish', 'Editing privileges required' );
	wp_set_current_user( $owner );
	$_POST['_sopanels_home_nonce'] = wp_create_nonce( 'save' );
	update_post_meta( $id, '_wp_page_template', 'previous-home-page.php' );
	$admin->save_home_page();
	$expect( $admin->home_page_saved() && get_post_status( $id ) === 'draft', 'Disabled builder page returned to draft' );
	$expect( get_post_meta( $id, '_wp_page_template', true ) === 'previous-home-page.php', 'A status-only change must keep a prior theme template.' );
	$expect( get_post_meta( $id, 'panels_data', true ) === $encoded, 'Switching home page status rewrote its JSON layout.' );
	$expect( (int) get_option( 'page_on_front' ) === $front && get_option( 'show_on_front' ) === 'page', 'Previous front page restored' );
	$expect( Home::single()->target() === $id, 'Disabled layout remains available' );
	$_POST['panels_data'] = wp_slash( wp_json_encode( Layout::emptyLayout() ) );
	$admin->save_home_page();
	$expect( $admin->home_page_saved() && get_post_meta( $id, 'panels_data', true ) === Layout::emptyLayout(), 'Explicit empty home layout' );
	$expect( get_post_meta( $id, '_wp_page_template', true ) === 'previous-home-page.php', 'Editing the home layout must not reset its template.' );
	$expect( count( $announced ) === 1, 'Update and validation retries must not trigger another create action.' );
} finally {
	remove_action( 'siteorigin_panels_create_home_page', $observe );
	$_POST = $input;
	wp_set_current_user( $owner );
	foreach ( $options as $name => $old ) {
		$old === null ? delete_option( $name ) : update_option( $name, $old );
	}
	foreach ( $created as $id ) {
		wp_delete_post( $id, true );
	}
	delete_transient( 'so_panels_message_' . $owner );
}
WP_CLI::success( "$checks home page checks passed." );
