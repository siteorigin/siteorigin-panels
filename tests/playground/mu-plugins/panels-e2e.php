<?php
/**
 * Plugin Name: Page Builder e2e helpers
 * Description: Test-only must-use plugin for the Playwright e2e tests. Never shipped (the release build excludes tests/).
 *
 * - A probe widget that stores its text unfiltered and counts its renders, so
 *   any change to stored markup comes from Page Builder or WordPress.
 * - A listener on siteorigin_panels_layout_update_pre_write that records each
 *   call and passes, returns a WP_Error, or returns false.
 * - A listener on siteorigin_panels_layout_block_markup_removed that records
 *   each report and, when asked, throws after recording.
 * - REST routes to control the listener and read raw storage.
 */

/**
 * Probe widget.
 */
class Panels_E2E_Probe_Widget extends WP_Widget {
	public function __construct() {
		parent::__construct( 'panels_e2e_probe', 'Panels E2E Probe' );
	}

	public function widget( $args, $instance ) {
		update_option( 'panels_e2e_probe_renders', (int) get_option( 'panels_e2e_probe_renders', 0 ) + 1, false );

		echo '<div class="panels-e2e-probe">' . wp_kses_post( isset( $instance['text'] ) ? $instance['text'] : '' ) . '</div>';
	}

	public function update( $new_instance, $old_instance ) {
		return array( 'text' => isset( $new_instance['text'] ) ? (string) $new_instance['text'] : '' );
	}

	public function form( $instance ) {
		return 'noform';
	}
}

add_action(
	'widgets_init',
	function () {
		register_widget( 'Panels_E2E_Probe_Widget' );
	}
);

/*
 * Deny unfiltered_html to one user, the way WordPress core does on multisite
 * for a user who is not a super admin (map_meta_cap()). Set through the state
 * route's deny_unfiltered_html parameter; 0 turns it off.
 */
add_filter(
	'map_meta_cap',
	function ( $caps, $cap, $user_id ) {
		if ( $cap === 'unfiltered_html' && (int) $user_id === (int) get_option( 'panels_e2e_deny_unfiltered_html', 0 ) ) {
			$caps[] = 'do_not_allow';
		}

		return $caps;
	},
	10,
	3
);

add_filter(
	'siteorigin_panels_layout_update_pre_write',
	function ( $result, $panels_data, $post_id, $storage, $block_index ) {
		$log   = get_option( 'panels_e2e_pre_write_log', array() );
		$log   = is_array( $log ) ? $log : array();
		$log[] = array(
			'post_id'     => $post_id,
			'storage'     => $storage,
			'block_index' => $block_index,
			'panels_data' => $panels_data,
		);
		update_option( 'panels_e2e_pre_write_log', $log, false );

		$mode = get_option( 'panels_e2e_pre_write_mode', 'pass' );

		if ( $mode === 'wp_error' ) {
			return new WP_Error( 'panels_e2e_blocked', 'Blocked by the e2e listener.', array( 'status' => 409 ) );
		}

		if ( $mode === 'false' ) {
			return false;
		}

		return $result;
	},
	10,
	5
);

add_action(
	'siteorigin_panels_layout_block_markup_removed',
	function ( $report ) {
		$log   = get_option( 'panels_e2e_markup_removed_log', array() );
		$log   = is_array( $log ) ? $log : array();
		$log[] = $report;
		update_option( 'panels_e2e_markup_removed_log', $log, false );

		if ( get_option( 'panels_e2e_markup_removed_throws', 0 ) ) {
			throw new RuntimeException( 'Thrown by the e2e markup-removed listener.' );
		}
	}
);

