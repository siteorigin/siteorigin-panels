<?php
/** Run on a disposable local site with Premium 1 and either Widgets Bundle. */
use SiteOrigin\Panels\LegacyPremium;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! is_admin() || ! current_user_can( 'manage_options' )
	|| ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true )
	|| ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( 'localhost', '127.0.0.1', '[::1]' ), true ) ) {
	throw new RuntimeException( 'Use a local administrator and --context=admin.' );
}
if ( ! class_exists( 'SiteOrigin_Premium_Metabox', false ) || version_compare( SITEORIGIN_PREMIUM_VERSION, '2.0.0-dev', '>=' ) ) {
	throw new RuntimeException( 'Activate Premium 1, its document controls and Widgets Bundle.' );
}

$checks     = 0;
$expect     = static function ( $test, $message ) use ( &$checks ) {
	if ( ! $test ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
$declare    = static function ( $schema ) {
	$schema['location'] = array(
		'type'   => 'section',
		'label'  => 'Location',
		'fields' => array(
			'caption' => array(
				'type'  => 'text',
				'label' => 'Caption',
			),
			'offset'  => array(
				'type'  => 'measurement',
				'label' => 'Offset',
			),
			'places'  => array(
				'type'     => 'select',
				'label'    => 'Places',
				'multiple' => true,
				'options'  => array(
					'bay'  => 'Bay',
					'lake' => 'Lake',
				),
			),
			'details' => array(
				'type'   => 'section',
				'label'  => 'Details',
				'fields' => array(
					'comment' => array(
						'type'  => 'text',
						'label' => 'Comment',
					),
				),
			),
		),
	);
	return $schema;
};
$saved_post = $GLOBALS['post'] ?? null;
$request    = $_POST;
$_POST      = array();
$account    = get_current_user_id();
$key        = LegacyPremium::META;
$create     = static function () {
	return wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'draft',
			'post_title'   => 'Temporary metabox check',
			'post_content' => 'Before',
		)
	);
};
$main       = $create();
$other      = $create();
$read       = static function ( $post ) use ( $key ) {
	return get_post_meta( $post, $key, true );
};
$observed   = array();
$observer   = static function ( $mid, $post, $meta ) use ( $key, &$observed ) {
	if ( $meta === $key ) {
		$observed[] = (int) $post;
	}
};
$save       = static function ( $id ) {
	$prior           = $GLOBALS['post'] ?? null;
	$GLOBALS['post'] = get_post( $id );
	try {
		do_action( 'save_post', $id, $GLOBALS['post'], true );
	} finally {
		$GLOBALS['post'] = $prior;
	}
};
try {
	$expect( $main > 0 && $other > 0 && $main !== $other, 'Two disposable pages.' );
	$revision = _wp_put_post_revision( $main );
	$expect( ! is_wp_error( $revision ) && (int) wp_is_post_revision( $revision ) === $main, 'Real revision with a different ID.' );
	$hidden = array(
		'notes' => 'North \ coast',
		'id'    => '0',
		'check' => false,
		'list'  => array(
			7   => '',
			's' => null,
		),
	);
	$start  = array(
		'location'          => array(
			'caption'     => 'Before',
			'offset'      => '8',
			'offset_unit' => 'em',
			'places'      => array( 'bay', 'lake' ),
			'details'     => array(
				'comment' => 'Before',
				'vendor'  => $hidden,
			),
			'remote'      => $hidden,
		),
		'custom_body_class' => array(
			'body_class'   => 'trail-guide',
			'body_classes' => 'before',
		),
		'toggle_visibility' => array(
			'status'                 => 'disabled',
			'toggle_scheduling_data' => array( 'old' => 1 ),
		),
		'test_extension'    => $hidden,
	);
	update_post_meta( $main, $key, wp_slash( $start ) );
	update_post_meta( $other, $key, array( 'separate' => 'page' ) );
	add_action( 'updated_post_meta', $observer, 10, 3 );
	add_filter( 'siteorigin_premium_metabox_form_options', $declare, 88 );
	$begin = static function ( $label ) use ( $main ) {
		$_POST = wp_slash(
			array(
				'post_ID'                                => (string) $main,
				'_siteorigin_premium_metabox_save_nonce' => wp_create_nonce( 'siteorigin_premium_metabox_save' ),
				'widget-siteorigin-premium'              => array(
					1 => array(
						'custom_body_class' => array( 'body_classes' => '' ),
						'toggle_visibility' => array(
							'target' => 'none',
							'action' => 'show',
						),
						'location'          => array(
							'caption' => $label,
							'offset'  => '',
							'places'  => array( 'lake' ),
							'details' => array(
								'comment' => '',
								'vendor'  => array( 'id' => 'edited' ),
							),
						),
						'test_extension'    => array( 'id' => 'edited' ),
					),
				),
			)
		);
	};
	$begin( 'Trail' );
	$_POST['_siteorigin_premium_metabox_save_nonce'] = 'wrong';
	$save( $main );
	$expect( $read( $main ) === $start && ! $observed, 'Invalid Premium nonce cannot trigger a write.' );
	$begin( 'Trail' );
	$deny = static function ( $caps, $cap ) {
		return 'edit_post' === $cap ? array( 'do_not_allow' ) : $caps;
	};
	add_filter( 'map_meta_cap', $deny, 98, 2 );
	$save( $main );
	remove_filter( 'map_meta_cap', $deny, 98 );
	$expect( $read( $main ) === $start && ! $observed, 'An unprivileged save cannot write the document.' );
	$veto = static function ( $decision, $id, $name ) use ( $key ) {
		return $key === $name ? false : $decision;
	};
	add_filter( 'update_post_metadata', $veto, 20, 3 );
	$save( $main );
	remove_filter( 'update_post_metadata', $veto, 20 );
	$expect( ! $observed && $read( $main ) === $start, 'A provider may decline an update.' );
	$drift = static function ( $schema ) {
		wp_set_current_user( 0 );
		return $schema;
	};
	add_filter( 'siteorigin_premium_metabox_form_options', $drift, 999 );
	$save( $main );
	remove_filter( 'siteorigin_premium_metabox_form_options', $drift, 999 );
	$expect( ! get_current_user_id(), 'A callback ended the session.' );
	wp_set_current_user( $account );
	$expect( ! $observed && $read( $main ) === $start, 'The previous authorization cannot be reused after an account change.' );

	$nested = static function ( $id ) use ( $save, $main, $other ) {
		if ( $id === $main ) {
			$save( $other );
		}
	};
	add_action( 'save_post', $nested, 9 );
	$save( $main );
	remove_action( 'save_post', $nested, 9 );
	$after = $read( $main );
	$expect( $observed === array( $main ), 'One physical write for the actual target.' );
	$expect( $read( $other ) === array( 'separate' => 'page' ), 'A nested save cannot inherit the open form.' );
	$expect( $after['location']['caption'] === 'Trail' && '' === $after['location']['details']['comment'], 'The owner saved a new value and cleared the requested nested value.' );
	$expect( $after['test_extension'] === $hidden && $after['location']['remote'] === $hidden && $after['location']['details']['vendor'] === $hidden, 'Dormant data comes from the prior record at every level.' );
	$expect( ! isset( $after['location']['offset_unit'] ) && $after['location']['places'] === 'lake', 'An obsolete unit and removed list member stay removed.' );
	$expect( 'trail-guide' === $after['custom_body_class']['body_class'] && '' === $after['custom_body_class']['body_classes'], 'An opaque singular value cannot undo a plural clear.' );
	$expect( 'show' === $after['toggle_visibility']['action'] && ! isset( $after['toggle_visibility']['status'] ) && ! isset( $after['toggle_visibility']['toggle_scheduling_data'] ), 'Retired visibility aliases cannot reactivate an old rule.' );
	$begin( 'Different on revision' );
	$save( $revision );
	$save( $other );
	$expect( $read( $main ) === $after && $read( $other ) === array( 'separate' => 'page' ) && $observed === array( $main ), 'A later revision or a second page cannot replay a form.' );
	$begin( 'Second edit' );
	$save( $main );
	$expect( 'Second edit' === $read( $main )['location']['caption'] && $observed === array( $main, $main ), 'A subsequent genuine save remains available.' );
	$winner = array( 'other_writer' => array( 'fresh' => 1 ) );
	$race   = static function ( $result, $id, $name, $next, $prev ) use ( $key, $main, $winner ) {
		if ( $id === $main && $key === $name && is_array( $prev ) ) {
			update_post_meta( $main, $key, $winner );
		}
		return $result;
	};
	add_filter( 'update_post_metadata', $race, 20, 5 );
	$begin( 'Stale' );
	$save( $main );
	remove_filter( 'update_post_metadata', $race, 20 );
	$expect( $read( $main ) === $winner && count( $observed ) === 3, 'An intervening write wins over the older form.' );
	$_POST = array();
	update_post_meta( $main, $key, array( 'api' => true ) );
	$expect( $read( $main ) === array( 'api' => true ), 'Direct metadata writes outside the form can remove fields.' );
} finally {
	$_POST = array();
	wp_set_current_user( $account );
	remove_action( 'updated_post_meta', $observer, 10 );
	remove_filter( 'siteorigin_premium_metabox_form_options', $declare, 88 );
	foreach ( array( $main, $other ) as $id ) {
		if ( $id ) {
			wp_delete_post( $id, true );
		}
	}
	$GLOBALS['post'] = $saved_post;
	$_POST           = $request;
}
WP_CLI::success( sprintf( '%d numbered Premium form checks passed.', $checks ) );
