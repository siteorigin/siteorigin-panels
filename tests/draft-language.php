<?php
/** Exercise the public WPML element contracts without requiring a licensed installation. */
use SiteOrigin\Panels\Conversion;
use SiteOrigin\Panels\Documents;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use an administrator on a disposable site.' );
}
if ( function_exists( 'pll_get_post_language' ) || has_filter( 'wpml_element_language_details' ) ) {
	WP_CLI::success( 'A language provider owns this site. Run the contract doubles on a separate clean installation.' );
	return;
}
$checks    = 0;
$created   = array();
$expect    = static function ( $ok, $label ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	++$checks;
};
$id        = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'draft',
		'post_title'   => 'Marée basse',
		'post_content' => '<p>Les rochers sont visibles.</p>',
	)
);
$created[] = $id;
$records   = array(
	$id => (object) array(
		'language_code'        => 'fr-ca',
		'source_language_code' => 'en',
		'trid'                 => 428,
	),
);
$original  = clone $records[ $id ];
$behavior  = 'new';
$writes    = array();
$details   = static function ( $value, $args ) use ( &$records, $expect ) {
	$expect( $args['element_type'] === 'page', 'The read hook expects an unprefixed post type.' );
	return $records[ $args['element_id'] ] ?? $value;
};
$element   = static function ( $type ) {
	return 'post_' . $type;
};
$save      = static function ( $args ) use ( &$records, &$behavior, &$writes, &$created, $id, $expect ) {
	$draft     = $args['element_id'];
	$created[] = $draft;
	$expect( $id !== $draft && get_post_status( $draft ) === 'draft', 'Only a newly created draft can receive a language.' );
	$expect( $args['element_type'] === 'post_page' && $args['language_code'] === 'fr-ca', 'The write hook requires a prefixed post type and the source language.' );
	$expect( $args['trid'] === false && array_key_exists( 'source_language_code', $args ) && $args['source_language_code'] === null, 'The copy must start a separate translation group.' );
	$writes[] = $draft;
	if ( $behavior === 'ignore' ) {
		return;
	}
	$records[ $draft ] = (object) array(
		'language_code'        => $behavior === 'wrong' ? 'en' : $args['language_code'],
		'source_language_code' => $behavior === 'child' ? 'de' : null,
		'trid'                 => $behavior === 'linked' ? 428 : $draft + 1000,
	);
};
$change    = static function ( $post_id ) use ( &$behavior, &$records, $id ) {
	if ( $id !== $post_id && $behavior === 'reset' && isset( $records[ $post_id ] ) ) {
		$records[ $post_id ]->language_code = 'en';
	}
};
add_filter( 'wpml_element_language_details', $details, 10, 2 );
add_filter( 'wpml_element_type', $element );
add_action( 'wpml_set_element_language_details', $save );
add_action( 'save_post_page', $change );
try {
	$before = Documents::read( $id );
	$plan   = Conversion::describe( $id );
	$expect( ! $writes && $plan['language']['code'] === 'fr-ca', 'Review must not change translation assignments.' );
	$records[ $id ]->language_code = 'de';
	$stale                         = Conversion::run( $id, 'block', false, $plan['token'] );
	$expect( is_wp_error( $stale ) && $stale->get_error_code() === 'so_conversion_stale' && ! $writes, 'Language changed after review.' );
	$records[ $id ] = clone $original;
	foreach ( array( 'builder', 'block' ) as $format ) {
		$draft = Conversion::run( $id, $format, false, $plan['token'] );
		$expect( is_int( $draft ) && end( $writes ) === $draft && get_post_status( $draft ) === 'draft', 'Could not make an independent copy.' );
		$expect( $records[ $draft ]->language_code === $original->language_code && $records[ $draft ]->trid !== $original->trid, 'The draft displaced the source translation.' );
	}
	foreach ( array( 'ignore', 'wrong', 'child', 'linked', 'reset' ) as $behavior ) {
		$count  = count( $writes );
		$result = Conversion::run( $id, 'block', false, $plan['token'] );
		$expect( is_wp_error( $result ) && $result->get_error_code() === 'so_conversion_language', 'Rejected language assignment should stop the conversion.' );
		$expect( count( $writes ) === $count + 1 && ! get_post( end( $writes ) ), 'A rejected draft remained on the site.' );
		$expect( (array) $records[ $id ] === (array) $original && Documents::read( $id ) === $before, 'A failed conversion modified the source.' );
	}
	$count = count( $writes );
	$expect( Conversion::run( $id, 'block', true, $plan['token'] ) === $id && Documents::restore( $id ) === $id, 'An in-place round trip failed.' );
	$expect( (array) $records[ $id ] === (array) $original && Documents::read( $id ) === $before && count( $writes ) === $count, 'An in-place edit reassigned the source language.' );
} finally {
	remove_filter( 'wpml_element_language_details', $details );
	remove_filter( 'wpml_element_type', $element );
	remove_action( 'wpml_set_element_language_details', $save );
	remove_action( 'save_post_page', $change );
	foreach ( array_unique( $created ) as $post_id ) {
		if ( $post_id && get_post( $post_id ) ) {
			wp_delete_post( $post_id, true );
		}
	}
}
WP_CLI::success( "$checks WPML language contract checks passed." );
