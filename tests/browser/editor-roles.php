<?php
/** A disposable post type and narrowly scoped accounts on the local browser fixture. */
if ( ! defined( 'ABSPATH' ) || wp_get_environment_type() !== 'local' || is_multisite() ||
	! in_array( wp_parse_url( site_url(), PHP_URL_HOST ), array( 'localhost', '127.0.0.1', '[::1]' ), true ) ) {
	return;
}

add_action(
	'init',
	static function () {
		register_post_type(
			'sop_ferry_note',
			array(
				'label'            => 'Ferry notes',
				'public'           => false,
				'show_ui'          => true,
				'show_in_rest'     => true,
				'supports'         => array( 'title', 'editor', 'author', 'revisions' ),
				'capability_type'  => array( 'sop_note', 'sop_notes' ),
				'map_meta_cap'     => true,
				'delete_with_user' => true,
			)
		);
	}
);
add_filter(
	'siteorigin_panels_settings',
	static function ( $settings ) {
		$settings['post-types'][] = 'sop_ferry_note';
		return $settings;
	}
);

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

WP_CLI::add_command(
	'so-panels-test-role',
	static function ( $args ) {
		$action = $args[0] ?? '';
		$scope  = $args[1] ?? '';
		$uuid   = $args[2] ?? '';
		if ( ! wp_is_uuid( $uuid, 4 ) || ! in_array( $scope, array( 'author', 'contributor', 'custom' ), true ) ||
			! current_user_can( 'manage_options' ) || ! current_user_can( 'create_users' ) || ! current_user_can( 'delete_users' ) ) {
			WP_CLI::error( 'A local administrator, supported role and unique run ID are required.' );
		}
		$login = 'sop-author-' . $uuid;
		$role  = 'custom' === $scope ? 'subscriber' : $scope;
		$user  = get_user_by( 'login', $login );
		if ( 'create' === $action && ! $user ) {
			$password = wp_generate_password( 36, false );
			$id       = wp_insert_user(
				array(
					'user_login' => $login,
					'user_pass'  => $password,
					'role'       => $role,
					'meta_input' => array( 'sop_role_fixture' => $uuid ),
				)
			);
			if ( is_wp_error( $id ) ) {
				WP_CLI::error( 'Could not create a test author.' );
			}
			$user = new WP_User( $id );
			if ( 'custom' === $scope ) {
				$user->add_cap( 'edit_sop_notes' );
				$user->add_cap( 'delete_sop_notes' );
			}
			WP_CLI::line(
				wp_json_encode(
					array(
						'user'     => $login,
						'password' => $password,
						'id'       => $id,
						'posts'    => user_can( $user, 'edit_posts' ),
						'notes'    => user_can( $user, 'edit_sop_notes' ),
						'upload'   => user_can( $user, 'upload_files' ),
					)
				)
			);
			return;
		}
		if ( 'cleanup' !== $action || ! $user || $uuid !== get_user_meta( $user->ID, 'sop_role_fixture', true ) ||
			array( $role ) !== $user->roles || ! current_user_can( 'delete_user', $user->ID ) ) {
			WP_CLI::error( 'The test account does not match this local run.' );
		}
		require_once ABSPATH . 'wp-admin/includes/user.php';
		if ( ! wp_delete_user( $user->ID ) || get_user_by( 'login', $login ) ) {
			WP_CLI::error( 'Could not remove this run’s temporary author.' );
		}
		WP_CLI::line( 'removed' );
	}
);
