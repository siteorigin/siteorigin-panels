<?php
/** Compare original full metabox records to sparse imports and reviewed role changes. */
use SiteOrigin\Panels\DocumentAccess;

return static function ( array $layout, callable $expect ) {
	$class = 'SiteOrigin_Premium_Plugin_Toggle_Visibility_Metabox';
	if ( function_exists( 'siteorigin_premium_document_restricted' ) || ! class_exists( $class, false ) ||
		! is_callable( array( $class, 'single' ) ) || false === has_filter( 'the_content', array( $class::single(), 'content_visibility' ) ) ) {
		return;
	}
	$admin = get_current_user_id();
	$prior = $GLOBALS['post'] ?? null;
	$id    = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_title'   => 'Last sailing',
			'post_content' => 'Old sailing table',
			'post_status'  => 'publish',
		)
	);
	$expect( $id > 0, 'Create a page for the original visibility provider.' );
	$post = get_post( $id );
	update_post_meta( $id, 'panels_data', $layout );
	$full                           = array(
		'redirect' => '',
		'content'  => array(
			'content_type'    => 'text',
			'message_tinymce' => 'Closed for the season',
			'message_builder' => '',
		),
		'advanced' => array(
			'user_roles' => '',
			'scheduling' => array(
				'toggle_date_from' => '',
				'toggle_date_to'   => '',
			),
		),
	);
	$hide                           = array( 'action' => 'disabled' );
	$show                           = array( 'action' => 'show' );
	$selected                       = array( 'siteorigin_role_policy' => 'selected' );
	$role                           = $full;
	$role['advanced']['user_roles'] = array( 'administrator' );
	$early                          = array(
		'advanced' => array(
			'scheduling' => array(
				'toggle_date_from' => '2001-02-01',
				'toggle_date_to'   => '2001-02-28',
			),
		),
	);
	$active                         = array(
		'advanced' => array(
			'scheduling' => array(
				'toggle_date_from' => '2001-02-01',
				'toggle_date_to'   => '2099-05-03',
			),
		),
	);
	$bad                            = array(
		'advanced' => array(
			'scheduling' => array(
				'toggle_date_from' => 'not a date',
				'toggle_date_to'   => '2099-05-03',
			),
		),
	);
	$clock                          = $active;
	$clock['advanced']['scheduling']['toggle_date_from'] = '2001-02-01 12:35';
	$clockTime = $active;
	$clockTime['advanced']['scheduling']['toggle_time_to'] = '6:30 pm';
	$picker = $active;
	$picker['advanced']['scheduling']['toggle_date_from'] = 'Sat Mar 5 2005';
	$cases = array(
		'guest'                    => array( array( 'action' => 'disable_logged_in' ), true, false ),
		'member'                   => array( array( 'action' => 'disable_logged_out' ), false, true ),
		'unknown'                  => array( array( 'action' => 'hide' ), false, false ),
		'partial'                  => array( $hide, false, false ),
		'partial roles'            => array( $show + array( 'advanced' => array( 'user_roles' => array( 'administrator' ) ) ), false, false ),
		'original show'            => array( $show + $role, true, true ),
		'original role string'     => array(
			$show + array(
				'advanced' => array(
					'user_roles' => 'administrator',
					'scheduling' => array(),
				),
			) + $full,
			true,
			true,
		),
		'original hide'            => array( $hide + $role, false, false ),
		'original empty selection' => array( $hide + $full, true, true ),
		'reviewed hide'            => array( $selected + $hide + $full, false, false ),
		'reviewed roles'           => array( $selected + $show + $role, false, false ),
		'ended'                    => array( $show + $early, false, false ),
		'current'                  => array( $show + $active, true, true ),
		'weekday in picker'        => array( $show + $picker, true, true ),
		'current with time'        => array( $show + $clockTime, true, true ),
		'duplicate time'           => array( $show + $clock, false, false ),
		'login with one date'      => array(
			array(
				'action'   => 'disable_logged_out',
				'advanced' => array( 'scheduling' => array( 'toggle_date_from' => '2099-05-03' ) ),
			),
			false,
			true,
		),
		'incomplete'               => array( $show + array( 'advanced' => array( 'scheduling' => array( 'toggle_date_from' => '2099-05-03' ) ) ), false, false ),
		'invalid'                  => array( $show + $bad, false, false ),
		'invalid group'            => array( $show + array( 'advanced' => 'pending approval' ), false, false ),
	);
	try {
		foreach ( array( 'page', 'content' ) as $target ) {
			foreach ( $cases as $name => list( $rule, $guest, $signed ) ) {
				wp_set_current_user( $admin );
				$record = array( 'toggle_visibility' => $rule + array( 'target' => $target ) );
				update_post_meta( $id, 'siteorigin_premium_meta', $record );
				foreach ( array(
					0      => $guest,
					$admin => $signed,
				) as $user => $allow ) {
					wp_set_current_user( $user );
					$label = "$target, $name, " . ( $user ? 'signed in' : 'visitor' );
					$expect( DocumentAccess::visible( $post ) === $allow, "Use the correct provider decision for $label." );
					$expect( ! DocumentAccess::visible( $post, true ), "Prevent a shared copy for $label." );
					$expect( ( $GLOBALS['post'] ?? null ) === $prior, "Leave the active post alone for $label." );
					$expect( get_post_meta( $id, 'siteorigin_premium_meta', true ) === $record, "Leave the old record unchanged for $label." );
				}
			}
		}
	} finally {
		wp_set_current_user( $admin );
		$GLOBALS['post'] = $prior;
		wp_delete_post( $id, true );
	}
};