add_action(
	'rest_api_init',
	function () {
		$permission = function () {
			return current_user_can( 'manage_options' );
		};

		register_rest_route(
			'panels-e2e/v1',
			'/state',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => $permission,
					'callback'            => function () {
						return array(
							'mode'          => get_option( 'panels_e2e_pre_write_mode', 'pass' ),
							'log'           => array_values( (array) get_option( 'panels_e2e_pre_write_log', array() ) ),
							'probe_renders' => (int) get_option( 'panels_e2e_probe_renders', 0 ),
							'markup_removed' => array_values( (array) get_option( 'panels_e2e_markup_removed_log', array() ) ),
						);
					},
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => $permission,
					'callback'            => function ( WP_REST_Request $request ) {
						$mode = (string) $request->get_param( 'mode' );
						if ( ! in_array( $mode, array( 'pass', 'wp_error', 'false' ), true ) ) {
							return new WP_Error( 'panels_e2e_bad_mode', 'Unknown mode.', array( 'status' => 400 ) );
						}

						update_option( 'panels_e2e_pre_write_mode', $mode, false );
						update_option( 'panels_e2e_pre_write_log', array(), false );
						update_option( 'panels_e2e_probe_renders', 0, false );
						update_option( 'panels_e2e_markup_removed_log', array(), false );
						update_option( 'panels_e2e_markup_removed_throws', $request->get_param( 'markup_removed_throws' ) ? 1 : 0, false );

						if ( $request->has_param( 'deny_unfiltered_html' ) ) {
							update_option( 'panels_e2e_deny_unfiltered_html', (int) $request->get_param( 'deny_unfiltered_html' ), false );
						}

						return array( 'mode' => $mode );
					},
				),
			)
		);

		// Save a post with no current user, the way a webhook or a cron job
		// does: core's kses runs on content_save_pre and there is no REST
		// validation. The admin who called the route is restored afterwards.
		register_rest_route(
			'panels-e2e/v1',
			'/insert-as-nobody',
			array(
				'methods'             => 'POST',
				'permission_callback' => $permission,
				'callback'            => function ( WP_REST_Request $request ) {
					$caller = get_current_user_id();
					wp_set_current_user( 0 );
					kses_init();

					$postarr = array(
						'post_type'    => 'post',
						'post_status'  => 'draft',
						'post_title'   => 'Panels e2e no-user save',
						'post_content' => (string) $request->get_param( 'content' ),
					);
					$id = (int) $request->get_param( 'id' );

					try {
						if ( $id ) {
							$postarr['ID'] = $id;
							$result = wp_update_post( wp_slash( $postarr ), true );
						} else {
							$result = wp_insert_post( wp_slash( $postarr ), true );
						}
					} finally {
						wp_set_current_user( $caller );
						kses_init();
					}

					return is_wp_error( $result ) ? $result : array( 'id' => (int) $result );
				},
			)
		);

		register_rest_route(
			'panels-e2e/v1',
			'/raw/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'permission_callback' => $permission,
				'callback'            => function ( WP_REST_Request $request ) {
					global $wpdb;

					$id = (int) $request['id'];

					// Read the database directly: no metadata or post filters, no object cache.
					$rows    = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC", $id, 'panels_data' ) );
					$content = $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $id ) );

					$blocks = array();
					foreach ( parse_blocks( (string) $content ) as $block ) {
						if ( $block['blockName'] === 'siteorigin-panels/layout-block' ) {
							$blocks[] = isset( $block['attrs']['panelsData'] ) ? $block['attrs']['panelsData'] : null;
						}
					}

					return array(
						'meta_rows'    => count( $rows ),
						'meta_exists'  => count( $rows ) > 0,
						// Test-only: a value this site just stored.
						'meta'         => $rows ? maybe_unserialize( $rows[0] ) : null,
						// The stored bytes, for checks that a save left the row untouched.
						'meta_bytes'   => $rows ? $rows[0] : null,
						'post_content' => $content,
						'blocks'       => $blocks,
					);
				},
			)
		);

		// Log a user out everywhere, so a session the tests hold stops authenticating.
		register_rest_route(
			'panels-e2e/v1',
			'/sessions/(?P<id>\d+)',
			array(
				'methods'             => 'DELETE',
				'permission_callback' => $permission,
				'callback'            => function ( WP_REST_Request $request ) {
					WP_Session_Tokens::get_instance( (int) $request['id'] )->destroy_all();

					return array( 'destroyed' => true );
				},
			)
		);

		// Set a cookie on the caller, and report whether a cookie reached the server.
		register_rest_route(
			'panels-e2e/v1',
			'/cookie',
			array(
				array(
					'methods'             => 'POST',
					'permission_callback' => 'is_user_logged_in',
					'callback'            => function ( WP_REST_Request $request ) {
						$response = new WP_REST_Response( array( 'set' => true ) );
						$response->header( 'Set-Cookie', sanitize_key( $request['name'] ) . '=1; Path=/' );

						return $response;
					},
				),
				array(
					'methods'             => 'GET',
					'permission_callback' => 'is_user_logged_in',
					'callback'            => function ( WP_REST_Request $request ) {
						return array( 'present' => isset( $_COOKIE[ sanitize_key( $request['name'] ) ] ) );
					},
				),
			)
		);
	}
);

