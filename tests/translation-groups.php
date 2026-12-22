<?php
/** Exercise cached translation descriptions even on WordPress without Polylang. */
use SiteOrigin\Panels\ClassicMaps;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\Translations;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a local administrator test account.' );
}

final class SiteOrigin_Test_Translation_Value {
	public static $loaded = 0;
	public function __wakeup() {
		++self::$loaded;
	}
}

$checks  = 0;
$expect  = static function ( $ok, $message ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
$tax     = 'post_translations';
$created = ! taxonomy_exists( $tax );
if ( $created ) {
	register_taxonomy( $tax, 'page', array( 'public' => false ) );
}

$pages  = array();
$ids    = array();
$inject = null;
try {
	foreach ( array( 'en', 'fr', 'it' ) as $code ) {
		$id = wp_insert_post(
			array(
				'post_type'  => 'page',
				'post_title' => 'Translation group ' . $code,
			),
			true
		);
		$expect( ! is_wp_error( $id ) && $id > 0, 'Could not create a translation page.' );
		$pages[ $code ] = $id;
	}
	foreach ( array( 1, 2 ) as $i ) {
		$item = wp_insert_term( 'group-' . wp_generate_uuid4(), $tax );
		$expect( ! is_wp_error( $item ), 'Could not create a group term.' );
		$ids[] = (int) $item['term_id'];
	}
	$source      = $pages['en'];
	$target      = $pages['fr'];
	$members     = array(
		'en' => 'lakes',
		'fr' => 'lakes',
		'it' => 'beaches',
	);
	$normal      = $pages + array( 'sync' => $members );
	$description = serialize( $normal );
	// Inject at term lookup so a companion plugin never writes or reads a corrupt term.
	$inject = static function ( $term ) use ( $ids, &$description ) {
		if ( $term instanceof WP_Term && in_array( (int) $term->term_id, $ids, true ) ) {
			$term              = clone $term;
			$term->description = $description;
		}
		return $term;
	};
	add_filter( 'get_post_translations', $inject, 999 );
	wp_cache_set( $source, array( $ids[0] ), $tax . '_relationships' );
	$check   = static function ( $from, $to ) {
		$keys = array( 'headline', 'panels_data', Documents::BACKUP, ClassicMaps::KEY, 'panels_data' );
		return array_values( Translations::single()->copy_panels_data( $keys, true, $from, $to, 'fr' ) );
	};
	$accept  = array( 'headline', 'panels_data' );
	$decline = array( 'headline' );
	$expect( $check( $source, $target ) === $accept, 'Explicitly linked translations share a layout once.' );
	$expect( $check( $source, $pages['it'] ) === $decline, 'An independent translation inherited the layout.' );
	$expect( $check( $source, $source ) === $decline, 'The same post cannot be its own translation.' );
	$description = serialize( array_map( 'strval', $pages ) + array( 'sync' => $members ) );
	$expect( $check( (string) $source, (string) $target ) === $accept, 'WordPress numeric string IDs must still work.' );

	$marker = new SiteOrigin_Test_Translation_Value();
	$cases  = array(
		'empty'         => '',
		'plain'         => 'Unrelated text',
		'incomplete'    => substr( serialize( $normal ), 0, -4 ) . '}',
		'number'        => serialize( 17 ),
		'no group'      => serialize( $pages ),
		'no target'     => serialize( $pages + array( 'sync' => array( 'en' => 1 ) ) ),
		'object'        => serialize( $marker ),
		'object group'  => serialize( $pages + array( 'sync' => $marker ) ),
		'object member' => serialize(
			$pages + array(
				'sync' => array(
					'en' => $marker,
					'fr' => $marker,
				),
			)
		),
		'object page'   => serialize( array( 'fr' => $marker ) + $normal ),
		'array group'   => serialize(
			$pages + array(
				'sync' => array(
					'en' => array( 1 ),
					'fr' => array( 1 ),
				),
			)
		),
		'ambiguous'     => serialize( $normal + array( 'de' => $target ) ),
		'empty group'   => serialize(
			$pages + array(
				'sync' => array(
					'en' => '',
					'fr' => '',
				),
			)
		),
	);
	foreach ( $cases as $label => $description ) {
		$expect( $check( $source, $target ) === $decline, "Unexpected sync for $label." );
		$expect( SiteOrigin_Test_Translation_Value::$loaded === 0, "Reading $label invoked a class callback." );
	}
	$description = serialize( $normal + array( 'de' => $marker ) );
	$expect( $check( $source, $target ) === $accept && SiteOrigin_Test_Translation_Value::$loaded === 0, 'A bad unrelated language must be ignored.' );
	wp_cache_set( $source, $ids, $tax . '_relationships' );
	$expect( $check( $source, $target ) === $decline, 'Multiple translation groups are ambiguous.' );
	wp_cache_set( $source, array(), $tax . '_relationships' );
	$expect( $check( $source, $target ) === $decline, 'A removed relationship must not be remembered.' );
} finally {
	if ( $inject ) {
		remove_filter( 'get_post_translations', $inject, 999 );
	}
	if ( isset( $source ) ) {
		wp_cache_delete( $source, $tax . '_relationships' );
	}
	foreach ( $ids as $term ) {
		wp_delete_term( $term, $tax );
	}
	foreach ( $pages as $page ) {
		wp_delete_post( $page, true );
	}
	if ( $created ) {
		unregister_taxonomy( $tax );
	}
}
WP_CLI::success( "$checks translation group checks passed." );
