<?php
/** Real REST and post writes, with the same observation contract on both HTML parser generations. */
use SiteOrigin\Panels\Abilities;
use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Markup;
use SiteOrigin\Panels\StyleFields;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a local test site with a disposable editor account.' );
}
class Panels_Save_Notice_Note extends WP_Widget {
	public $changes = 0;
	public function __construct() {
		parent::__construct( 'test-notice-note', 'Test note' );
	}

	public function update( $new_instance, $old_instance ) {
		if ( ! empty( $new_instance['interrupt'] ) ) {
			throw new RuntimeException( 'Interrupted widget' );
		}
		++$this->changes;
		$new_instance['title'] .= '+';
		return $new_instance;
	}

	public function widget( $args, $instance ) {
		echo esc_html( $instance['title'] );
	}
}
$checks = 0;
$expect = static function ( $ok, $why ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $why );
	}
	++$checks;
};
$note   = new Panels_Save_Notice_Note();
register_widget( $note );
$make     = static function ( $name, $value ) use ( $note ) {
	return array(
		'title'       => $name,
		'content'     => $value,
		'posts'       => 'post_type=post&category=sea',
		'panels_info' => array(
			'class'     => get_class( $note ),
			'widget_id' => $name,
			'cell'      => 0,
			'grid'      => 0,
		),
	);
};
$embed    = '<p>A map</p><iframe title="Visitor map" src="https://example.org/trail"></iframe>';
$doc      = array(
	'grids'      => array( array( 'cells' => 1 ) ),
	'grid_cells' => array( array( 'grid' => 0 ) ),
	'widgets'    => array( $make( 'trail-note', $embed ) ),
);
$block    = static function ( $data ) {
	return get_comment_delimited_block_content( Editor::BLOCK, array( 'panelsData' => $data ), '' );
};
$captures = array();
$listen   = static function ( $payload ) use ( &$captures ) {
	$captures[] = $payload;
};
$limit    = static function ( $caps, $cap ) {
	return $cap === 'unfiltered_html' ? array( 'do_not_allow' ) : $caps;
};
$submit   = static function ( $id, $body ) {
	$request            = new WP_REST_Request( 'POST', '/wp/v2/pages/' . $id );
	$request['content'] = $body;
	return rest_do_request( $request );
};
$read     = static function ( $id ) {
	$body = get_post_field( 'post_content', $id, 'raw' );
	$tree = parse_blocks( $body );
	return $tree[0]['attrs']['panelsData']['widgets'][0];
};
$id       = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_status' => 'draft',
		'post_title'  => 'Markup report',
	)
);
$admin    = get_current_user_id();
add_action( Markup::ACTION, $listen );
try {
	$expect(
		Markup::inventory( '<a href="/" title="x>y">Harbour</a><img src="map">' ) === array(
			't:a'       => 1,
			'a:a@href'  => 1,
			'a:a@title' => 1,
			't:img'     => 1,
			'a:img@src' => 1,
		),
		'Track tag and attribute names only'
	);
	$expect( Markup::inventory( '<textarea><em>Text</em></textarea><!-- <h2> -->' ) === array( 't:textarea' => 1 ), 'Comments and textarea values are text' );
	$sample = '<media-card title="Cape > Town" item-id=16 hidden>';
	$expect( preg_match( Markup::TAG_PATTERN, $sample, $parts ) && $parts[1] === 'media-card' && $parts[0] === $sample, 'Legacy tag parser split the quoted angle bracket.' );
	preg_match_all( Markup::ATTRIBUTE_PATTERN, $parts[2], $tokens );
	$expect( $tokens[1] === array( 'title', 'item-id', 'hidden' ), 'Legacy attribute names changed.' );
	$expect( in_array( 'textarea', Markup::RAW_TEXT_ELEMENTS, true ), 'Missing raw text element list.' );
	$expect( Markup::attribute( array( array( $make( 'one', $embed ), $make( 'two', '' ) ) ), array( array( $make( 'one', '' ), $make( 'two', $embed ) ) ), 'page_builder' ) === array(), 'Moving content across widgets is not a removal' );
	$ambiguous = Markup::attribute( array( array( $make( 'one', $embed ), $make( 'one', '' ) ) ), array( array( $make( 'one', '' ), $make( 'one', '' ) ) ), 'page_builder' );
	$expect( count( $ambiguous ) === 1 && $ambiguous[0]['widget_id'] === null, 'Do not name a widget when IDs collide' );
	$expect( $submit( $id, $block( $doc ) )->get_status() === 200, 'Submit the administrator’s layout' );
	$expect( $read( $id )['content'] === $embed && $note->changes === 1 && ! $captures, 'An administrator keeps the embed with one widget update' );

	// Follow the values through the migration and style callbacks, including
	// a failed save before the final document is ready.
	$phase              = 'relocate';
	$migrate            = static function ( $layout ) use ( &$phase ) {
		if ( ( $layout['widgets'][0]['panels_info']['widget_id'] ?? '' ) !== 'ferry' ) {
			return $layout;
		}
		if ( $phase === 'swap' ) {
			$layout['widgets'] = array_reverse( $layout['widgets'] );
		} else {
			if ( $phase !== 'discard' ) {
				$layout['widgets'][1]['content'] = $layout['widgets'][0]['content'];
			}
			$layout['widgets'][0]['content'] = '';
		}
		return $layout;
	};
	$changes            = $doc;
	$changes['widgets'] = array( $make( 'ferry', $embed ), $make( 'berth', '' ) );
	$checkMigration     = static function ( $layout ) use ( $id, $block ) {
		return Blocks::check(
			(object) array(
				'ID'           => $id,
				'post_content' => $block( $layout ),
			),
			array()
		);
	};
	$styles             = StyleFields::single();
	$watched            = 0;
	add_filter( 'siteorigin_panels_data_migration', $migrate, 200 );
	try {
		$moved = $checkMigration( $changes );
		$expect( ! is_wp_error( $moved ) && ! $captures, 'A migration moving markup between widgets did not discard it.' );
		$body = parse_blocks( $moved->post_content )[0]['attrs']['panelsData'];
		$expect( $body['widgets'][0]['content'] === '' && $body['widgets'][1]['content'] === $embed, 'The migration must actually move the embed.' );
		$phase   = 'swap';
		$swapped = $checkMigration( $changes );
		$expect( ! is_wp_error( $swapped ) && ! $captures && parse_blocks( $swapped->post_content )[0]['attrs']['panelsData']['widgets'][0]['panels_info']['widget_id'] === 'berth', 'A migration swapping widgets must not raise a removal.' );
		$phase                            = 'relocate';
		$changes['widgets'][1]['content'] = str_replace( 'trail', 'bay', $embed );
		$expect( ! is_wp_error( $checkMigration( $changes ) ), 'Migrate two distinct embeds.' );
		$expect( count( $captures ) === 1 && array_column( $captures[0]['widgets'], 'widget_id' ) === array( null ), 'A move and a loss together cannot be assigned to one widget.' );
		$captures = array();
		$phase    = 'discard';
		$styles->observe_next_sanitize_all(
			static function ( $after ) use ( &$watched ) {
				++$watched;
				if ( $after['widgets'][0]['content'] === '' ) {
					throw new RuntimeException( 'Interrupted after migration' );
				}
			}
		);
		try {
			$checkMigration( $changes );
			$expect( false, 'The style observer must stop the save.' );
		} catch ( RuntimeException $exception ) {
			$expect( $exception->getMessage() === 'Interrupted after migration', 'The style failure should propagate.' );
		}
		$expect( count( $captures ) === 1 && array_column( $captures[0]['widgets'], 'widget_id' ) === array( 'ferry' ), 'A completed removal must still be reported if a later callback stops the save.' );
		$styles->sanitize_all( $changes );
		$expect( $watched === 1 && count( $captures ) === 1, 'A separate call cannot inherit the observer or report from the interrupted save.' );
	} finally {
		$styles->observe_next_sanitize_all( null );
		remove_filter( 'siteorigin_panels_data_migration', $migrate, 200 );
	}
	$captures   = array();
	$beforeRest = $note->changes;
	$expect( $beforeRest === 9, 'Each migration should update both widgets once.' );
	$doc['widgets'][0]['title'] = 'new-trail';
	add_filter( 'map_meta_cap', $limit, 100, 2 );
	kses_init();
	$expect( ! current_user_can( 'unfiltered_html' ), 'Restricted editing context' );
	$expect( $submit( $id, $block( $doc ) )->get_status() === 200, 'Submit a restricted editor’s layout' );
	$stored = $read( $id );
	$expect( $stored['title'] === 'new-trail+' && $note->changes === $beforeRest + 1, 'REST and post filters share one widget update' );
	$expect( $stored['content'] === '<p>A map</p>' && $stored['posts'] === 'post_type=post&category=sea', 'Removed embed leaves ordinary HTML and query arguments intact' );
	$expect( count( $captures ) === 1 && $captures[0]['post_id'] === $id && $captures[0]['context'] === 'rest_pre_insert', 'REST report is issued once with the correct post' );
	$entry = $captures[0]['widgets'][0];
	$expect( $entry['block'] === 0 && $entry['widget'] === 0 && $entry['widget_id'] === 'trail-note' && $entry['source'] === 'page_builder', 'Report identifies the correct block and widget' );
	$expect( strpos( wp_json_encode( $captures ), 'Visitor map' ) === false && strpos( wp_json_encode( $captures ), 'example.org' ) === false, 'Reports exclude field values and URLs' );
	$captures = array();
	$nested   = '<!-- wp:siteorigin-panels/layout-block /--><!-- wp:group --><div class="wp-block-group">' . $block( $doc ) . '</div><!-- /wp:group -->';
	$check    = Blocks::check(
		(object) array(
			'ID'           => $id,
			'post_content' => $nested,
		),
		array()
	);
	$expect( ! is_wp_error( $check ) && $captures[0]['widgets'][0]['block'] === 1, 'Nested blocks follow empty blocks in document order' );
	$captures             = array();
	$blocked              = $doc;
	$blocked['widgets'][] = $make( 'break', 'Interrupted' ) + array( 'interrupt' => true );
	try {
		Blocks::check(
			(object) array(
				'ID'           => $id,
				'post_content' => $block( $blocked ),
			),
			array()
		);
		$expect( false, 'The widget must interrupt the write' );
	} catch ( RuntimeException $error ) {
		$expect( $error->getMessage() === 'Interrupted widget' && count( $captures ) === 1 && $captures[0]['widgets'][0]['widget_id'] === 'trail-note', 'An interrupted save reports completed widget changes' );
	}
	$captures = array();
	$source   = $block( $doc );
	Blocks::post(
		array(
			'post_type'    => 'page',
			'post_content' => '',
		),
		array( 'ID' => $id ),
		array( 'post_content' => wp_slash( $source ) )
	);
	$expect( count( $captures ) === 1 && $captures[0]['context'] === 'wp_insert_post_data' && $captures[0]['widgets'][0]['source'] === 'post_save_filters', 'A save filter removing a whole block is reported' );
	$captures = array();
	Blocks::post(
		array(
			'post_type'    => 'revision',
			'post_content' => '',
		),
		array( 'ID' => $id ),
		array( 'post_content' => wp_slash( $source ) )
	);
	$expect( ! $captures, 'Revision writes do not duplicate reports' );
	remove_filter( 'map_meta_cap', $limit, 100 );
	kses_init();
	$result = Abilities::single()->layout_update(
		array(
			'post_id'     => $id,
			'block_index' => 0,
			'panels_data' => $doc,
		)
	);
	$expect( ! is_wp_error( $result ) && $result['updated'] && $read( $id )['content'] === '<p>A map</p>', 'Programmatic data is restricted even for an administrator' );
	$expect( count( $captures ) === 1 && $captures[0]['context'] === 'ability' && $captures[0]['widgets'][0]['block_index'] === 0 && $captures[0]['widgets'][0]['block'] === null, 'Programmatic reports use layout-get indexing' );
	$captures = array();
	add_filter( 'siteorigin_panels_layout_update_pre_write', '__return_false' );
	$result = Abilities::single()->layout_update(
		array(
			'post_id'     => $id,
			'block_index' => 0,
			'panels_data' => $doc,
		)
	);
	remove_filter( 'siteorigin_panels_layout_update_pre_write', '__return_false' );
	$expect( is_wp_error( $result ) && count( $captures ) === 1, 'A vetoed programmatic save reports prior removals' );

	$inputs         = array();
	$legacy         = $make( 'legacy', 'Old data' );
	$legacy['info'] = $legacy['panels_info'];
	unset( $legacy['panels_info'] );
	Admin::single()->observe_next_process_raw_widgets(
		static function ( $key, $before, $after ) use ( &$inputs ) {
			$inputs[] = array( $key, $before['info']['widget_id'], $after['panels_info']['widget_id'] );
		}
	);
	Admin::single()->process_raw_widgets( array( 3 => $legacy ) );
	Admin::single()->process_raw_widgets( array( 4 => $legacy ) );
	$expect( $inputs === array( array( 3, 'legacy', 'legacy' ) ), 'One-shot observers receive the original and canonical layouts' );

	$throw = static function () {
		throw new RuntimeException( 'Listener stopped' );
	};
	$inner = static function () {
		do_action( 'so_test_nested_report' );
	};
	$stack = $GLOBALS['wp_current_filter'];
	add_action( 'so_test_nested_report', $throw );
	add_action( Markup::ACTION, $inner, 15 );
	try {
		Markup::fire( $id, 'ability', array( $entry ) );
		$expect( false, 'A failing report must propagate' );
	} catch ( RuntimeException $failure ) {
		$expect( $failure->getMessage() === 'Listener stopped' && $GLOBALS['wp_current_filter'] === $stack, 'An interrupted listener restores the hook stack' );
	} finally {
		remove_action( Markup::ACTION, $inner, 15 );
		remove_action( 'so_test_nested_report', $throw );
	}
	$captures = array();
	Markup::fire( $id, 'ability', array( $entry ) );
	$expect( count( $captures ) === 1, 'A later report reaches listeners again' );
} finally {
	remove_action( Markup::ACTION, $listen );
	remove_filter( 'map_meta_cap', $limit, 100 );
	remove_filter( 'siteorigin_panels_layout_update_pre_write', '__return_false' );
	wp_set_current_user( $admin );
	kses_init();
	wp_delete_post( $id, true );
	unregister_widget( $note );
}
WP_CLI::success( "$checks markup reporting checks passed." );
