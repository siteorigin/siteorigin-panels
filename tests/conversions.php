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
	// Exercise an older layout without a portable copy. Even the HTML
	// conversion must write new post_content, not just remove metadata.
	wp_update_post(
		array(
			'ID'           => $draft,
			'post_content' => '',
		)
	);
	$before = Documents::read( $draft );
	$expect( $before['content'] === '', 'Start without an HTML copy.' );
	$plan = Conversion::describe( $draft );
	$expect( $plan['source'] === 'builder', 'Classic source detected' );
	$expect( Conversion::run( $draft, 'block', true, $plan['token'] ) === $draft, 'Converted in place' );
	$block = Documents::read( $draft );
	$expect( $block['layout'] === '' && has_block( Editor::BLOCK, $block['content'] ), 'Block stored without competing meta' );
	$expect( strpos( $block['content'], 'Moonlit cove' ) !== false, 'Portable content' );
	$expect( Conversion::describe( $draft )['layout'] === $doc, 'Opaque fields survive conversion' );
	$expect( is_wp_error( Conversion::run( $draft, 'builder', true, $plan['token'] ) ) && Documents::read( $draft ) === $block, 'Stale request declined' );
	$expect( is_wp_error( Conversion::run( $draft, 'restore' ) ), 'Restore requires explicit target' );
	$expect( Conversion::run( $draft, 'restore', true ) === $draft && Documents::read( $draft ) === $before, 'One-click rollback' );

	// A plugin can change the reviewed words before or after core checks for
	// empty content. A successful conversion must still have a usable undo.
	foreach ( array(
		array( $draft, 'block' ),
		array( $draft, 'portable' ),
		array( $draft, 'refresh' ),
		array( $id, 'builder' ),
	) as list( $target, $format ) ) {
		$original = Documents::read( $target );
		$undo     = get_post_meta( $target, Documents::BACKUP, true );
		wp_save_post_revision( $target );
		$revisions = array_keys( wp_get_post_revisions( $target ) );
		foreach ( array( 'content_save_pre', 'wp_insert_post_data' ) as $hook ) {
			$calls  = 0;
			$change = static function ( $text ) use ( &$calls ) {
				if ( strpos( $text, 'Moonlit cove' ) !== false ) {
					++$calls;
					return str_replace( 'Moonlit cove', 'Another bay', $text );
				}
				return $text;
			};
			$filter = $hook === 'content_save_pre' ? $change : static function ( $fields, $post ) use ( $change, $target ) {
				if ( (int) ( $post['ID'] ?? 0 ) === $target ) {
					$fields['post_content'] = $change( $fields['post_content'] );
				}
				return $fields;
			};
			add_filter( $hook, $filter, 500, 2 );
			try {
				$result = Conversion::run( $target, $format, true );
			} finally {
				remove_filter( $hook, $filter, 500 );
			}
			$expect( $calls > 0, "Missing filtered content for $format, $hook" );
			$expect( is_wp_error( $result ), "Accepted changed content for $format, $hook" );
			$expect( Documents::read( $target ) === $original, "Lost the source for $format, $hook" );
			$expect( get_post_meta( $target, Documents::BACKUP, true ) === $undo, "Lost the previous undo for $format, $hook" );
			$expect( array_keys( wp_get_post_revisions( $target ) ) === $revisions, "Created an incomplete revision for $format, $hook" );
		}
	}
	$expect( Conversion::run( $draft, 'restore', true ) === $draft && Documents::read( $draft ) === $block, 'The previous undo still works after a filtered conversion.' );
	$expect( Conversion::run( $draft, 'restore', true ) === $draft && Documents::read( $draft ) === $before, 'Undo remains reversible.' );
	foreach ( array(
		array( $draft, 'block' ),
		array( $draft, 'portable' ),
		array( $id, 'builder' ),
	) as list( $target, $format ) ) {
		$attempt = 0;
		$alter   = static function ( $fields, $post ) use ( &$attempt, $target ) {
			$other = (int) ( $post['ID'] ?? 0 );
			if ( $other && (int) get_post_meta( $other, '_so_converted_from', true ) === $target && strpos( $fields['post_content'], 'Moonlit cove' ) !== false ) {
				$attempt                = $other;
				$fields['post_content'] = 'Another bay';
			}
			return $fields;
		};
		add_filter( 'wp_insert_post_data', $alter, 500, 2 );
		try {
			$result = Conversion::run( $target, $format );
		} finally {
			remove_filter( 'wp_insert_post_data', $alter, 500 );
			if ( $attempt ) {
				$created[] = $attempt;
			}
		}
		$expect( $attempt && $attempt !== $target, "Missing separate draft for $format" );
		$expect( is_wp_error( $result ) && ! get_post( $attempt ), "Kept a draft changed by a save filter for $format" );
		$expect( Documents::read( $draft ) === $before && Documents::read( $id ) === $start, "Draft creation for $format changed the source." );
	}
	$copy = Conversion::run( $draft, 'portable' );
	$expect( ! is_wp_error( $copy ), 'Create independent copy' );
	$created[] = $copy;
	$html      = Documents::read( $copy );
	$expect( ! $html['layout'] && ! has_blocks( $html['content'] ) && strpos( $html['content'], 'Moonlit cove' ) !== false, 'HTML works without plugins' );
	// A previous theme can leave a template that the active theme cannot offer.
	// Revalidating that template would fail after the database body had changed.
	update_post_meta( $copy, '_wp_page_template', 'last-season.php' );
	$expect( Conversion::run( $copy, 'builder', true ) === $copy, 'Convert without resetting an unavailable theme template.' );
	$expect( get_post_meta( $copy, '_wp_page_template', true ) === 'last-season.php', 'Retain the template when saving the readable copy.' );
	$expect( Documents::restore( $copy ) === $copy, 'Restore without validating the previous theme.' );
	clean_post_cache( $copy );
	$expect( Documents::read( $copy ) === $html && get_post_meta( $copy, '_wp_page_template', true ) === 'last-season.php', 'Restore the exact document and keep the selected template.' );
	$expect( Conversion::run( $copy, 'block', true ) === $copy, 'Convert a page from the previous theme directly to a Layout block.' );
	$expect( Documents::restore( $copy ) === $copy && Documents::read( $copy ) === $html, 'Undo the Layout block conversion exactly.' );
	$expect( get_post_meta( $copy, '_wp_page_template', true ) === 'last-season.php', 'Undo never substitutes a template from a different theme.' );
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
