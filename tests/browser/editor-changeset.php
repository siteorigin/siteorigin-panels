<?php
/** Local CLI fixture for the Customizer. Only operate on this run's short-lived author and sidebar. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}
$action = $args[0] ?? '';
$uuid   = $args[1] ?? '';
if ( ! wp_is_uuid( $uuid, 4 ) || wp_get_environment_type() !== 'local' || is_multisite() ||
	! in_array( wp_parse_url( site_url(), PHP_URL_HOST ), array( '127.0.0.1', 'localhost', '[::1]' ), true ) ||
	! current_user_can( 'manage_options' ) || ! current_user_can( 'create_users' ) || ! current_user_can( 'delete_users' ) ) {
	WP_CLI::error( 'Use a local single-site administrator and a fresh changeset UUID.' );
}

$login = 'sop-customizer-' . $uuid;
$user  = get_user_by( 'login', $login );
if ( 'create' === $action ) {
	if ( $user || get_option( 'so_panels_test_sidebar' ) !== 'blocks' || ! current_user_can( 'unfiltered_html' ) ) {
		WP_CLI::error( 'A new account, a block sidebar fixture and an unrestricted reviewer are required.' );
	}
	$password = wp_generate_password( 36, false );
	$user_id  = wp_insert_user(
		array(
			'user_login' => $login,
			'user_pass'  => $password,
			'role'       => 'subscriber',
			'meta_input' => array( 'sop_changeset_fixture' => $uuid ),
		)
	);
	if ( is_wp_error( $user_id ) ) {
		WP_CLI::error( 'Could not create the local author.' );
	}
	$user = new WP_User( $user_id );
	$user->add_cap( 'edit_theme_options' );
	WP_CLI::line(
		wp_json_encode(
			array(
				'user'      => $login,
				'password'  => $password,
				'customize' => user_can( $user, 'customize' ),
				'html'      => user_can( $user, 'unfiltered_html' ),
			)
		)
	);
	return;
}

if ( ! $user || $uuid !== get_user_meta( $user->ID, 'sop_changeset_fixture', true ) || array( 'subscriber' ) !== $user->roles ) {
	WP_CLI::error( 'The temporary author no longer matches this run.' );
}
$posts = get_posts(
	array(
		'post_type'      => 'customize_changeset',
		'post_status'    => array_keys( get_post_stati() ),
		'author'         => $user->ID,
		'posts_per_page' => -1,
	)
);
if ( 'cleanup' === $action ) {
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $posts as $changeset ) {
		if ( ! wp_delete_post( $changeset->ID, true ) ) {
			WP_CLI::error( 'Could not remove the temporary changeset.' );
		}
	}
	if ( ! wp_delete_user( $user->ID ) || get_user_by( 'login', $login ) ) {
		WP_CLI::error( 'Could not remove the temporary author.' );
	}
	WP_CLI::line( 'true' );
	return;
}

$sidebar = wp_get_sidebars_widgets()['so-panels-test-sidebar'] ?? array();
if ( count( $sidebar ) !== 1 || ! preg_match( '/^block-([0-9]+)$/', $sidebar[0], $match ) ||
	count( $posts ) !== 1 || $posts[0]->post_name !== $uuid ) {
	WP_CLI::error( 'Expected a single test block and its author’s changeset.' );
}
$slot      = (int) $match[1];
$key       = 'widget_block[' . $slot . ']';
$changeset = $posts[0];
$data      = json_decode( $changeset->post_content, true );
if ( ! is_array( $data ) || array_keys( $data ) !== array( $key ) || (int) $data[ $key ]['user_id'] !== $user->ID ) {
	WP_CLI::error( 'The changeset must only contain the temporary author’s widget.' );
}
$content = $data[ $key ]['value']['raw_instance']['content'] ?? '';
if ( 'publish' === $action && 'future' === $changeset->post_status && wp_next_scheduled( 'publish_future_post', array( $changeset->ID ) ) ) {
	// Trigger the normal status transition now, without a signed-in reviewer
	// or a wait for wall-clock time. Core restores the setting's author.
	wp_set_current_user( 0 );
	wp_publish_post( $changeset->ID );
	$content = get_option( 'widget_block' )[ $slot ]['content'] ?? '';
} elseif ( 'inspect' !== $action ) {
	WP_CLI::error( 'No scheduled test changeset is available.' );
}
$instance = parse_blocks( $content )[0]['attrs']['panelsData']['widgets'][0] ?? array();
WP_CLI::line(
	wp_json_encode(
		array(
			'status'  => get_post_status( $changeset->ID ),
			'title'   => $instance['title'] ?? '',
			'content' => $instance['content'] ?? '',
		)
	)
);
