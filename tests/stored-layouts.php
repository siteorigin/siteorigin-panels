<?php
/** Verify old encoded layout storage with active and absent widget providers. */
use SiteOrigin\Panels\Abilities;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Events;
use SiteOrigin\Panels\Layouts;
use SiteOrigin\Panels\MissingWidget;
use SiteOrigin\Panels\Portable;
use SiteOrigin\Panels\Renderer;
use SiteOrigin\Panels\Sources;
use SiteOrigin\Panels\Widgets;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Run as a local administrator on a disposable site.' );
}

$checks = 0;
$expect = static function ( $ok, $label ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	++$checks;
};
$create = static function () {
	return wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_status' => 'draft',
			'post_title'  => 'Paths along the harbour',
		)
	);
};
$id     = $create();
$target = $create();
$layout = array(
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
				'class'     => 'WP_Widget_Text',
				'widget_id' => 'harbour',
				'grid'      => 0,
				'cell'      => 0,
			),
			'text'        => 'Tide at noon',
			'extra'       => array( 'archive' => 'One\\Two\\Three' ),
		),
		array(
			'panels_info'  => array(
				'class'     => 'Unavailable_Chart_Widget',
				'widget_id' => 'chart',
				'grid'      => 0,
				'cell'      => 0,
			),
			'title'        => 'Internal chart label',
			'text'         => 'Draft legend',
			'content_text' => 'Unused series',
			'data'         => array(
				'path'  => 'île/水',
				'label' => 'High & low',
			),
		),
	),
);
$single = wp_json_encode( $layout, JSON_UNESCAPED_UNICODE );
$double = wp_json_encode( $single );
$events = Events::single();
$parent = (object) array( 'post_id' => $id );
$child  = (object) array( 'post_id' => $target );
try {
	$expect( $id && $target && $target !== $id, 'Create distinct disposable posts.' );
	$empty       = false;
	$placeholder = static function ( $html, $class, $args, $instance ) use ( &$empty ) {
		if ( $class !== 'Unavailable_Chart_Widget' ) {
			return $html;
		}
		$empty = $html === $args['before_widget'] . $args['after_widget'] && $instance['title'] === 'Internal chart label';
		return $args['before_widget'] . 'Chart temporarily unavailable' . $args['after_widget'];
	};
	add_filter( 'siteorigin_panels_missing_widget', $placeholder, 10, 4 );
	try {
		$view = Renderer::single()->render( $id, false, $layout );
		$expect( $empty && strpos( $view, 'Chart temporarily unavailable' ) !== false, 'A missing widget gives the original wrapper and settings to its provider.' );
	} finally {
		remove_filter( 'siteorigin_panels_missing_widget', $placeholder );
	}
	$public = Renderer::single()->render( $id, false, $layout );
	$copy   = Portable::layout( $layout );
	foreach ( array( $public, $copy ) as $body ) {
		$expect( strpos( $body, 'Tide at noon' ) !== false && ! preg_match( '/Internal chart label|Draft legend|Unused series/', $body ), 'Keep surrounding content without inventing a public fallback.' );
	}
	// The panel editor retains both inputs when the author changes modes.
	$panels = array(
		'SiteOrigin_Widget_Accordion_Widget'         => 'panels',
		'SiteOrigin_Widget_Tabs_Widget'              => 'tabs',
		'SiteOrigin_Widget_Anything_Carousel_Widget' => 'items',
	);
	foreach ( $panels as $class => $field ) {
		$selected = array(
			'content_type'   => 'layout',
			'content_text'   => 'Previous text',
			'content_layout' => $double,
		);
		$entries  = array(
			$selected,
			array(
				'content_type'   => 'text',
				'content_text'   => 'Selected text',
				'content_layout' => $layout,
			),
			array(
				'content_text'   => 'Original text',
				'content_layout' => $single,
			),
			array(
				'content_type' => 'layout',
				'title'        => 'Empty panel',
				'content_text' => 'Previous text',
			),
			array(
				'content_type'   => 'layout',
				'content_layout' => '{"grids":[',
				'content_text'   => 'Previous text',
			),
			array(
				'content_type'   => 'external',
				'content_layout' => $single,
				'content_text'   => 'Previous text',
			),
		);
		$data     = array( $field => $entries );
		$readable = MissingWidget::body( $class, $data, 0 );
		$expect( strpos( $readable, 'Previous text' ) === false, $class . ' revived the text of a different panel mode.' );
		$expect( substr_count( $readable, 'Tide at noon' ) === 1, $class . ' should include only the selected layout.' );
		$expect( strpos( $readable, 'Selected text' ) !== false && strpos( $readable, 'Original text' ) !== false && strpos( $readable, 'Empty panel' ) !== false, $class . ' lost surrounding editorial content.' );
		if ( ! function_exists( 'siteorigin_widgets_render_fallback' ) ) {
			$expect( Portable::widget( $class, $data ) === Portable::safe( $readable ), 'The public copy differs while the Bundle is off.' );
		}
	}
	$chart = static function ( $html, $class, $values ) {
		return $class === 'Unavailable_Chart_Widget' ? esc_html( $values['data']['label'] ) : $html;
	};
	add_filter( 'siteorigin_panels_portable_widget', $chart, 10, 3 );
	try {
		$expect( strpos( Portable::layout( $layout ), 'High &amp; low' ) !== false, 'A provider can identify the public caption explicitly.' );
	} finally {
		remove_filter( 'siteorigin_panels_portable_widget', $chart );
	}
	foreach ( array( $layout, $single, $double ) as $value ) {
		update_post_meta( $id, 'panels_data', wp_slash( $value ) );
		$expect( Editor::document( $id )['widgets'][0]['extra'] === $layout['widgets'][0]['extra'], 'The editor lost an extension value.' );
		$api = Layouts::single()->read_layouts( $id );
		$expect( $api['source'] === 'meta' && $api['layouts'][0]['panels_data']['widgets'][1]['data'] === $layout['widgets'][1]['data'], 'The API did not return structured data.' );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/siteorigin-panels/v1/layouts/' . $id ) );
		$expect( $response->get_status() === 200 && $response->get_data() === $api, 'The REST API interpreted a layout differently.' );
		$expect( get_post_meta( $id, 'panels_data', true ) === $value, 'Reading legacy metadata rewrote the page.' );
		$edit                      = $layout;
		$edit['grids'][0]['label'] = 'A renamed row';
		$prepared                  = Widgets::prepare( $edit, $value );
		$expect( $prepared['widgets'] === $layout['widgets'], 'A row-only edit changed the stored widgets.' );
		siteorigin_panels_jetpack_copy_post( get_post( $id ), $target );
		$expect( get_post_meta( $target, 'panels_data' ) === array( $value ), 'Jetpack copy changed the layout encoding.' );
		delete_post_meta( $target, 'panels_data' );
		$events->duplicate_copy_panels_data( $child, $parent );
		$expect( get_post_meta( $target, 'panels_data' ) === array( $value ), 'Events Manager copy changed the layout encoding.' );
		update_post_meta( $target, 'panels_data', wp_slash( $edit ) );
		$events->duplicate_copy_panels_data( $child, $parent );
		siteorigin_panels_jetpack_copy_post( $id, get_post( $target ) );
		$expect( get_post_meta( $target, 'panels_data' ) === array( $edit ), 'A second provider notification overwrote the edited draft.' );
		delete_post_meta( $target, 'panels_data' );
		$updated = Abilities::single()->layout_update(
			array(
				'post_id'     => $id,
				'panels_data' => $edit,
			)
		);
		$after   = get_post_meta( $id, 'panels_data', true );
		$expect( ! empty( $updated['updated'] ) && $after['grids'][0]['label'] === 'A renamed row', 'A metadata update did not rename the row.' );
		$expect( $after['widgets'][0]['extra'] === $layout['widgets'][0]['extra'] && $after['widgets'][1]['data'] === $layout['widgets'][1]['data'], 'A metadata update lost unchanged extension settings.' );
	}
	$broken = '{"grids":[';
	update_post_meta( $id, 'panels_data', $broken );
	$refused = Abilities::single()->layout_update(
		array(
			'post_id'     => $id,
			'panels_data' => $layout,
		)
	);
	$expect( empty( $refused['updated'] ) && get_post_meta( $id, 'panels_data', true ) === $broken, 'An unreadable existing layout was mistaken for a new page.' );
	Sources::duplicate( $id, $target );
	$expect( ! metadata_exists( 'post', $target, 'panels_data' ), 'The duplicate inherited a truncated layout.' );
} finally {
	foreach ( array( $id, $target ) as $page ) {
		if ( $page ) {
			wp_delete_post( $page, true );
		}
	}
}
WP_CLI::success( "$checks stored layout checks passed." );
