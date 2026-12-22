<?php
/** Local WordPress conversion checks with nested saves on the same page. */
use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\Conversion;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\Editor;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Run on a disposable site as its administrator.' );
}
$checks  = 0;
$expect  = static function ( $ok, $message ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
$old     = '<!-- wp:paragraph --><p>Kayak times</p><!-- /wp:paragraph -->';
$latest  = '<!-- wp:paragraph --><p>New ferry times</p><!-- /wp:paragraph -->';
$cases   = array(
	'early'    => 'content_save_pre',
	'late'     => 'wp_insert_post_data',
	'heading'  => 'wp_insert_post_data',
	'provider' => 'siteorigin_panels_copy_content_update_method',
	'direct'   => 'siteorigin_panels_copy_content_update_method',
	'layout'   => 'siteorigin_panels_copy_content_update_method',
	'metadata' => 'added_post_meta',
	'replace'  => 'added_post_meta',
	'after'    => 'save_post',
	'sibling'  => 'wp_insert_post_data',
);
$fixture = static function () use ( $old ) {
	$page = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_title'   => 'Daily departures',
			'post_status'  => 'draft',
			'post_content' => $old,
		),
		true
	);
	if ( is_wp_error( $page ) || ! $page ) {
		throw new RuntimeException( 'The test page could not be created.' );
	}
	wp_save_post_revision( $page );
	return $page;
};
foreach ( $cases as $step => $hook ) {
	$id    = $fixture();
	$other = 0;
	try {
		$target   = in_array( $step, array( 'metadata', 'replace', 'direct', 'provider', 'layout' ), true ) ? 'builder' : 'block';
		$other    = $step === 'sibling' ? $fixture() : $id;
		$nested   = null;
		$layout   = null;
		$write    = static function () use ( $other, $latest, $step, &$layout, &$nested ) {
			if ( $nested !== null ) {
				return;
			}
			$nested = false;
			if ( $step === 'layout' || $step === 'replace' ) {
				$layout                          = get_post_meta( $other, 'panels_data', true );
				$layout['widgets'][0]['content'] = $latest;
				$nested                          = update_post_meta( $other, 'panels_data', wp_slash( $layout ) );
				return;
			}
			$change = array(
				'ID'         => $other,
				'post_title' => 'Revised schedule',
			);
			if ( $step !== 'heading' ) {
				$change['post_content'] = $latest;
			}
			$nested = wp_update_post( wp_slash( $change ), true );
		};
		$listener = static function ( $value, $post = null, $field = null ) use ( $id, $hook, $step, $write ) {
			switch ( $hook ) {
				case 'content_save_pre':
					if ( false !== strpos( $value, 'wp:' . Editor::BLOCK ) ) {
						$write();
					}
					break;
				case 'wp_insert_post_data':
					if ( (int) ( $post['ID'] ?? 0 ) === $id && false !== strpos( $value['post_content'], 'wp:' . Editor::BLOCK ) ) {
						$write();
					}
					break;
				case 'siteorigin_panels_copy_content_update_method':
					if ( $field === $id ) {
						$write();
						return $step === 'direct' ? 'direct_db' : 'wp_update_post';
					}
					break;
				case 'added_post_meta':
					if ( $post === $id && $field === 'panels_data' ) {
						$write();
					}
					break;
				case 'save_post':
					if ( $value === $id && has_block( Editor::BLOCK, $post ) ) {
						$write();
					}
					break;
			}
			return $value;
		};
		add_filter( $hook, $listener, 350, 3 );
		try {
			$result = Conversion::run( $id, $target, true );
		} finally {
			remove_filter( $hook, $listener, 350 );
		}
		$expect( ! Admin::writing(), "Save guard did not close at $step." );
		$expect( ! metadata_exists( 'post', $id, '_so_panels_review' ), 'Temporary review information persisted.' );
		$state  = Documents::read( $id );
		$backup = get_post_meta( $id, Documents::BACKUP, true );
		if ( $step === 'layout' || $step === 'replace' ) {
			$expect( $nested && $layout && $state['layout'] === $layout && $state['content'] === $old, "Keep a newer classic edit without adding an unrelated mirror at $step." );
		} else {
			$expect( $nested === $other, "Blocked an independent save during $step." );
			$expected = $step === 'heading' ? $old : $latest;
			$expect( get_post_field( 'post_content', $other, 'raw' ) === $expected && get_post_field( 'post_title', $other, 'raw' ) === 'Revised schedule', "Lost a newer page edit during $step." );
			$expect( $state['layout'] === '', "Partial layout left behind at $step." );
		}
		if ( $step === 'sibling' ) {
			$expect( $result === $id && has_block( Editor::BLOCK, $state['content'] ) && Documents::matches( $id, $backup, $state ), 'A different page edit interrupted the conversion.' );
			$expect( Documents::restore( $id ) === $id && get_post_field( 'post_content', $id, 'raw' ) === $old, 'A separate page edit must not invalidate undo.' );
			continue;
		}
		$expect( is_wp_error( $result ) && $result->get_error_code() === 'so_conversion_stale', "Missing conflict notice at $step." );
		if ( $step === 'after' ) {
			$expect( is_array( $backup ) && $backup['content'] === $old && ! Documents::matches( $id, $backup, $state ), 'Identify the committed conversion as superseded.' );
			$expect( is_wp_error( Documents::restore( $id ) ) && Documents::read( $id ) === $state, 'Undo cannot replace an independent later edit.' );
		} else {
			$expect( $backup === '', "An uncommitted conversion left a backup at $step." );
		}
	} finally {
		if ( $other && $other !== $id ) {
			wp_delete_post( $other, true );
		}
		wp_delete_post( $id, true );
	}
}
WP_CLI::success( "$checks conversion conflict checks passed." );
