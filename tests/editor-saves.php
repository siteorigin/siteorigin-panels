<?php
/**
 * Exercise both generations of the page editor against a disposable WordPress site.
 */
use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Conversion;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Layout;
use SiteOrigin\Panels\Layouts;
use SiteOrigin\Panels\Routes;
use SiteOrigin\Panels\Settings;
use SiteOrigin\Panels\StyleFields;
use SiteOrigin\Panels\Widgets;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'This test requires an administrator on a local WordPress site.' );
}

class Panels_Test_Saved_Note extends WP_Widget {
	public $calls    = 0;
	public $previous = array();

	public function __construct() {
		parent::__construct( 'so-note', 'Saved note' );
	}

	public function update( $new_instance, $old_instance ) {
		++$this->calls;
		$this->previous[]      = $old_instance;
		$new_instance['text'] .= '!';
		return $new_instance;
	}

	public function widget( $args, $instance ) {
		echo $args['before_widget'], esc_html( $instance['text'] ), $args['after_widget'];
	}
}

$checks = 0;
$expect = static function ( $test, $reason ) use ( &$checks ) {
	if ( ! $test ) {
		throw new RuntimeException( $reason );
	}
	++$checks;
};
$widget = new Panels_Test_Saved_Note();
register_widget( $widget );
$doc      = array(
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
				'grid'  => 0,
				'cell'  => 0,
				'class' => get_class( $widget ),
				'raw'   => true,
			),
			'text'        => 'Cape trail',
		),
	),
);
$previous = $_POST;
$id       = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_status' => 'draft',
		'post_title'  => 'Saved note',
	)
);
$admin    = Admin::single();
try {
	$expect( Admin::decode_panels_data( 'false' ) === array( 'widgets' => array() ) + Layout::emptyLayout(), 'Only the old explicit revert signal means an empty document' );
	$expect( Admin::decode_panels_data( 'null' ) === null && Admin::decode_panels_data( false ) === null, 'No implicit revert' );
	$expect( Admin::decode_panels_data( wp_json_encode( $doc ) ) === $doc, 'Classic form decoder retains widget metadata' );

	$preview               = new WP_REST_Request( 'POST', '/' . Routes::API . '/preview' );
	$preview['postId']     = $id;
	$preview['panelsData'] = $doc;
	$result                = rest_do_request( $preview );
	$expect( $result->get_status() === 200 && strpos( $result->get_data()['html'], 'Cape trail' ) !== false, 'Preview can display the submitted settings' );
	$expect( ! $widget->calls && get_post_meta( $id, 'panels_data', true ) === '', 'Preview has no widget update or document write' );

	$seen    = array();
	$filter  = static function ( $data, $post, $target ) use ( &$seen ) {
		$seen[]                    = array( $target, $post->ID, $data['widgets'][0]['text'] );
		$data['grids'][0]['label'] = 'Edited';
		return $data;
	};
	$capture = static function ( $data, $post, $target ) use ( &$seen ) {
		$seen[] = array( $target, $post->ID, $data['grids'][0]['label'] );
	};
	add_filter( 'siteorigin_panels_ai_layout_pre_save', $filter, 10, 3 );
	add_action( 'siteorigin_panels_ai_layout_saved_pre', $capture, 10, 3 );
	$observed = array();
	$index    = static function ( $saved ) use ( $id, &$observed ) {
		if ( $saved === $id ) {
			$observed[] = Documents::read( $id );
		}
	};
	add_action( 'save_post', $index, 11 );
	$_POST = array(
		'_sopanels_nonce' => wp_create_nonce( 'save' ),
		'post_ID'         => (string) $id,
		'panels_data'     => wp_slash( wp_json_encode( $doc ) ),
	);
	wp_update_post(
		array(
			'ID'           => $id,
			'post_content' => 'From the hidden editor',
		)
	);
	remove_filter( 'siteorigin_panels_ai_layout_pre_save', $filter, 10 );
	remove_action( 'siteorigin_panels_ai_layout_saved_pre', $capture, 10 );
	remove_action( 'save_post', $index, 11 );
	$stored = Documents::read( $id );
	$expect( $observed && array_unique( $observed, SORT_REGULAR ) === array( $stored ), 'A save_post listener saw an outdated layout or copy.' );
	$expect( $seen === array( array( $id, $id, 'Cape trail!' ), array( $id, $id, 'Edited' ) ), 'Hooks receive canonical widget values, post object and ID in order' );
	$expect( $widget->calls === 1 && $stored['layout']['widgets'][0]['text'] === 'Cape trail!', 'A row filter does not run a widget update twice' );
	$expect( strpos( $stored['content'], 'Cape trail!' ) !== false, 'Classic form refreshes the portable body' );
	$broken            = $doc;
	$broken['widgets'] = array( 2 => $doc['widgets'][0] );
	foreach ( array( 'null', '{}', '{', '[]', '""', wp_json_encode( $broken ), array( 'confused' ) ) as $raw ) {
		$_POST['panels_data'] = wp_slash( $raw );
		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => 'Stale',
			)
		);
		$expect( Documents::read( $id ) === $stored, 'Incomplete input cannot replace either document' );
	}
	$_POST['panels_data'] = 'false';
	$_POST['post_ID']     = (string) ( $id + 1 );
	$admin->save_post( $id );
	$expect( Documents::read( $id ) === $stored, 'Old editor nonce must match this form and post' );
	$_POST['post_ID'] = (string) $id;
	wp_update_post(
		array(
			'ID'           => $id,
			'post_content' => '<p>Handmade</p>',
		)
	);
	$_POST    = array();
	$reverted = Documents::read( $id );
	$expect( $reverted['layout'] === '' && $reverted['content'] === '<p>Handmade</p>', 'Revert returns to the authored body' );
	$expect( ! is_wp_error( Documents::restore( $id ) ) && Documents::read( $id ) === $stored, 'Revert keeps a complete recovery snapshot' );

	$mark = static function ( $doc ) {
		$doc['widgets'][0]['cpt_widget_edited'] = true;
		return $doc;
	};
	add_filter( 'siteorigin_panels_data_pre_save', $mark );
	$edited = $admin->save( $id, $stored['layout'] );
	remove_filter( 'siteorigin_panels_data_pre_save', $mark );
	$expect( $edited['widgets'][0]['cpt_widget_edited'] === true && $widget->calls === 1, 'Flagging a template edit preserves already validated options' );
	$text    = array(
		'title'             => 'Notes',
		'text'              => 'New value',
		'filter'            => true,
		'cpt_widget_edited' => false,
	);
	$updated = Widgets::update( 'WP_Widget_Text', $text, array(), false );
	$expect( $updated['cpt_widget_edited'] === false && $updated['text'] === $text['text'], 'Core text update keeps the template marker even when it is false' );
	$map = static function ( $options ) {
		if ( post_type_exists( 'so_trail_test' ) ) {
			$options['post-types'][] = 'so_trail_test';
		}
		return $options;
	};
	add_filter( 'siteorigin_panels_settings', $map );
	$settings = Settings::single();
	$settings->get();
	register_post_type( 'so_trail_test', array( 'show_ui' => true ) );
	$expect( in_array( 'so_trail_test', $settings->types(), true ), 'Late post type registration refreshes the post type list' );
	unregister_post_type( 'so_trail_test' );
	$expect( ! in_array( 'so_trail_test', $settings->get( 'post-types' ), true ), 'Unregistration clears cached post types' );
	remove_filter( 'siteorigin_panels_settings', $map );

	delete_post_meta( $id, 'panels_data' );
	$encoded = get_comment_delimited_block_content( Editor::BLOCK, array( 'panelsData' => wp_json_encode( $doc ) ), '' );
	$expect( strpos( do_blocks( $encoded ), 'Cape trail' ) !== false, 'Imported JSON-valued block renders before it is edited' );
	$expect( $widget->calls === 1, 'Reading the imported document does not update it' );
	$parsed = parse_blocks( $encoded )[0];
	$expect( Blocks::normalize( $parsed )['attrs']['panelsData'] === $doc, 'Importer JSON decodes at the block boundary' );
	wp_update_post(
		wp_slash(
			array(
				'ID'           => $id,
				'post_content' => $encoded,
			)
		)
	);
	$imported = Documents::read( $id )['content'];
	$data     = parse_blocks( $imported )[0]['attrs']['panelsData'];
	$expect( is_array( $data ) && $data['widgets'][0]['text'] === 'Cape trail!', 'Imported settings normalize to the native Gutenberg schema on write' );
	$expect( $widget->calls === 2, 'One widget update per write, including imports' );
	$expect( Conversion::describe( $id )['layout'] === $data, 'The conversion tool reads the same imported settings' );
	$expect( Layouts::single()->read_layouts( $id )['layouts'][0]['panels_data']['widgets'][0]['text'] === 'Cape trail!', 'The layout API reads the imported settings' );
	wp_update_post(
		wp_slash(
			array(
				'ID'           => $id,
				'post_content' => $imported,
			)
		)
	);
	$expect( $widget->calls === 2, 'Saving an unchanged block is idempotent' );
	$one = $doc['widgets'][0];
	unset( $one['panels_info']['raw'] );
	$one['panels_info']['widget_id'] = 'alpha';
	$two                             = $one;
	$two['panels_info']['widget_id'] = 'beta';
	$two['panels_info']['raw']       = false;
	$two['text']                     = 'Table Mountain';
	$previousRows                    = array( $one, $two );
	$read                            = $admin->process_raw_widgets( $previousRows, array(), false, false, true );
	$expect( $widget->calls === 2 && ! isset( $read[1]['panels_info']['raw'] ), 'A structural read modified a widget or kept a transient flag.' );
	$moved = siteorigin_panels_process_raw_widgets( array( $two, $one ), $previousRows );
	$expect( $widget->calls === 4 && $moved[0]['text'] === 'Table Mountain!' && $moved[1]['text'] === 'Cape trail!', 'Both widgets must receive one update even without an editor hint.' );
	$expect( array_column( array_slice( $widget->previous, -2 ), 'text' ) === array( 'Table Mountain', 'Cape trail' ), 'A moved widget inherited its neighbor’s options.' );
	$admin->process_raw_widgets( array( $one ), array( $one, $one ) );
	$expect( end( $widget->previous ) === array(), 'A duplicate widget ID selected an arbitrary baseline.' );
	// Some old layout files repeat one widget_id across many distinct
	// instances. This provider makes every unexpected update visible.
	$duplicates                                    = $doc;
	$duplicates['widgets']                         = array( $one, $one );
	$duplicates['widgets'][1]['text']              = 'Light station';
	$duplicates['widgets'][1]['panels_info']['id'] = 1;
	$changed                                       = $duplicates;
	$changed['widgets'][0]['text']                 = 'Clifftop';
	$count = $widget->calls;
	$next  = Widgets::prepare( $changed, $duplicates );
	$expect( $next['widgets'][0]['text'] === 'Clifftop!' && $widget->previous[ $count ] === array(), 'An edit to a repeated ID was skipped or inherited another instance.' );
	if ( current_user_can( 'unfiltered_html' ) ) {
		$expect( $widget->calls === $count + 1 && $next['widgets'][1] === $duplicates['widgets'][1], 'An untouched sibling with a repeated ID ran through update again.' );
		$styled                                       = $duplicates;
		$styled['widgets'][1]['panels_info']['style'] = array(
			'padding'    => '2px',
			'background' => 'invalid value',
		);
		$next = StyleFields::forSave( Widgets::prepare( $styled, $duplicates ) );
		$expect( $widget->calls === $count + 1 && $next['widgets'][1]['text'] === 'Light station', 'A style migration updated a duplicate widget.' );
		$style = $next['widgets'][1]['panels_info']['style'];
		$expect( $style['padding'] === '2px' && empty( $style['background'] ), 'A duplicate bypassed the widget style sanitizer.' );
		foreach ( array(
			'id'         => 2,
			'raw'        => true,
			'label'      => 'Other',
			'cell_index' => 4,
		) as $key => $value ) {
			$edited                                      = $styled;
			$edited['widgets'][1]['panels_info'][ $key ] = $value;
			$next                                        = Widgets::prepare( $edited, $duplicates );
			$expect( $next['widgets'][1]['text'] === 'Light station!' && end( $widget->previous ) === array(), 'Ignored a change to ' . $key . ' on a duplicate widget.' );
		}
	} else {
		$expect( $widget->calls === $count + 2, 'A restricted user skipped duplicate validation.' );
	}
	$reordered            = $duplicates;
	$reordered['widgets'] = array_reverse( $duplicates['widgets'] );
	$count                = $widget->calls;
	$next                 = Widgets::prepare( $reordered, $duplicates );
	$expect( $widget->calls === $count + 2 && array_column( $next['widgets'], 'text' ) === array( 'Light station!', 'Cape trail!' ), 'A moved duplicate matched a different slot.' );
	$next = Widgets::prepare( $duplicates, null, false, 0, array(), null, $duplicates );
	$expect( $widget->calls === $count + 4 && $next['widgets'][1]['text'] === 'Light station!', 'A cloned block treated its key-order source as a previous save.' );
	$next = Widgets::prepare( $duplicates, $duplicates, true );
	$expect( $widget->calls === $count + 6 && $next['widgets'][1]['text'] === 'Light station!', 'A restricted save skipped required validation.' );
	$expect( ! array_filter( array_slice( $widget->previous, $count ) ), 'An ambiguous ID reused previous settings during validation.' );
	$one['panels_info']['class'] = 'Trail\Sample';
	$escaped                     = $admin->process_raw_widgets( array( $one ), array(), true );
	$expect( $escaped[0]['panels_info']['class'] === 'Trail\\\\Sample', 'A namespaced import lost the legacy slash transport.' );
} finally {
	$_POST = $previous;
	unregister_widget( $widget );
	delete_transient( 'so_panels_message_' . get_current_user_id() );
	wp_delete_post( $id, true );
}
WP_CLI::success( "$checks editor save checks passed." );
