<?php
/** Inspect a batch of legacy documents without regenerating content or executing callbacks. */
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\CopyReview;
use SiteOrigin\Panels\CopyTable;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Layout;
use SiteOrigin\Panels\Tools;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Run as an administrator on a disposable site.' );
}
$owner   = get_current_user_id();
$checks  = 0;
$expect  = static function ( $ok, $description ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $description );
	}
	++$checks;
};
$created = array();
$build   = static function ( string $body, $meta = null, string $type = 'page' ) use ( &$created ) {
	$id = wp_insert_post(
		array(
			'post_type'   => $type,
			'post_title'  => 'North beach & dunes',
			'post_status' => 'draft',
		),
		true
	);
	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( $id->get_error_message() );
	}
	$created[] = $id;
	if ( $body !== '' && Blocks::storePrepared( $id, $body ) !== $id ) {
		throw new RuntimeException( 'Could not store the fixture.' );
	}
	if ( $meta !== null ) {
		update_post_meta( $id, 'panels_data', wp_slash( $meta ) );
	}
	return $id;
};
$deny    = null;
$called  = 0;
$before  = $_GET;
try {
	$doc                 = Layout::emptyLayout();
	$doc['grids'][]      = array( 'cells' => 1 );
	$doc['grid_cells'][] = array(
		'grid'   => 0,
		'weight' => 1,
	);
	$doc['widgets'][]    = array(
		'text'        => 'A walk [so_review_unexpected_shortcode] beside the river.',
		'panels_info' => array(
			'grid'  => 0,
			'cell'  => 0,
			'class' => 'WP_Widget_Text',
		),
	);
	$node                = Blocks::block( $doc );
	$saved               = serialize_block( $node );
	$old                 = '<!-- wp:' . Editor::BLOCK . ' ' . serialize_block_attributes( $node['attrs'] ) . ' /-->';
	$native              = '<!-- wp:paragraph --><p>A regular paragraph.</p><!-- /wp:paragraph -->';
	$rule                = '<!-- wp:group {"siteoriginPremium":{"disable_logged_out":true}} --><div class="wp-block-group">' . $old . '</div><!-- /wp:group -->';

	$first   = $build( $old );
	$current = $build( $saved );
	$other   = $build( 'An earlier description.', $doc );
	$classic = $build( $node['innerHTML'], $doc );
	$blank   = $build( '', $doc );
	$hidden  = $build( $rule );
	$mixed   = $build( $native . $rule . $saved . $old );
	$second  = $build( $native, $doc );
	$invalid = $build( '<!-- wp:' . Editor::BLOCK . ' {"panelsData":"broken"} /-->' );
	$changed = $build( str_replace( $node['innerHTML'], '<div class="so-content"><p>Different text.</p></div>', $saved ) );
	$empty   = $build( '', Layout::emptyLayout() );
	$pattern = $build( $old, null, 'wp_block' );
	$clean   = $build( $native );
	$skip    = $build( $old );
	$blocked = $build( $saved );
	wp_trash_post( $skip );
	$deny = static function ( $caps, $cap, $user, $args ) use ( $blocked ) {
		if ( $cap === 'edit_post' && (int) ( $args[0] ?? 0 ) === $blocked ) {
			return array( 'do_not_allow' );
		}
		return $caps;
	};
	add_filter( 'map_meta_cap', $deny, 999, 4 );
	add_shortcode(
		'so_review_unexpected_shortcode',
		static function () use ( &$called ) {
			++$called;
			return 'unexpected';
		}
	);
	$source = array_map( array( Documents::class, 'read' ), $created );
	$from   = $first - 1;
	$after  = $from;
	$rows   = array();
	do {
		$batch = CopyReview::batch( $after, 3 );
		$expect( ! is_wp_error( $batch ) && count( $batch['items'] ) <= 3, 'Inspect only the current batch.' );
		$expect( ! $batch['next_after'] || $batch['next_after'] > $after, 'The cursor must advance.' );
		foreach ( $batch['items'] as $row ) {
			$expect( $row['id'] > $after && ! isset( $rows[ $row['id'] ] ), 'Review a post only once.' );
			$rows[ $row['id'] ] = $row;
		}
		$after = $batch['next_after'];
	} while ( $after );
	$expect( $rows[ $first ]['status'] === 'missing' && $rows[ $first ]['source'] === 'block', 'A preview in block attributes alone is not public HTML.' );
	$expect( $rows[ $current ]['status'] === 'present' && $rows[ $classic ]['status'] === 'present', 'Recognize stored copies in both editors.' );
	$expect( $rows[ $other ]['status'] === 'other' && $rows[ $blank ]['status'] === 'missing', 'Separate existing prose from a blank classic page.' );
	$expect( $rows[ $hidden ]['status'] === 'conditional' && ! $rows[ $hidden ]['missing'], 'An enclosing Group can suppress the copy.' );
	$expect( $rows[ $mixed ]['source'] === 'mixed' && $rows[ $mixed ]['layouts'] === 3 && $rows[ $mixed ]['conditional'] === 1 && $rows[ $mixed ]['missing'] === 1, 'Count nested layouts individually.' );
	$expect( $rows[ $second ]['source'] === 'secondary' && $rows[ $second ]['status'] === 'archived', 'WordPress blocks take precedence over the older metadata.' );
	$expect( $rows[ $invalid ]['status'] === 'invalid', 'A damaged layout needs manual recovery.' );
	$expect( $rows[ $changed ]['status'] === 'other', 'Do not trust edited HTML just because the wrapper matches.' );
	$expect( $rows[ $empty ]['status'] === 'empty', 'An empty layout has no widgets to show.' );
	$expect( $rows[ $pattern ]['type'] === 'wp_block' && $rows[ $pattern ]['status'] === 'missing', 'Include separately edited patterns.' );
	$expect( ! isset( $rows[ $clean ] ) && ! isset( $rows[ $skip ] ) && ! isset( $rows[ $blocked ] ), 'Skip unrelated posts, trash and posts the administrator cannot edit.' );
	$expect( ! $called && array_map( array( Documents::class, 'read' ), $created ) === $source, 'Do not render shortcodes or update posts.' );
	$expect( is_wp_error( CopyReview::batch( -1 ) ) && is_wp_error( CopyReview::batch( 0, 101 ) ) && is_wp_error( CopyReview::batch( 0, 0 ) ), 'Validate batch parameters.' );
	$expect( false !== strpos( CopyTable::link( $first ), 'after=' . $first ), 'A continuation link carries the last candidate.' );
	$_GET = array(
		'so_copies' => '1',
		'after'     => (string) $from,
	);
	ob_start();
	Tools::screen();
	$html = ob_get_clean();
	$expect( false !== strpos( $html, esc_url( Tools::link( $first ) ) ) && false === strpos( $html, esc_url( Tools::link( $mixed ) ) ), 'Link single layouts to review and mixed layouts to the editor.' );
	$expect( false === strpos( $html, 'A walk' ) && false === strpos( $html, 'method="post"' ), 'Keep widget content and writes out of the report.' );
	$expect( ! $called && array_map( array( Documents::class, 'read' ), $created ) === $source, 'The admin view is read only.' );
	wp_set_current_user( 0 );
	$expect( is_wp_error( CopyReview::batch() ), 'Browsing the report requires site administration privileges.' );
	WP_CLI::success( "$checks saved copy review checks passed." );
} finally {
	$_GET = $before;
	wp_set_current_user( $owner );
	remove_shortcode( 'so_review_unexpected_shortcode' );
	if ( $deny ) {
		remove_filter( 'map_meta_cap', $deny, 999 );
	}
	foreach ( $created as $id ) {
		wp_delete_post( $id, true );
	}
}