/*
 * Name the cookie check that refused a REST request, in an X-Panels-E2E-Auth
 * header on every 403 response: the auth_cookie_* action that fired for the
 * logged-in cookie, whether the wp_rest nonce verifies (1 or 2) or fails, and,
 * for a bad session token, whether that user's stored session tokens hold the
 * cookie's token when the response is built. The last is read later in the
 * request than the cookie check, so it is a clue, not proof of the cause.
 */
$GLOBALS['panels_e2e_auth'] = array( 'check' => 'none' );
foreach ( array( 'valid', 'bad_session_token', 'bad_hash', 'expired', 'bad_username', 'malformed' ) as $panels_e2e_check ) {
	add_action(
		'auth_cookie_' . $panels_e2e_check,
		function ( $elements = null, $second = null ) use ( $panels_e2e_check ) {
			// auth_cookie_malformed passes the cookie and its scheme; the others pass the cookie's parts.
			$scheme = is_array( $elements ) ? ( isset( $elements['scheme'] ) ? $elements['scheme'] : '' ) : $second;
			if ( $scheme && $scheme !== 'logged_in' ) {
				return;
			}
			if ( $panels_e2e_check === 'malformed' && empty( $elements ) ) {
				// An empty cookie reports as malformed: no logged-in cookie was sent.
				$GLOBALS['panels_e2e_auth'] = array( 'check' => 'none' );
				return;
			}
			$GLOBALS['panels_e2e_auth'] = array(
				'check'    => $panels_e2e_check,
				'username' => is_array( $elements ) && isset( $elements['username'] ) ? $elements['username'] : '',
				'token'    => is_array( $elements ) && isset( $elements['token'] ) ? $elements['token'] : '',
			);
		},
		10,
		2
	);
}
unset( $panels_e2e_check );

add_filter(
	'rest_post_dispatch',
	function ( $response ) {
		global $wpdb;

		if ( ! $response instanceof WP_REST_Response || $response->get_status() !== 403 ) {
			return $response;
		}

		$auth   = $GLOBALS['panels_e2e_auth'];
		$nonce  = isset( $_SERVER['HTTP_X_WP_NONCE'] ) ? wp_verify_nonce( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WP_NONCE'] ) ), 'wp_rest' ) : 'none';
		$header = $auth['check'] . ' nonce=' . ( $nonce === false ? 'fail' : $nonce );

		$user = $auth['check'] === 'bad_session_token' ? get_user_by( 'login', $auth['username'] ) : false;
		if ( $user ) {
			// Read the database directly: no object cache.
			$stored = maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s", $user->ID, 'session_tokens' ) ) );
			$header .= ' token=' . ( is_array( $stored ) && isset( $stored[ hash( 'sha256', $auth['token'] ) ] ) ? 'present' : 'absent' );
		}

		$response->header( 'X-Panels-E2E-Auth', $header );

		return $response;
	}
);
