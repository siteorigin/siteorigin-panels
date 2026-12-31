<?php
/** Inspect a batch of legacy documents without regenerating content or executing callbacks. */
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Conversion;
use SiteOrigin\Panels\CopyReview;
use SiteOrigin\Panels\CopyTable;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Layout;
use SiteOrigin\Panels\Portable;
use SiteOrigin\Panels\Rollback;
use SiteOrigin\Panels\Tools;
use SiteOrigin\Widgets\SavedCopies;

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
	$button              = '<!-- wp:sowb/siteorigin-widget-button-widget {"widgetClass":"SiteOrigin_Widget_Button_Widget","widgetData":{"text":"Tide times","url":"/tides/"}} /-->';
	$group               = '<!-- wp:group --><div class="wp-block-group">' . $button . $old . '</div><!-- /wp:group -->';

	$first   = $build( $old );
	$current = $build( $saved );
	$other   = $build( 'An earlier description.', $doc );
	$classic = $build( $node['innerHTML'], $doc );
	$blank   = $build( '', $doc );
	$hidden  = $build( $rule );
	$mixed   = $build( $native . $rule . $saved . $old );
	$second  = $build( $native, $doc );
	$invalid = $build( '<!-- wp:' . Editor::BLOCK . ' {"panelsData":"broken"} /-->' );

	$inside = static function ( $child ) use ( $doc ) {
		$outer              = $doc;
		$outer['widgets'][] = array(
			'panels_info' => array(
				'class' => 'SiteOrigin_Panels_Widgets_Layout',
				'grid'  => 0,
				'cell'  => 0,
			),
			'panels_data' => $child,
		);
		return $outer;
	};
	$stack  = $doc;
	for ( $depth = 0; $depth < Layout::MAX_DEPTH; ++$depth ) {
		$stack = $inside( $stack );
	}
	$expect( Layout::complete( $stack ) === $stack && null === Layout::complete( $inside( $stack ) ), 'Use the same nesting limit as the layout editor.' );

	// The first text widget still renders, hiding damage one or two editors deeper.
	$valid                                  = $inside( wp_json_encode( $inside( $doc ) ) );
	$prior                                  = Blocks::block( $valid );
	$bad                                    = $inside( wp_json_encode( $inside( 'unreadable' ) ) );
	$prior['attrs']['panelsData']           = $bad;
	$broken                                 = array(
		$build( $prior['innerHTML'], $bad ),
		$build( serialize_block( $prior ) ),
		$build( $native . $saved . serialize_block( $prior ) ),
	);
	$historical                             = $build( $node['innerHTML'], $inside( '""' ) );
	$unrelated                              = $doc;
	$unrelated['widgets'][0]['panels_data'] = 'belongs to the extension';
	$unrelatedId                            = $build( $node['innerHTML'], $unrelated );

	$changed      = $build( str_replace( $node['innerHTML'], '<div class="so-content"><p>Different text.</p></div>', $saved ) );
	$empty        = $build( '', Layout::emptyLayout() );
	$pattern      = $build( $old, null, 'wp_block' );
	$paired       = $build( $button . $group );
	$escaped      = $build( $old . '<pre>&lt;!-- wp:sowb/button /--&gt;</pre>' );
	$archive      = $build( $button, $doc );
	$clean        = $build( $native );
	$skip         = $build( $old );
	$blocked      = $build( $saved );
	$placeholders = array();
	foreach ( array( '<p>&nbsp;<br></p>', '<p>&#160;&#x200B;</p>', "<div>\u{FEFF}\u{202f}</div>", '<!-- <img src="/pending.jpg"> -->' ) as $markup ) {
		$placeholders[] = $build( '<div class="so-content">' . $markup . '</div>', $doc );
	}
	$readable = array();
	foreach ( array( '<p>0</p>', '<p>&lt;img&gt;</p>', '<p>عربي</p>', '<img src="/coast.jpg">', '<hr>' ) as $markup ) {
		$readable[] = $build( '<div class="so-content">' . $markup . '</div>', $doc );
	}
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
	foreach ( $broken as $id ) {
		$expect( $rows[ $id ]['status'] === 'invalid', 'Readable sibling HTML cannot certify a damaged inner editor.' );
	}
	$expect( $rows[ $historical ]['status'] === 'present' && $rows[ $unrelatedId ]['status'] === 'present', 'Ignore unrelated widget fields and recognize the original empty Layout Builder value.' );
	$expect( $rows[ $changed ]['status'] === 'other', 'Do not trust edited HTML just because the wrapper matches.' );
	$expect( $rows[ $empty ]['status'] === 'empty', 'An empty layout has no widgets to show.' );
	$expect( $rows[ $pattern ]['type'] === 'wp_block' && $rows[ $pattern ]['status'] === 'missing', 'Include separately edited patterns.' );
	$expect( $rows[ $paired ]['bundle_blocks'] === 2 && $rows[ $paired ]['layouts'] === 1, 'Identify separate widget blocks and Layout blocks inside Groups.' );
	$expect( $rows[ $archive ]['bundle_blocks'] === 1 && $rows[ $archive ]['status'] === 'archived', 'Identify a widget block next to an archived classic layout.' );
	$expect( ! $rows[ $escaped ]['bundle_blocks'] && ! $rows[ $mixed ]['bundle_blocks'], 'Do not count literal examples or widgets inside the layout.' );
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
	$expect( false !== strpos( $html, esc_url( Tools::link( $first ) ) ) && false !== strpos( $html, esc_url( Tools::link( $mixed ) ) ), 'Link single and mixed layouts to the review screen.' );
	$expect( false === strpos( $html, 'A walk' ) && false === strpos( $html, 'method="post"' ), 'Keep widget content and writes out of the report.' );
	$expect( ! $called && array_map( array( Documents::class, 'read' ), $created ) === $source, 'The admin view is read only.' );
	foreach ( $broken as $id ) {
		$original = Documents::read( $id );
		$expect( ! isset( Conversion::describe( $id )['choices']['refresh'] ) && is_wp_error( Conversion::run( $id, 'refresh', true ) ), 'Do not replace the saved copy with a partial result.' );
		$expect( Documents::read( $id ) === $original && ! metadata_exists( 'post', $id, Documents::BACKUP ), 'The incomplete layout must remain recoverable.' );
	}
	$expect( isset( Conversion::describe( $historical )['choices']['refresh'] ), 'An empty inner editor must not block a refresh.' );
	try {
		Rollback::prepare( $native . $saved . serialize_block( $prior ) );
		throw new RuntimeException( 'A rollback could remove a working copy of a broken inner layout.' );
	} catch ( InvalidArgumentException $exception ) {
		$expect( $exception->getMessage() !== '', 'Explain why the document cannot be rolled back.' );
	}

	// A plugin may have supplied a readable widget at the last save. Its
	// absence must not let a refresh replace the copy with just the neighbor.
	$extension         = static function ( $html, $class ) {
		return $class === 'Example_Opening_Hours' ? '<p>Open until 6</p>' : $html;
	};
	$pair              = $doc;
	$pair['widgets'][] = array(
		'panels_info' => array(
			'grid'  => 0,
			'cell'  => 0,
			'class' => 'Example_Opening_Hours',
		),
	);
	add_filter( 'siteorigin_panels_portable_widget', $extension, 10, 2 );
	try {
		$both = Blocks::block( $pair );
		$deep = Blocks::block( $inside( wp_json_encode( $pair ) ) );
	} finally {
		remove_filter( 'siteorigin_panels_portable_widget', $extension, 10 );
	}
	$expect( false !== strpos( $both['innerHTML'], 'Open until 6' ), 'The initial provider supplied static HTML.' );
	$placeholder = static function ( $html, $class ) {
		return $class === 'Example_Opening_Hours' ? '<p>&nbsp;<br></p>' : $html;
	};
	add_filter( 'siteorigin_panels_portable_widget', $placeholder, 10, 2 );
	try {
		foreach ( array( $build( $both['innerHTML'], $pair ), $build( serialize_block( $both ) ), $build( $native . $saved . serialize_block( $deep ) ) ) as $id ) {
			$unchanged = Documents::read( $id );
			$refresh   = Conversion::run( $id, 'refresh', true );
			$expect( is_wp_error( $refresh ) && Documents::read( $id ) === $unchanged, 'A blank placeholder must not replace a readable widget beside its neighbor.' );
		}
	} finally {
		remove_filter( 'siteorigin_panels_portable_widget', $placeholder, 10 );
	}
	foreach ( $placeholders as $id ) {
		$expect( $rows[ $id ]['status'] === 'missing' && 1 === $rows[ $id ]['missing'], 'Formatting characters and commented-out media are not a readable copy.' );
	}
	foreach ( $readable as $id ) {
		$expect( $rows[ $id ]['status'] === 'present', 'Do not discard visible text, character references or media-only content.' );
	}
	$expect( Portable::refreshNotice( $both['innerHTML'], str_replace( 'Open until 6', 'Open until 5', $both['innerHTML'] ) ) === '', 'Updating an existing readable fragment should be allowed.' );
	$section    = '<div class="so-content-item" style="padding:1em">';
	$prior_copy = '<div class="so-content">' . $section . 'Hours</div>' . $section . '&nbsp;</div></div>';
	$swapped    = '<div class="so-content">' . $section . '&nbsp;</div>' . $section . 'News</div></div>';
	$expect( Portable::refreshNotice( $prior_copy, $swapped ) !== '', 'A newly readable section cannot mask a blank replacement in the same layout.' );
	$expect( Portable::refreshNotice( $prior_copy, str_replace( 'Hours', 'Events</div>' . $section . 'Hours', $prior_copy ) ) === '', 'A newly available widget can precede a readable neighbor.' );
	foreach ( array( '<span title="<img>"></span>', '<script>var markup = "<img>";</script>', '<style>/* <hr> */</style>', '<img-placeholder></img-placeholder>' ) as $fragment ) {
		$expect( ! Portable::hasContent( $fragment ), 'Inactive markup is not a media item.' );
	}
	$partial = array(
		$build( $both['innerHTML'], $pair ),
		$build( serialize_block( $both ) ),
		$build( $native . $saved . serialize_block( $deep ) ),
	);
	foreach ( $partial as $id ) {
		$original = Documents::read( $id );
		$plan     = Conversion::describe( $id );
		$expect( ! isset( $plan['choices']['refresh'] ) && isset( $plan['warnings']['invalid_copy'] ), 'An absent provider could remove part of a saved copy.' );
		$expect( is_wp_error( Conversion::run( $id, 'refresh', true ) ) && $original === Documents::read( $id ), 'The existing HTML and settings must survive.' );
	}
	add_filter( 'siteorigin_panels_portable_widget', $extension, 10, 2 );
	try {
		foreach ( $partial as $id ) {
			$expect( isset( Conversion::describe( $id )['choices']['refresh'] ) && $id === Conversion::run( $id, 'refresh', true ), 'Returning the provider should allow refresh again.' );
		}
	} finally {
		remove_filter( 'siteorigin_panels_portable_widget', $extension, 10 );
	}
	$link = is_callable( array( SavedCopies::class, 'url' ) ) ? esc_url( SavedCopies::url( $paired ) ) : '';
	$expect( false !== strpos( $html, esc_html( CopyReview::bundleNotice( 2 ) ) ) && ( $link ? false !== strpos( $html, $link ) : false === strpos( $html, 'sowb-copies' ) ), 'Offer a working link when the companion tool is available.' );
	$_GET = array( 'post' => (string) $paired );
	ob_start();
	Tools::screen();
	$review = ob_get_clean();
	$expect( false !== strpos( $review, esc_html( CopyReview::bundleNotice( 2 ) ) ) && ( $link ? false !== strpos( $review, $link ) : false === strpos( $review, 'sowb-copies' ) ), 'The conversion screen explains the separate edit on this page.' );
	ob_start();
	CopyTable::bundleLink( $blocked );
	$expect( ob_get_clean() === '', 'Omit links to a page the administrator cannot edit.' );
	wp_set_current_user( 0 );
	ob_start();
	CopyTable::bundleLink( $paired );
	$expect( ob_get_clean() === '', 'Do not offer an administration link to a visitor.' );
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
