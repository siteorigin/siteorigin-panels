<?php
/** Visibility settings belong to the editable layout, never to a shared copy of hidden content. */
use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\Audience;
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Conversion;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\Excerpts;
use SiteOrigin\Panels\Layout;
use SiteOrigin\Panels\Mirror;
use SiteOrigin\Panels\Plugin;
use SiteOrigin\Panels\Portable;
use SiteOrigin\Panels\Routes;
use SiteOrigin\Panels\Seo;
use SiteOrigin\Panels\Settings;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! current_user_can( 'manage_options' ) || ! in_array( wp_get_environment_type(), array( 'development', 'local' ), true ) ) {
	throw new RuntimeException( 'Run on an isolated WordPress test site as an administrator.' );
}
$checks = 0;
$expect = static function ( $ok, $message ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
$config = static function ( $data ) {
	$data['copy-content'] = true;
	$data['post-types']   = array( 'page', 'post' );
	return $data;
};
add_filter( 'siteorigin_panels_settings', $config );
Settings::single()->clear_cache();
$owner                          = get_current_user_id();
$prior                          = $GLOBALS['post'] ?? null;
$created                        = array();
$create                         = static function ( $content = '' ) use ( &$created ) {
	$id = wp_insert_post(
		wp_slash(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Tide tables',
				'post_content' => $content,
			)
		),
		true
	);
	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( $id->get_error_message() );
	}
	$created[] = $id;
	return $id;
};
$member                         = array( 'disable_logged_out' => true );
$period                         = array( 'toggle_date_from' => '2099-05-10' );
$roles                          = array(
	'toggle_user_role' => array(
		'state' => 1,
		'roles' => array( 'editor' ),
	),
);
$widget                         = static function ( $text, $grid = 0, $column = 0, $style = array() ) {
	return array(
		'text'        => $text,
		'panels_info' => array(
			'class' => 'WP_Widget_Text',
			'grid'  => $grid,
			'cell'  => $column,
			'style' => $style,
		),
	);
};
$basic                          = array(
	'grids'      => array( array( 'cells' => 1 ) ),
	'grid_cells' => array(
		array(
			'grid'   => 0,
			'weight' => 1,
		),
	),
	'widgets'    => array( $widget( 'The public footpath' ) ),
);
$doc                            = $basic;
$doc['grids'][0]['cells']       = 2;
$doc['grid_cells'][0]['weight'] = 0.5;
$doc['grid_cells'][]            = array(
	'grid'   => 0,
	'weight' => 0.5,
	'style'  => $member,
);
$doc['grids'][]                 = array(
	'cells' => 1,
	'style' => $member,
);
$doc['grid_cells'][]            = array(
	'grid'   => 1,
	'weight' => 1,
);
$doc['widgets'][]               = $widget( 'Restricted column', 0, 1 );
$doc['widgets'][]               = $widget( 'Restricted row', 1 );
$doc['widgets'][]               = $widget( 'Restricted widget <img src="https://example.org/conditional.jpg">', 0, 0, $member );
$doc['widgets'][]               = $widget( 'Tides [toggle_visibility logged="in"]Restricted dates[/toggle_visibility] and waves' );
$doc['widgets'][]               = $widget( 'Small screens', 0, 0, array( 'disable_desktop' => 1 ) );
$nested                         = $basic;
$nested['widgets'][]            = $widget( 'Restricted nested', 0, 0, $period );
$doc['widgets'][]               = array(
	'panels_data' => wp_json_encode( $nested ),
	'panels_info' => array(
		'class' => 'SiteOrigin_Panels_Widgets_Layout',
		'grid'  => 0,
		'cell'  => 0,
	),
);
$assertCopy                     = static function ( $out, $kind ) use ( $expect ) {
	$expect( strpos( $out, 'Restricted' ) === false && strpos( $out, 'conditional.jpg' ) === false && strpos( $out, 'toggle_visibility' ) === false, $kind . ' contained conditional text, media, or a shortcode.' );
	$expect( strpos( $out, 'The public footpath' ) !== false && strpos( $out, 'Small screens' ) !== false, $kind . ' lost public or device-only text.' );
};
$child                          = static function ( $body ) {
	return parse_blocks( $body )[0]['innerBlocks'][0]['innerBlocks'][0];
};
$wrap                           = static function ( $block, $hidden ) {
	$attrs = $hidden ? ' {"siteoriginPremium":{"disable_logged_out":true}}' : '';
	return '<!-- wp:group' . $attrs . ' --><div><!-- wp:group --><section>' . $block . '</section><!-- /wp:group --><!-- wp:paragraph --><p>A core sibling</p><!-- /wp:paragraph --></div><!-- /wp:group -->';
};
try {
	foreach ( array(
		$member,
		$roles,
		$period,
		array( 'disable_logged_in' => '1' ),
		array( 'disable_widget' => true ),
		array( 'disable_row' => true ),
		array( 'toggle_scheduling_toggle_date_to' => '2025-11-02' ),
		array( 'toggle_scheduling' => (object) $period ),
		array(
			'toggle_scheduling'                  => array(),
			'toggle_scheduling_toggle_date_from' => '2099-01-01',
		),
		array( 'toggle_scheduling' => array() ) + $period,
		array(
			'toggle_scheduling' => array( 'state' => true ),
			'toggle_date_to'    => '2008-01-15',
		),
		array( 'toggle_scheduling' => array( 'enabled' => null ) ) + $period,
		array(
			'toggle_user_role'       => 1,
			'toggle_user_role_roles' => array( 'reader' ),
		),
	) as $rule ) {
		$expect( Audience::conditional( $rule ), 'Conditional rule not recognized.' );
	}
	foreach ( array( null, false, 'off', '', '0', array(), 'no', 0, 'false' ) as $off ) {
		$expect( ! Audience::conditional( array( 'disable_widget' => $off ) ), 'An explicit off state hid an item.' );
	}
	foreach ( array(
		array( 'disable_mobile' => 1 ),
		array( 'toggle_time_from' => '10:00' ),
		array(
			'toggle_user_role'       => 0,
			'toggle_user_role_roles' => array( 'editor' ),
		),
		array( 'toggle_scheduling' => false ) + $period,
		array(
			'toggle_scheduling' => array(),
			'toggle_time_from'  => '09:15',
		),
		array(
			'toggle_scheduling'                => array( 'state' => 'off' ),
			'toggle_scheduling_toggle_date_to' => '2008-01-15',
		),
		array(
			'toggle_scheduling'                  => $period,
			'toggle_scheduling_toggle_date_from' => '',
		),
		array(
			'toggle_user_role'       => array(),
			'toggle_user_role_roles' => array( 'editor' ),
		),
		array( 'toggle_scheduling' => array( 'enabled' => 'no' ) + $period ),
		array(
			'toggle_user_role' => array(
				'state' => 'off',
				'roles' => array( 'reader' ),
			),
		),
	) as $rule ) {
		$expect( ! Audience::conditional( $rule ), 'An inactive or device-specific rule hid an item.' );
	}
	$expect( Audience::text( 'L[toggle_visibility]one[toggle_visibility]two[/toggle_visibility]three[/toggle_visibility]R' ) === 'LR', 'Nested wrappers lost neighboring text.' );
	$expect( Audience::text( 'L[toggle_visibility /]R[toggle_visibility]unfinished' ) === 'LR', 'Self-closing or incomplete wrapper mishandled.' );
	$expect( Audience::text( 'L[[toggle_visibility]]R' ) === 'L[[toggle_visibility]]R', 'Literal markup was lost.' );
	$expect( Audience::contains( $doc ) && ! Audience::contains( $basic ), 'The conversion review failed to spot a rule.' );
	$source = serialize( $doc );
	$copy   = Portable::layout( $doc );
	$assertCopy( $copy, 'Static copy' );
	foreach ( array( 'toggle_date_from', 'toggle_scheduling_toggle_date_to' ) as $field ) {
		$scheduled              = $basic;
		$scheduled['widgets'][] = $widget(
			'Reserved for the event',
			0,
			0,
			array(
				'toggle_scheduling' => array(),
				$field              => '2099-01-01',
			)
		);
		$expect( Audience::contains( $scheduled ), 'Conversion did not recognize a date next to an empty switch group.' );
		$export = Portable::layout( $scheduled );
		$expect( strpos( $export, 'Reserved' ) === false && strpos( $export, 'public footpath' ) !== false, 'A shareable copy retained a date-limited widget or lost its public neighbor.' );
		$scheduled['widgets'][1]['panels_info']['style']['toggle_scheduling'] = array( 'enabled' => false );
		$expect( strpos( Portable::layout( $scheduled ), 'Reserved' ) !== false, 'A disabled schedule hid a public widget.' );
	}
	$expect( serialize( $doc ) === $source && substr_count( $copy, 'The public footpath' ) === 2, 'Static copy mutated the source or skipped a nested neighbor.' );
	$expect( strpos( $copy, 'Tides ' ) !== false && strpos( $copy, ' and waves' ) !== false, 'Text around a conditional shortcode was lost.' );
	$editorCopy = Portable::widget( 'SiteOrigin_Widget_Editor_Widget', array( 'text' => 'West[toggle_visibility]Midpoint[/toggle_visibility]East' ) );
	$expect( strpos( $editorCopy, 'WestEast' ) !== false && strpos( $editorCopy, 'Midpoint' ) === false, 'Bundle Editor lost text on either side of a conditional range.' );
	$markup = Portable::widget( 'WP_Widget_Block', array( 'content' => $wrap( '<p>Restricted group</p>', true ) . '<p>After group</p>' ) );
	$expect( strpos( $markup, 'Restricted' ) === false && strpos( $markup, 'After group' ) !== false, 'Block widget mirrored a conditional Group.' );
	$legacy                       = $basic;
	$legacy['widgets'][0]['info'] = $legacy['widgets'][0]['panels_info'];
	unset( $legacy['widgets'][0]['panels_info'] );
	$legacy['widgets'][0]['info']['style'] = $roles;
	$expect( Portable::layout( $legacy ) === '', 'Old widget info was ignored.' );
	$protected = Blocks::block( $basic, array( 'siteoriginPremium' => $member ) );
	$expect( $protected['innerHTML'] === '' && $protected['attrs']['contentPreview'] === '' && $protected['attrs']['panelsData'] === $basic, 'Conditional block failed to retain just the edit source.' );
	$block   = serialize_block( Blocks::block( $basic ) );
	$old     = $wrap( $block, false );
	$off     = $wrap( $block, true );
	$updates = 0;
	$observe = static function ( $values ) use ( &$updates ) {
		++$updates;
		return $values;
	};
	add_filter( 'widget_update_callback', $observe );
	try {
		$stripped = Blocks::sanitizeContent( $off, $old );
		$expect( $child( $stripped )['innerHTML'] === '' && $child( $stripped )['attrs']['panelsData'] === $basic, 'Parent-only change left a static copy.' );
		$reopened = $wrap( serialize_block( $child( $stripped ) ), false );
		$expect( Blocks::sanitizeContent( $reopened, $stripped ) === $old, 'Parent-only change failed to restore portable content.' );
		$expect( $updates === 0, 'A parent-only change re-ran widget updates.' );
	} finally {
		remove_filter( 'widget_update_callback', $observe );
	}
	$expect( isset( WP_Block_Type_Registry::get_instance()->get_registered( 'core/group' )->attributes['siteoriginPremium'] ), 'Group schema does not retain visibility settings.' );
	$page  = $create( $off . '<!-- wp:paragraph --><p>Public sibling</p><!-- /wp:paragraph -->' );
	$saved = get_post( $page );
	$expect( $child( $saved->post_content )['innerHTML'] === '', 'A WordPress write restored conditional HTML.' );
	$indexed = Seo::analysis( '', $saved );
	$expect( strpos( $indexed, 'public footpath' ) === false && strpos( $indexed, 'core sibling' ) === false && strpos( $indexed, 'Public sibling' ) !== false, 'SEO must preserve a paragraph outside the Group and omit the one inside it.' );
	$expect( Excerpts::forPost( '', $saved ) === '', 'Excerpt extracted conditional content from a Group.' );
	wp_set_current_user( 0 );
	$view = do_blocks( $saved->post_content . '<!-- wp:paragraph --><p>Outside the group</p><!-- /wp:paragraph -->' );
	$expect( strpos( $view, 'public footpath' ) === false, 'A logged-out reader saw the conditional layout.' );
	$expect( strpos( $view, 'Outside the group' ) !== false, 'The rule affected a sibling outside its Group.' );
	if ( ! has_filter( 'siteorigin_premium_block_visible' ) ) {
		$expect( strpos( $view, 'core sibling' ) === false && strpos( $view, 'Public sibling' ) !== false, 'A dormant provider must not separate the native paragraph from its enclosing rule.' );
		$expect( strpos( do_blocks( $old ), 'public footpath' ) !== false, 'Ancestor state crossed renders.' );
	}
	if ( ! Audience::provider() ) {
		$assertCopy( Plugin::renderer()->render( 'coast', false, $doc ), 'Live rendering with no provider' );
	}
	wp_set_current_user( $owner );
	$classic = $create();
	update_post_meta( $classic, 'panels_data', wp_slash( $doc ) );
	$GLOBALS['post'] = get_post( $classic );
	$assertCopy( Seo::analysis( '', $classic ), 'SEO analysis' );
	$assertCopy( Seo::media( '', $classic ), 'Sitemap HTML' );
	$assertCopy( Excerpts::forPost( '', get_post( $classic ) ), 'Excerpt' );
	$plan = Conversion::describe( $classic );
	$expect( ! isset( $plan['choices']['portable'] ) && isset( $plan['choices']['block'] ), 'Conversion offered to flatten conditional data.' );
	$conditional = $create( serialize_block( $protected ) );
	$plan        = Conversion::describe( $conditional );
	$expect( isset( $plan['choices']['refresh'] ) && ! isset( $plan['choices']['builder'] ) && ! isset( $plan['choices']['portable'] ), 'Block-level conditions would be lost in conversion.' );
	$native = require __DIR__ . '/access/native.php';
	$native( $basic, $create, $expect );
	// A stored rule still controls shared copies across companion updates.
		$sample = $create();
	foreach ( array( 'page', 'content' ) as $target ) {
		$show = array(
			'target' => $target,
			'status' => 'show',
		);
		foreach ( array(
			array( 'advanced' => 'unknown' ),
			array( 'advanced' => (object) array( 'key' => 4 ) ),
			array( 'advanced' => array( 'user_roles' => 'author' ) ),
			array( 'advanced' => array( 'user_roles' => array( 'roles' => array() ) ) ),
			array( 'advanced' => array( 'scheduling' => 'pending' ) ),
			array( 'advanced' => array( 'scheduling' => (object) array( 'key' => 2 ) ) ),
			array( 'toggle_user_roles_data' => 'author' ),
			array( 'toggle_user_roles_data' => array( 'roles' => 'author' ) ),
			array( 'toggle_scheduling_data' => 'pending' ),
			array( 'toggle_scheduling_data' => (object) array( 'field' => 'date' ) ),
		) as $item ) {
			$meta = array( 'toggle_visibility' => $show + $item );
			update_post_meta( $sample, 'siteorigin_premium_meta', wp_slash( $meta ) );
			$expect( Audience::document( $sample ), 'A stored restriction was treated as cleared.' );
			$expect( serialize( get_post_meta( $sample, 'siteorigin_premium_meta', true ) ) === serialize( $meta ), 'Reading a saved rule modified it.' );
		}
		foreach ( array( null, false, '', array() ) as $empty ) {
			foreach ( array( 'advanced', 'toggle_user_roles_data', 'toggle_scheduling_data' ) as $group ) {
				update_post_meta( $sample, 'siteorigin_premium_meta', array( 'toggle_visibility' => $show + array( $group => $empty ) ) );
				$expect( ! Audience::document( $sample ), 'An empty group hid an unrestricted document.' );
			}
		}
	}
		$unknown = array(
			'target'   => 'page',
			'action'   => 'show',
			'advanced' => array( 'scheduling' => 'unreadable' ),
		);
		update_post_meta( $sample, 'siteorigin_premium_meta', array( 'toggle_visibility' => $unknown ) );
		$written = Documents::write( $sample, $basic, new Mirror( $basic ) );
		$expect( $written === $sample && get_post( $sample )->post_content === '' && get_post_meta( $sample, 'panels_data', true ) === $basic, 'An unreadable schedule exposed its content or lost the layout.' );
		$unknown['target'] = 'none';
		update_post_meta( $sample, 'siteorigin_premium_meta', array( 'toggle_visibility' => $unknown ) );
		$expect( ! Audience::document( $sample ), 'An inactive rule hid public content.' );
		$id   = $create();
		$rule = array(
			'target' => 'content',
			'action' => 'disable_logged_out',
		);
		update_post_meta( $id, 'siteorigin_premium_meta', array( 'toggle_visibility' => $rule ) );
		$expect( Audience::document( $id ), 'The document rule was missed.' );
		$result = Documents::write( $id, $basic, new Mirror( $basic ) );
		$expect( $result === $id && get_post( $id )->post_content === '' && get_post_meta( $id, 'panels_data', true ) === $basic, 'Classic document rule altered the source or left a portable copy.' );
		$expect( Seo::media( 'Previous value', $id ) === '' && Excerpts::forPost( '', get_post( $id ) ) === '', 'Document-level policy ignored by an indexer.' );
		$analysis = Routes::analysis(
			array(
				'postId'  => $id,
				'layouts' => array( $basic, $basic ),
			)
		);
	$preview      = Routes::preview(
		array(
			'postId'     => $id,
			'panelsData' => $basic,
		)
	);
	$expect( $analysis->get_data()['items'] === array( '', '' ), 'SEO analysis did not withhold both restricted layouts.' );
	$expect( $preview['contentPreview'] === '' && strpos( $preview['html'], 'public footpath' ) !== false, 'An editor needs the document preview while the HTML copy stays empty.' );
	$expect( Blocks::visibility( 'Written by the author', $id, true ) === 'Written by the author', 'Unrecognized source content was overwritten.' );
	$expect( Blocks::visibility( Portable::layout( $basic ), $id, true ) === '', 'Existing mirror survived an independent visibility edit.' );
	$draft = Conversion::run( $id, 'block' );
	if ( is_int( $draft ) ) {
		$created[] = $draft;
	}
	$expect( is_int( $draft ) && Audience::document( $draft ) && parse_blocks( get_post( $draft )->post_content )[0]['innerHTML'] === '', 'A draft did not inherit the document visibility rule.' );
	$expect( ! isset( Conversion::describe( $id )['choices']['portable'] ), 'Document-level rules allowed a static conversion.' );
	$previous = Conversion::describe( $id )['token'];
	update_post_meta( $id, 'siteorigin_premium_meta', array( 'toggle_visibility' => array( 'target' => 'none' ) ) );
	$expect( ! Audience::document( $id ) && Conversion::describe( $id )['token'] !== $previous, 'A new visibility rule did not invalidate the conversion review.' );
	$expect( Blocks::visibility( '', $id, false ) === Portable::layout( $basic ), 'Clearing the rule failed to rebuild the classic copy.' );
	$expect( $child( Blocks::visibility( $old, $page, true ) )['innerHTML'] === '', 'Document rule failed to refresh nested blocks.' );
	$expect( Blocks::visibility( $old, $page, false ) === $old, 'Refreshing public content changed unrelated markup.' );
} finally {
	wp_set_current_user( $owner );
	$GLOBALS['post'] = $prior;
	foreach ( array_reverse( $created ) as $id ) {
		wp_delete_post( $id, true );
	}
	remove_filter( 'siteorigin_panels_settings', $config );
	Settings::single()->clear_cache();
}
WP_CLI::success( "$checks audience checks passed." );
