<?php
/** Run with wp eval-file tests/conversions.php --user=<administrator>. */
use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\Conversion;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\Editor;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Run as an administrator on a disposable site.' );
}

$checks  = 0;
$expect  = static function ( $condition, $description ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( $description );
	}
	++$checks;
};
$owner   = get_current_user_id();
$created = array();
try {
	$source    = '<!-- wp:paragraph --><p>Moonlit cove</p><!-- /wp:paragraph -->';
	$id        = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_title'   => 'Moonlit cove',
			'post_status'  => 'draft',
			'post_content' => $source,
		)
	);
	$created[] = $id;
	$start     = Documents::read( $id );
	$plan      = Conversion::describe( $id );
	$expect( $plan['source'] === 'content' && count( $plan['choices'] ) === 2, 'Native page accepts a builder document or block' );
	$draft = Conversion::run( $id, 'builder' );
	$expect( ! is_wp_error( $draft ) && $draft !== $id, 'Created separate post' );
	$created[] = $draft;
	$expect( get_post_status( $draft ) === 'draft' && Documents::read( $id ) === $start, 'Draft mode is non-destructive' );
	$doc = get_post_meta( $draft, 'panels_data', true );
	$expect( $doc['widgets'][0]['content'] === $source, 'Serialized inner block is preserved' );
	$doc['extension']               = array( 'unknown' => 'Compatibility data' );
	$doc['widgets'][0]['extension'] = array( 'some_data' => true );
	update_post_meta( $draft, 'panels_data', wp_slash( $doc ) );
	$before = Documents::read( $draft );
	$plan   = Conversion::describe( $draft );
	$expect( $plan['source'] === 'builder', 'Classic source detected' );
	$expect( Conversion::run( $draft, 'block', true, $plan['token'] ) === $draft, 'Converted in place' );
	$block = Documents::read( $draft );
	$expect( $block['layout'] === '' && has_block( Editor::BLOCK, $block['content'] ), 'Block stored without competing meta' );
	$expect( strpos( $block['content'], 'Moonlit cove' ) !== false, 'Portable content' );
	$expect( Conversion::describe( $draft )['layout'] === $doc, 'Opaque fields survive conversion' );
	$expect( is_wp_error( Conversion::run( $draft, 'builder', true, $plan['token'] ) ) && Documents::read( $draft ) === $block, 'Stale request declined' );
	$expect( is_wp_error( Conversion::run( $draft, 'restore' ) ), 'Restore requires explicit target' );
	$expect( Conversion::run( $draft, 'restore', true ) === $draft && Documents::read( $draft ) === $before, 'One-click rollback' );
	$copy = Conversion::run( $draft, 'portable' );
	$expect( ! is_wp_error( $copy ), 'Create independent copy' );
	$created[] = $copy;
	$html      = Documents::read( $copy );
	$expect( ! $html['layout'] && ! has_blocks( $html['content'] ) && strpos( $html['content'], 'Moonlit cove' ) !== false, 'HTML works without plugins' );
	$malformed               = $doc;
	$malformed['grid_cells'] = array();
	update_post_meta( $draft, 'panels_data', wp_slash( $malformed ) );
	$expect( is_wp_error( Conversion::run( $draft, 'refresh', true ) ), 'Retain malformed source for recovery' );
	$expect( get_post_meta( $draft, 'panels_data', true ) === $malformed, 'Invalid refresh left the source unchanged' );
	$doc['widgets'][0]['panels_info']['class'] = 'Unknown_Third_Party_Widget';
	update_post_meta( $draft, 'panels_data', wp_slash( $doc ) );
	$expect( (bool) Conversion::describe( $draft )['warnings'] && is_wp_error( Conversion::run( $draft, 'portable' ) ), 'Missing widgets prevent lossy static conversion' );
	wp_update_post(
		wp_slash(
			array(
				'ID'           => $id,
				'post_content' => $source . $block['content'],
			)
		)
	);
	$expect( Conversion::describe( $id )['source'] === 'mixed' && is_wp_error( Conversion::run( $id, 'builder', true ) ), 'Surrounding blocks never discarded' );
	wp_set_current_user( 0 );
	$expect( is_wp_error( Conversion::describe( $id ) ) && is_wp_error( Conversion::run( $draft, 'block' ) ), 'Require edit permission' );
} finally {
	wp_set_current_user( $owner );
	foreach ( $created as $id ) {
		wp_delete_post( $id, true );
	}
}
WP_CLI::success( "$checks conversion checks passed." );
