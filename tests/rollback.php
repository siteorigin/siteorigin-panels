<?php
/** Run with wp eval-file tests/rollback.php --user=<administrator> on a disposable site. */

use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Rollback;
use SiteOrigin\Panels\Translations;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ||
	! current_user_can( 'manage_options' ) || Rollback::saved( 0 ) ) {
	throw new RuntimeException( 'This test requires a disposable site with no pending widget area rollback.' );
}
$checks = 0;
$expect = static function ( $ok, $note ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $note );
	}
	++$checks;
};
$owner  = get_current_user_id();
$areas  = get_option( 'widget_block', null );
$id     = 0;
try {
	$layout   = array(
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
				'text'        => 'مدينة "Knysna" ☀ Cape & Karoo \\ Path',
				'visual'      => true,
			),
		),
	);
	$block    = Blocks::block(
		$layout,
		array(
			'extra'  => new stdClass(),
			'anchor' => 'path-9',
		)
	);
	$tag      = '<!-- wp:' . Editor::BLOCK . '   ' . serialize_block_attributes( $block['attrs'] );
	$full     = $tag . " -->\r\n" . $block['innerHTML'] . "\n<!-- /wp:" . Editor::BLOCK . ' -->';
	$void     = $tag . ' /-->';
	$prefix   = "<!-- wp:group { \"align\": \"wide\" } -->\n<div><!-- wp:paragraph -->\n<p>Unrelated 上海</p>\n<!-- /wp:paragraph -->";
	$suffix   = "</div><!-- /wp:group -->\n<!-- wp:example/badge { \"items\": {} } /-->";
	$both     = $prefix . $full . $void . $full . $suffix;
	$expected = $prefix . $void . $void . $void . $suffix;
	$expect( Rollback::prepare( $both, $n ) === $expected && $n === 2, 'Only the two portable copies change, preserving byte ranges, empty objects and whitespace.' );
	$expect( Rollback::prepare( $expected, $n ) === $expected && $n === 0, 'Already compatible documents remain untouched.' );
	$expect( Rollback::prepare( '<p>Text</p>', $n ) === '<p>Text</p>' && $n === 0, 'No blocks means no changes.' );
	foreach ( array(
		str_replace( $block['innerHTML'], '<p>Hand edited</p>', $full ),
		str_replace( $block['innerHTML'], '<!-- wp:paragraph --><p>Extra block</p><!-- /wp:paragraph -->', $full ),
		str_replace( 'panelsData', 'otherData', $full ),
		substr( $full, 0, strpos( $full, '<!-- /wp:' ) ),
	) as $problem ) {
		$rejected = false;
		try {
			Rollback::prepare( $full . $problem );
		} catch ( InvalidArgumentException $e ) {
			$rejected = true;
		}
		$expect( $rejected, 'Stop the whole operation on an ambiguous block.' );
	}
	$id = wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_title'  => 'Rollback test',
			'post_status' => 'draft',
		)
	);
	$expect( $id && Blocks::storePrepared( $id, $both ) === $id, 'Create mixed document.' );
	$body = static function () use ( $id ) {
		return get_post_field( 'post_content', $id, 'raw' );
	};
	$expect( $body() === $both, 'WordPress retained the original fixture.' );
	update_post_meta( $id, Documents::BACKUP, array( 'content' => 'earlier' ) );
	$plan = Rollback::inspect( $id );
	$expect( $plan['count'] === 2 && ! Rollback::saved( $id ) && $body() === $both, 'Dry run is read only.' );
	wp_set_current_user( 0 );
	$expect( is_wp_error( Rollback::apply( $id, false, $plan['token'] ) ) && is_wp_error( Rollback::inspect( 0 ) ), 'Permissions checked on both steps.' );
	wp_set_current_user( $owner );
	$expect( is_wp_error( Rollback::apply( $id, false, 'outdated' ) ) && $body() === $both, 'Outdated form refused.' );
	$deny = static function ( $check, $post, $key ) {
		return $key === Rollback::BACKUP ? false : $check;
	};
	add_filter( 'add_post_metadata', $deny, 10, 3 );
	try {
		$expect( is_wp_error( Rollback::apply( $id, false, $plan['token'] ) ) && $body() === $both, 'Missing backup prevents the update.' );
	} finally {
		remove_filter( 'add_post_metadata', $deny );
	}
	$other  = str_replace( 'Unrelated', 'unrelated', $both );
	$writer = static function ( $meta, $post, $name ) use ( $other, $id ) {
		global $wpdb;
		if ( $name === Rollback::BACKUP && (int) $post === $id ) {
			$wpdb->update( $wpdb->posts, array( 'post_content' => $other ), array( 'ID' => $id ) );
			clean_post_cache( $id );
		}
	};
	add_action( 'added_post_meta', $writer, 10, 3 );
	try {
		$result = Rollback::apply( $id, false, $plan['token'] );
		$expect( is_wp_error( $result ) && $body() === $other && ! Rollback::saved( $id ), 'A concurrent case-only change wins the database write.' );
	} finally {
		remove_action( 'added_post_meta', $writer );
	}
	Blocks::storePrepared( $id, $both );
	$expect( Rollback::apply( $id, false, $plan['token'] ) === 2 && $body() === $expected, 'Downgrade preserved mixed content.' );
	$expect( Rollback::inspect( $id )['count'] === 0 && Rollback::saved( $id ), 'Preparation is idempotent.' );
	$expect( get_post_meta( $id, Documents::BACKUP, true )['content'] === 'earlier', 'The prior conversion backup survives.' );
	Translations::single();
	$copy = apply_filters( 'pll_copy_post_metas', array( Rollback::BACKUP, 'public' ), false, $id, 0, '' );
	$expect( ! in_array( Rollback::BACKUP, $copy, true ), 'The backup will not leak into translated documents.' );
	$restore = Rollback::inspect( $id, true );
	Blocks::storePrepared( $id, $expected . 'new edit' );
	$expect( is_wp_error( Rollback::apply( $id, true, $restore['token'] ) ) && $body() === $expected . 'new edit', 'Newer work blocks restore.' );
	Blocks::storePrepared( $id, $expected );
	$expect( Rollback::apply( $id, true, $restore['token'] ) === 2 && $body() === $both && ! Rollback::saved( $id ), 'Restored every original byte and removed the snapshot.' );
	$widgets = array(
		2              => array(
			'content'   => $full,
			'extension' => 'path\\to\\file',
		),
		5              => array( 'content' => '<p>Independent</p>' ),
		'_multiwidget' => 1,
	);
	update_option( 'widget_block', $widgets );
	$widgets   = get_option( 'widget_block' );
	$areasPlan = Rollback::inspect( 0 );
	$expect( $areasPlan['count'] === 1 && Rollback::apply( 0, false, $areasPlan['token'] ) === 1, 'Widget areas can be downgraded separately.' );
	$prepared = get_option( 'widget_block' );
	$expect( $prepared[5] === $widgets[5] && $prepared[2]['extension'] === $widgets[2]['extension'] && parse_blocks( $prepared[2]['content'] )[0]['innerHTML'] === '', 'Sidebar neighbors and extra widget data untouched.' );
	$expect( Rollback::apply( 0, true, Rollback::inspect( 0, true )['token'] ) === 1 && get_option( 'widget_block' ) === $widgets && ! Rollback::saved( 0 ), 'Widget areas restored exactly.' );
} finally {
	wp_set_current_user( $owner );
	if ( $id ) {
		wp_delete_post( $id, true );
	}
	if ( $areas === null ) {
		delete_option( 'widget_block' );
	} else {
		update_option( 'widget_block', $areas );
	}
	delete_option( Rollback::AREAS );
}
WP_CLI::success( "$checks downgrade checks passed." );
