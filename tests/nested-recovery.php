<?php
/** Only opt-in recovery may activate dormant children from pre-panels_info layouts. */
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Conversion;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\EditorCopy;
use SiteOrigin\Panels\Layout;
use SiteOrigin\Panels\NestedPlacement;
use SiteOrigin\Panels\Portable;
use SiteOrigin\Panels\Renderer;
use SiteOrigin\Panels\Widgets;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Run on a disposable WordPress installation as an administrator.' );
}
$checks  = 0;
$expect  = static function ( $ok, $message ) use ( &$checks ) {
	if ( is_wp_error( $ok ) ) {
		throw new RuntimeException( $message . ' ' . $ok->get_error_message() );
	}
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
$row     = static function ( ...$widgets ) {
	return array(
		'grids'      => array( array( 'cells' => 1 ) ),
		'grid_cells' => array(
			array(
				'grid'   => 0,
				'weight' => 1,
			),
		),
		'widgets'    => $widgets,
	);
};
$slot    = static function ( $key, $name = 'WP_Widget_Text' ) {
	return array(
		'class'     => $name,
		'grid'      => 0,
		'cell'      => 0,
		'widget_id' => $key,
	);
};
$wrap    = static function ( $layout, $key ) use ( $slot ) {
	return array(
		'panels_data' => $layout,
		'builder_id'  => $key,
		'panels_info' => $slot( $key, 'SiteOrigin_Panels_Widgets_Layout' ),
	);
};
$nested  = array(
	'info'  => $slot( 'first' ),
	'text'  => 'Harbour archive',
	'title' => 'Stranded ship',
);
$visible = array(
	'panels_info' => $slot( 'second' ),
	'text'        => 'Coastal walk',
	'info'        => array( 'group' => 'journeys' ),
);
$inside  = $row( $nested, $visible );
$root    = $row( $wrap( $inside, 'beach' ) );
$json    = $row( $wrap( wp_json_encode( wp_json_encode( $inside ) ), 'sand' ) );
$deep    = $row( $wrap( $json, 'dunes' ) );
$render  = static function ( $data ) {
	return Renderer::single()->render( wp_unique_id( 'harbour-' ), false, $data );
};

$expect( ! NestedPlacement::available( $inside ) && strpos( $render( $inside ), 'Harbour archive' ) !== false, 'Top-level legacy placements must remain visible.' );
$expect( ! NestedPlacement::available( $row( $visible + array( 'panels_data' => $inside ) ) ), 'An extension can own panels_data.' );
$expect( ! NestedPlacement::available( $row( $wrap( $row( array( 'panels_info' => $slot( 'real' ) ) + $nested ), 'both' ) ) ), 'Widget field named info cannot override active metadata.' );
$expect( strpos( $render( $row( $wrap( $row(), 'empty' ) ) ), 'widget_siteorigin-panels-builder' ) === false, 'An empty Layout Builder should have no wrapper.' );
// Widgets Bundle 1.x uses this runtime flag to share a child stylesheet across pages.
$seen  = array();
$watch = static function ( $instance ) use ( &$seen ) {
	$meta = $instance['panels_info'] ?? array();
	if ( isset( $meta['widget_id'] ) ) {
		$seen[ $meta['widget_id'] ][] = $meta['builder'] ?? null;
	}
	return $instance;
};
add_filter( 'siteorigin_panels_widget_instance', $watch );
try {
	$before = $deep;
	$render( $row( $visible ) );
	$render( $deep );
	$render( $row( $visible ) );
	$expect( ( $seen['second'] ?? array() ) === array( null, true, null ), 'Only the child instance should receive the builder flag.' );
	$expect( $seen['dunes'] === array( null ) && $seen['sand'] === array( true ), 'Keep the boundary when one Layout Builder contains another.' );
	$expect( ! isset( $seen['first'] ) && $deep === $before, 'Do not mark dormant children or change the stored source.' );
} finally {
	remove_filter( 'siteorigin_panels_widget_instance', $watch );
}
$encoded = $row( array( 'panels_info' => $slot( 'custom', 'Theme&#92;Example' ) ) );
$live    = NestedPlacement::display( $encoded )['widgets'][0]['panels_info'];
$expect( $live['class'] === 'Theme\\Example' && true === $live['builder'], 'Nested layout filters need the decoded class and builder marker.' );
$expect( $encoded === NestedPlacement::display( $encoded, true ), 'Keep runtime placement metadata out of portable copies.' );
foreach ( array( 'modern', 'legacy' ) as $mode ) {
	$force = static function () use ( $mode ) {
		return $mode;
	};
	add_filter( 'siteorigin_css_mode', $force );
	try {
		foreach ( array( $root, $json, $deep, EditorCopy::layout( $deep ) ) as $doc ) {
			$expect( NestedPlacement::available( $doc ), 'No recovery path for valid nested content.' );
			$copy = NestedPlacement::recover( $doc );
			$expect( ! NestedPlacement::available( $copy ) && NestedPlacement::recover( $copy ) === $copy, 'Recovery should be idempotent.' );
			foreach ( array( $render( $doc ), Portable::layout( $doc ) ) as $view ) {
				$expect( strpos( $view, 'Harbour archive' ) === false && strpos( $view, 'Stranded ship' ) === false && strpos( $view, 'Coastal walk' ) !== false, 'Reading a layout must leave previously hidden content alone.' );
			}
			foreach ( array( $render( $copy ), Portable::layout( $copy ) ) as $view ) {
				$expect( substr_count( $view, 'Harbour archive' ) === 1 && strpos( $view, 'Coastal walk' ) !== false, 'Recovered copy is incomplete.' );
			}
			$expect( Widgets::prepare( $doc, $doc ) === $doc, 'Untouched records changed.' );
		}
	} finally {
		remove_filter( 'siteorigin_css_mode', $force );
	}
}
$submitted               = $root;
$child                   = &$submitted['widgets'][0]['panels_data']['widgets'];
$child[0]['panels_info'] = $child[0]['info'];
unset( $child[0]['info'] );
$child[1]['text'] = 'Shoreline path';
unset( $child );
foreach ( array( false, true ) as $restrict ) {
	$edited = Widgets::prepare( $submitted, $root, $restrict );
	$expect( NestedPlacement::available( $edited ), 'Normalizing an old widget reactivated it.' );
	$expect( strpos( Portable::layout( $edited ), 'Shoreline path' ) !== false, 'Visible sibling edit was lost.' );
	$expect( strpos( $render( $edited ), 'Harbour archive' ) === false, 'Sibling edit published hidden content.' );
}
$widget = Widgets::registered( 'SiteOrigin_Panels_Widgets_Layout' );
$edited = $widget->update( Widgets::values( $submitted['widgets'][0] ), Widgets::values( $root['widgets'][0] ) );
$expect( NestedPlacement::available( $row( $wrap( $edited['panels_data'], 'sidebar' ) ) ), 'Widget screen promoted the archived record.' );
$identity = NestedPlacement::recover( $root )['widgets'][0]['panels_data']['widgets'];
$expect( $identity[0]['panels_info'] === $nested['info'] && $identity[1] === $visible, 'Recovery moved a sibling or changed its extension data.' );

$repeated = $inside;
$repeated['widgets'][1]['panels_info']['widget_id'] = 'first';
$modified                                       = $repeated;
$modified['widgets'][0]['info']['style']        = array( 'padding' => '3px' );
$modified['widgets'][1]['panels_info']['style'] = array( 'background' => 'invalid value' );
foreach ( array( false, true ) as $restrict ) {
	$doc   = Widgets::prepare( $row( $wrap( $modified, 'tide' ) ), $row( $wrap( $repeated, 'tide' ) ), $restrict );
	$items = $doc['widgets'][0]['panels_data']['widgets'];
	$expect( NestedPlacement::hidden( $items[0] ) && ! NestedPlacement::hidden( $items[1] ), 'A shared ID changed nested visibility.' );
	$expect( $items[0]['info']['style']['padding'] === '3px' && empty( $items[1]['panels_info']['style']['background'] ), 'A nested style skipped validation.' );
	$expect( strpos( $render( $doc ), 'Harbour archive' ) === false && strpos( $render( $doc ), 'Coastal walk' ) !== false, 'A repeated widget ID exposed the wrong child.' );
	$normalized                              = $modified;
	$normalized['widgets'][0]['panels_info'] = $normalized['widgets'][0]['info'];
	unset( $normalized['widgets'][0]['info'] );
	$normalized['widgets'][1]['text'] = 'Visible headland';
	$doc                              = Widgets::prepare( $row( $wrap( $normalized, 'tide' ) ), $row( $wrap( $repeated, 'tide' ) ), $restrict );
	$expect( NestedPlacement::available( $doc ), 'Converting old metadata reactivated a child sharing a sibling’s ID.' );
	foreach ( array( $render( $doc ), Portable::layout( $doc ) ) as $html ) {
		$expect( strpos( $html, 'Harbour archive' ) === false && strpos( $html, 'Visible headland' ) !== false, 'A normalized duplicate displayed hidden content or lost a visible edit.' );
	}
	$normalized['widgets'][0] = $repeated['widgets'][1];
	$doc                      = Widgets::prepare( $row( $wrap( $normalized, 'tide' ) ), $row( $wrap( $repeated, 'tide' ) ), $restrict );
	$expect( ! NestedPlacement::available( $doc ) && strpos( $render( $doc ), 'Coastal walk' ) !== false, 'A new instance inherited visibility from an unrelated occupant.' );
}

$ids         = array();
$block       = serialize_block( Blocks::block( $deep, array( 'builder_id' => 'beach' ) ) );
$paragraph   = "<!-- wp:paragraph  -->\n<p>Do not move this.</p>\n<!-- /wp:paragraph -->";
$unrelated   = '<!-- wp:siteorigin-panels/layout-block  ' . wp_json_encode( array( 'panelsData' => $row( $visible ) ) ) . ' /-->';
$before      = $unrelated . "\n\n" . $paragraph . "\n\n" . '<!-- wp:group --><div class="wp-block-group">';
$after       = '</div><!-- /wp:group -->' . "\n\n" . $paragraph;
$conditional = serialize_block( Blocks::block( $json, array( 'siteoriginPremium' => array( 'disable_logged_out' => true ) ) ) );
try {
	foreach ( array(
		'builder'     => 'Coastal walk',
		'block'       => $block,
		'mixed'       => $before . $block . $after,
		'conditional' => $conditional,
	) as $format => $body ) {
		$id = wp_insert_post(
			array(
				'post_type'     => 'post',
				'post_status'   => 'draft',
				'post_title'    => 'Harbour test ' . $format,
				'post_password' => 'harbour',
				'post_content'  => 'Coastal walk',
			),
			true
		);
		$expect( $id, 'Unable to create test source.' );
		$ids[] = $id;
		if ( $format === 'builder' ) {
			update_post_meta( $id, 'panels_data', wp_slash( $deep ) );
		} else {
			$expect( Blocks::storePrepared( $id, $body ), 'Cannot seed a block document.' );
		}
		$source = Documents::read( $id );
		$stamp  = get_post( $id )->post_modified_gmt;
		$plan   = Conversion::describe( $id );
		$expect( $plan, 'Cannot review test source.' );
		$expect( isset( $plan['choices']['nested'] ) && ! isset( $plan['choices']['portable'] ), 'Expected draft recovery and no flattening for ' . $format );
		$denied = Conversion::run( $id, 'nested', true );
		$expect( is_wp_error( $denied ) && $denied->get_error_code() === 'so_recover_draft', 'Original could be overwritten.' );
		$stale = Conversion::run( $id, 'nested', false, 'outdated' );
		$expect( is_wp_error( $stale ) && $stale->get_error_code() === 'so_conversion_stale', 'Stale recovery request was accepted.' );
		foreach ( array( 'refresh', 'block', 'builder' ) as $action ) {
			if ( ! isset( $plan['choices'][ $action ] ) ) {
				continue;
			}
			$copy = Conversion::run( $id, $action, false, $plan['token'] );
			$expect( $copy, 'Failed conversion to ' . $action );
			$ids[] = $copy;
			$expect( isset( Conversion::describe( $copy )['choices']['nested'] ), 'Ordinary conversion activated or lost hidden records.' );
			$expect( strpos( wp_strip_all_tags( get_post_field( 'post_content', $copy, 'raw' ) ), 'Harbour archive' ) === false, 'Static fallback revealed a record.' );
		}
		$draft = Conversion::run( $id, 'nested', false, $plan['token'] );
		$expect( $draft, 'Failed to create a recovery draft for ' . $format );
		$ids[] = $draft;
		$expect( $draft !== $id && get_post_status( $draft ) === 'draft' && get_post( $draft )->post_password === 'harbour', 'Draft lost the page protection.' );
		$expect( ! isset( Conversion::describe( $draft )['choices']['nested'] ), 'Draft still needs recovery.' );
		$raw = get_post_field( 'post_content', $draft, 'raw' );
		if ( $format === 'conditional' ) {
			$first = parse_blocks( $raw )[0];
			$expect( ! empty( $first['attrs']['siteoriginPremium']['disable_logged_out'] ) && $first['innerHTML'] === '', 'Draft lost its display rules.' );
			$expect( strpos( $render( $first['attrs']['panelsData'] ), 'Harbour archive' ) !== false, 'Conditional draft did not retain the restored data.' );
		} else {
			$expect( substr_count( wp_strip_all_tags( $raw ), 'Harbour archive' ) === 1 && strpos( $raw, 'Coastal walk' ) !== false, 'Incomplete fallback in draft.' );
			if ( $format === 'mixed' ) {
				$expect( strpos( $raw, $before ) === 0 && substr( $raw, -strlen( $after ) ) === $after, 'Mixed page siblings were serialized again.' );
			}
		}
		$expect( $source === Documents::read( $id ) && get_post( $id )->post_modified_gmt === $stamp && ! metadata_exists( 'post', $id, Documents::BACKUP ), 'Source or its history changed.' );
	}
} finally {
	foreach ( array_reverse( $ids ) as $id ) {
		wp_delete_post( $id, true );
	}
}
WP_CLI::success( $checks . ' checks for hidden widgets, surrounding edits, conversions and separate recovery drafts.' );
