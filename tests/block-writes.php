<?php
/** Run with wp eval-file tests/block-writes.php --user=<administrator> on a disposable install. */

use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\BlockInputs;
use SiteOrigin\Panels\BlockSpans;
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Conversion;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Widgets;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'This test writes temporary posts on a local site.' );
}

class SiteOrigin_Test_Query_Widget extends WP_Widget {
	public $updates = 0;
	public function __construct() {
		parent::__construct( 'so-query-fixture', 'Query fixture' );
	}

	public function update( $new_instance, $old_instance ) {
		++$this->updates;
		return $new_instance;
	}

	public function widget( $args, $instance ) {
		echo esc_html( $instance['plain'] ?? 'Query fixture' );
	}
}

class Panels_Test_Manager {
	public $values  = array();
	public $changes = array();
	public function unsanitized_post_values( $args ) {
		if ( empty( $args['exclude_changeset'] ) ) {
			throw new RuntimeException( 'Stored changeset must be excluded when identifying the submitter.' );
		}
		return $this->values;
	}

	public function changeset_data() {
		return $this->changes;
	}
}

$checks  = 0;
$expect  = static function ( $condition, $note ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( $note );
	}
	++$checks;
};
$query   = 'post_type=post&tax_query=category:forest&orderby=date';
$escaped = str_replace( '&', '&amp;', $query );
$fields  = array(
	'posts'       => $query,
	'info'        => 'An authored description',
	'plain'       => 'AT&T',
	'number'      => 0,
	'bool'        => true,
	'other'       => array(
		'q'       => 'a=1&b=two',
		'content' => '<p>Salt &amp; pepper</p>',
	),
	'panels_info' => array(
		'class' => SiteOrigin_Test_Query_Widget::class,
		'grid'  => 0,
		'cell'  => 0,
	),
);
$doc     = array(
	'grids'      => array( array( 'cells' => 1 ) ),
	'grid_cells' => array(
		array(
			'grid'   => 0,
			'weight' => 1,
		),
	),
	'widgets'    => array( $fields ),
);
$expect( Widgets::clean( $fields ) === $fields, 'Bare ampersands, native types and rich text survive the write filter' );
$expect( Widgets::clean( "Cape\0Town" ) === 'CapeTown', 'Nul characters are removed from plain strings' );
$filteredFields = array();
$observeFields  = static function ( $text ) use ( &$filteredFields ) {
	$filteredFields[] = $text;
	return $text;
};
add_filter( 'pre_kses', $observeFields );
try {
	$plainData = array(
		'posts'  => $query,
		'form'   => array( 'a=1&b=2', 'Bread & butter', null, 0, true, false, 1.25, '0', '海辺' ),
		'object' => (object) array(
			'search'  => 'morning&afternoon',
			'choices' => array(),
		),
	);
	$values    = Admin::kses_deep( $plainData );
	$expect( $values['form'] === $plainData['form'] && $values['object'] instanceof stdClass && get_object_vars( $values['object'] ) === get_object_vars( $plainData['object'] ), 'Plain values must retain container and scalar types.' );
	$expect( ! $filteredFields, 'Plain queries and typed data do not need HTML filtering.' );
	wp_parse_str( $values['posts'], $parsedQuery );
	$expect(
		$parsedQuery === array(
			'post_type' => 'post',
			'tax_query' => 'category:forest',
			'orderby'   => 'date',
		),
		'The second and third query keys lost their names.'
	);
	$richData = array(
		'caption' => '<strong>Reading</strong>',
		'other'   => array(
			'source' => $escaped,
			'text'   => 'Wind' . chr( 0 ) . 'ward',
		),
	);
	$values   = Admin::kses_deep( $richData );
	$expect( $values['caption'] === $richData['caption'] && $values['other']['text'] === 'Windward', 'Preserve permitted formatting and clean null bytes within a nested value.' );
	$expect( $values['other']['source'] === $escaped, 'An entity already in the data must not be guessed back into a query separator.' );
	$expect( in_array( $richData['caption'], $filteredFields, true ) && in_array( $escaped, $filteredFields, true ), 'Send markup and entities through the core content filter.' );
} finally {
	remove_filter( 'pre_kses', $observeFields );
}
$expect( BlockInputs::repair( $escaped ) === $query, 'Undo one core ampersand pass' );
$expect( BlockInputs::repair( $escaped, $escaped ) === $escaped, 'Authored entities survive unchanged' );
$expect( BlockInputs::repair( '<p>Salt &amp; pepper</p>' ) === '<p>Salt &amp; pepper</p>', 'Never decode HTML in a rich text field' );
$expect( BlockInputs::repair( 'A &amp;amp; B' ) === 'A &amp; B', 'Undo only a single pass' );
$make  = static function ( $data ) {
	return get_comment_delimited_block_content( Editor::BLOCK, array( 'panelsData' => $data ), '' );
};
$left  = "<!-- wp:group { \"className\" : \"unrelated\" } -->\n<div class=\"wp-block-group unrelated\">\n<!-- wp:paragraph { \"align\" : \"left\" } -->\n<p>Sand &amp; sea</p>\n<!-- /wp:paragraph -->\n";
$right = "\n<!-- wp:separator  { \"opacity\" : \"css\" } /-->\n</div>\n<!-- /wp:group -->";
// A paired Layout inside a Group can precede a self-closing one. Core 6.9
// also reports the paired block's HTML as a match for its parent's name.
$paired   = get_comment_delimited_block_content( Editor::BLOCK, array( 'panelsData' => $doc ), '<p>海岸 · Kogel Bay</p>' );
$empty    = $make( $doc );
$compound = $left . $paired . $empty . $right;
$expect( BlockSpans::collapse( $compound, array( true, null ) ) === $left . $empty . $empty . $right, 'A paired Layout occupies one position even with non-ASCII inner HTML.' );
$unchanged                    = parse_blocks( $compound );
$changed                      = $unchanged;
$changed[0]['innerBlocks'][2] = parse_blocks( $paired )[0];
$expect( BlockSpans::rewrite( $compound, $unchanged, $changed ) === $left . $paired . $paired . $right, 'An adjacent Layout can change without normalizing the original Group or its first Layout.' );
$widget = new SiteOrigin_Test_Query_Widget();
register_widget( $widget );
$owner     = get_current_user_id();
$id        = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_title'  => 'Block input regression',
		'post_status' => 'draft',
	)
);
$block_api = Blocks::single();
$type      = WP_Block_Type_Registry::get_instance()->get_registered( Editor::BLOCK );
$expect( ( $type->attributes['siteoriginPremium']['type'] ?? '' ) === 'object', 'Premium settings stay registered with and without the add-on.' );
$read = static function ( $body ) {
	$nodes  = parse_blocks( $body );
	$layout = $nodes[0]['blockName'] === Editor::BLOCK ? $nodes[0] : $nodes[0]['innerBlocks'][1];
	return $layout['attrs']['panelsData']['widgets'][0];
};
try {
	$body  = $left . $make( $doc ) . $right;
	$clean = Blocks::sanitizeContent( $body );
	$expect( substr( $clean, 0, strlen( $left ) ) === $left && substr( $clean, -strlen( $right ) ) === $right, 'Nested save is byte-preserving outside the Layout block' );
	$expect( $widget->updates === 1, 'The changed widget is prepared exactly once' );
	$expect( $read( $clean )['posts'] === $query, 'Query survives a nested save' );
	$changed = str_replace( 'Sand &amp; sea', 'Sand and glass', $clean );
	$expect( Blocks::sanitizeContent( $changed, $clean ) === $changed && $widget->updates === 1, 'Neighbor edits leave an unchanged widget untouched' );
	$payload = wp_json_encode( array( 'widget_block[4]' => array( 'value' => array( 'content' => $body ) ) ) );
	$record  = array(
		'post_type'    => 'customize_changeset',
		'post_content' => wp_slash( $payload ),
	);
	$expect( Blocks::post( $record, array() ) === $record, 'Changeset JSON is opaque' );
	$doc['widgets'][0]['posts'] = $escaped;
	$encoded                    = $make( $doc );
	$expect( $read( Blocks::sanitizeContent( $encoded ) )['posts'] === $escaped, 'An unrestricted editor can author ampersand entities' );
	$setting                                   = (object) array(
		'id'      => 'widget_block[4]',
		'manager' => new Panels_Test_Manager(),
	);
	$setting->manager->changes[ $setting->id ] = array( 'user_id' => $owner );
	$expect( BlockInputs::author( $setting ), 'The recorded changeset author is checked' );
	$setting->manager->changes[ $setting->id ] = array( 'user_id' => 0 );
	$expect( ! BlockInputs::author( $setting ), 'An unknown changeset author does not gain the viewer’s privileges' );
	$setting->manager->values[ $setting->id ] = array( 'raw_instance' => array( 'content' => $body ) );
	$expect( BlockInputs::author( $setting ), 'A current submission takes precedence' );
	$callback  = static function ( $input ) {
		return $input;
	};
	$non_block = $block_api->customizer_widget_block_setting_args( array( 'sanitize_callback' => $callback ), 'widget_text[4]' );
	$expect( $non_block['sanitize_callback'] === $callback, 'Traditional widgets keep their callbacks' );
	$wrapped = $block_api->customizer_widget_block_setting_args( array( 'sanitize_callback' => $callback ), 'widget_block[4]' );
	$error   = new WP_Error( 'example' );
	$expect( $wrapped['sanitize_callback']( $error, $setting ) === $error, 'Core validation errors pass through' );
	$count = $widget->updates;
	wp_set_current_user( 0 );
	$instance = array( 'content' => $encoded );
	$classic  = $block_api->floor_customizer_widget_block( $instance, $setting, false );
	$expect( $read( $classic['content'] )['posts'] === $escaped, 'No correction when Customizer did not apply KSES' );
	$core = $block_api->floor_customizer_widget_block( $instance, $setting, true );
	$expect( $read( $core['content'] )['posts'] === $query && $widget->updates === $count, 'Customizer preview restores query parameters without running an update' );
	$option = Blocks::widgetAreas( array( 4 => $instance ), array() );
	$expect( $read( $option[4]['content'] )['posts'] === $query, 'Widget block option retains filters' );
	$doc['widgets'][0]['posts'] = $query;
	$wp_body                    = $make( $doc );
	$count                      = $widget->updates;
	wp_update_post(
		wp_slash(
			array(
				'ID'           => $id,
				'post_content' => $wp_body,
			)
		)
	);
	$stored = get_post_field( 'post_content', $id, 'raw' );
	$row    = $read( $stored );
	wp_parse_str( $row['posts'], $arguments );
	$expect( $row['posts'] === $query && ( $arguments['tax_query'] ?? null ) === 'category:forest', 'Core save retains exact query parameter keys' );
	$expect( $widget->updates === $count + 1, 'One update for a core post write' );
	wp_set_current_user( $owner );
	$premium    = array(
		'animation_type' => 'pulse',
		'disable_mobile' => true,
		'custom'         => array(
			'code'  => 0,
			'label' => 'Sea & sky',
		),
	);
	$attributes = array(
		'siteoriginPremium' => $premium,
		'panelsData'        => $doc,
		'anchor'            => 'headland',
	);
	$source     = get_comment_delimited_block_content( Editor::BLOCK, $attributes, '' );
	wp_update_post(
		wp_slash(
			array(
				'ID'           => $id,
				'post_content' => $source,
			)
		)
	);
	$stored = parse_blocks( get_post_field( 'post_content', $id, 'raw' ) )[0];
	$expect( $stored['attrs']['siteoriginPremium'] === $premium && $stored['attrs']['anchor'] === 'headland', 'An initial layout write retains block settings.' );
	$stored['attrs']['panelsData']['widgets'][0]['plain'] = 'New headline';
	$edited = $block_api->sanitize_blocks( $stored );
	$expect( $edited['attrs']['siteoriginPremium'] === $premium && $edited['attrs']['panelsData']['widgets'][0]['plain'] === 'New headline', 'A later widget edit retains add-on metadata including falsey and nested values.' );

	$shapes                      = array(
		'emptyMap'  => new stdClass(),
		'emptyList' => array(),
		'numbered'  => (object) array( null, 0, (object) array( false ) ),
		'mapList'   => (object) array( array( new stdClass(), (object) array( false ) ) ),
		'ordered'   => array( null, 0, array( false ) ),
		'discard'   => (object) array( 'unrecognized' ),
	);
	$doc['widgets'][0]['shapes'] = $shapes;
	$shaped                      = get_comment_delimited_block_content(
		Editor::BLOCK,
		array(
			'extra'      => new stdClass(),
			'panelsData' => $doc,
		),
		''
	);
	$checkShapes                 = static function ( $body, $step ) use ( $expect ) {
		foreach ( array( '"extra":{}', '"emptyMap":{}', '"emptyList":[]', '"numbered":{"0":null,"1":0,"2":{"0":false}}', '"ordered":[null,0,[false]]' ) as $marker ) {
			$expect( substr_count( $body, $marker ) === 1, $step . ' changed JSON at ' . $marker );
		}
		$expect( 1 === substr_count( $body, '"mapList":{"0":[{},{"0":false}]}' ), $step . ' lost a nested numeric property.' );
		$expect( strpos( $body, '"discard"' ) === false && strpos( $body, 'unrecognized' ) === false, $step . ' put back a field removed by the provider.' );
	};
	$remove                      = static function ( $out ) {
		unset( $out['shapes']['discard'] );
		return $out;
	};
	add_filter( 'widget_update_callback', $remove, 1000 );
	try {
		$clean = Blocks::sanitizeContent( $left . $shaped . $right );
		$checkShapes( $clean, 'Nested edit' );
		$checkShapes( Blocks::visibility( $clean, $id, true ), 'Visibility change' );
		$encoded = get_comment_delimited_block_content(
			Editor::BLOCK,
			array(
				'extra'      => new stdClass(),
				'panelsData' => wp_json_encode( $doc ),
			),
			''
		);
		$checkShapes( Blocks::sanitizeContent( $encoded ), 'String document import' );
		wp_update_post(
			wp_slash(
				array(
					'ID'           => $id,
					'post_content' => "\n" . $shaped . "\n",
				)
			)
		);
		$checkShapes( get_post_field( 'post_content', $id, 'raw' ), 'Post write' );
		$expect( Conversion::run( $id, 'refresh', true ) === $id, 'Failed to refresh a block with structured fields.' );
		$checkShapes( get_post_field( 'post_content', $id, 'raw' ), 'In-place refresh' );
		$raw       = get_post_field( 'post_content', $id, 'raw' );
		$insert    = '<!-- wp:paragraph { "className" : "added" } --><p>Hooked</p><!-- /wp:paragraph -->';
		$processed = $insert . serialize_blocks( parse_blocks( $raw ) );
		$fixed     = BlockSpans::restoreMaps( $raw, $processed );
		$checkShapes( $fixed, 'Matching hooked block' );
		$expect( strpos( $fixed, $insert ) === 0, 'Restoring maps modified a hooked sibling.' );
		$other = str_replace( 'emptyMap', 'differentData', $processed );
		$expect( BlockSpans::restoreMaps( $raw, $other ) === $other, 'An unrelated layout acquired the wrong object types.' );
		$expect( BlockSpans::restoreMaps( $raw, $processed . $processed ) === $processed . $processed, 'An ambiguous new Layout block received the old types.' );
		$route          = '/wp/v2/pages/' . $id;
		$get            = new WP_REST_Request( 'GET', $route );
		$get['context'] = 'edit';
		$open           = rest_do_request( $get );
		$expect( $open->get_status() === 200, 'Could not read the editor document.' );
		$checkShapes( $open->get_data()['content']['raw'], 'Editor read' );
		$put            = new WP_REST_Request( 'POST', $route );
		$put['context'] = 'edit';
		$put['content'] = $insert . $open->get_data()['content']['raw'];
		$written        = rest_do_request( $put );
		$expect( $written->get_status() === 200, 'Could not save the editor document.' );
		$checkShapes( $written->get_data()['content']['raw'], 'Editor write response' );
		$checkShapes( get_post_field( 'post_content', $id, 'raw' ), 'Editor save' );
	} finally {
		remove_filter( 'widget_update_callback', $remove, 1000 );
	}
	// An optional provider may decide it has no response. A non-layout
	// return must neither replace the page nor reclassify authored content.
	$embed                           = '<iframe title="Harbour" src="https://example.org/forecast/"></iframe>';
	$fixture                         = $doc;
	$fixture['widgets'][0]           = $fields;
	$fixture['widgets'][0]['markup'] = $embed;
	$sourceBlock                     = parse_blocks( $make( $fixture ) )[0];
	$contentOf                       = static function ( $node ) {
		return $node['attrs']['panelsData']['widgets'][0]['markup'];
	};
	$mode                            = null;
	$visits                          = 0;
	$bridge                          = static function ( $incoming ) use ( &$mode, &$visits ) {
		++$visits;
		if ( $mode === 'new' ) {
			$incoming['widgets'][0]['plain'] = 'From the provider';
			return $incoming;
		}
		if ( $mode === 'same' ) {
			return $incoming;
		}
		if ( $mode === 'interrupt' ) {
			throw new RuntimeException( 'Provider paused' );
		}
		return $mode;
	};
	add_filter( 'siteorigin_panels_ai_block_layout_pre_save', $bridge, 100 );
	try {
		foreach ( array( null, false, 'No changes', new WP_Error( 'empty_response' ), 'same' ) as $mode ) {
			$visits  = 0;
			$updates = $widget->updates;
			$direct  = $block_api->sanitize_block( $sourceBlock );
			$expect( $contentOf( $direct ) === $embed, 'An absent provider response must retain administrator-authored content.' );
			$expect( $visits === 1 && $widget->updates === $updates + 1, 'Each change should reach the provider and widget once.' );
			$expect( $contentOf( $block_api->sanitize_block_untrusted( $sourceBlock ) ) === '', 'A missing provider response cannot grant a programmatic write additional rights.' );
		}
		$mode    = 'new';
		$changed = $block_api->sanitize_block( $sourceBlock );
		$expect( $contentOf( $changed ) === '' && $changed['attrs']['panelsData']['widgets'][0]['plain'] === 'From the provider', 'Restrict changed content even when an administrator saves.' );
		$mode = 'interrupt';
		try {
			$block_api->sanitize_block_untrusted( $sourceBlock );
			throw new RuntimeException( 'Expected an interrupted save.' );
		} catch ( RuntimeException $failure ) {
			$expect( $failure->getMessage() === 'Provider paused', 'Unexpected provider failure.' );
		}
		$mode = 'same';
		$expect( $contentOf( $block_api->sanitize_block( $sourceBlock ) ) === $embed, 'A failed programmatic save must not change the next author save.' );
		$visits = 0;
		Blocks::render( $sourceBlock['attrs'] );
		$expect( $visits === 0, 'Rendering a block must not invoke a save-only filter.' );
		$mode    = null;
		$updates = $widget->updates;
		$saved   = wp_update_post(
			wp_slash(
				array(
					'ID'           => $id,
					'post_content' => $make( $fixture ),
				)
			),
			true
		);
		$expect( $saved === $id, 'Empty provider output must not reject a post update.' );
		$persisted = parse_blocks( get_post_field( 'post_content', $id, 'raw' ) );
		$expect( $contentOf( $persisted[0] ) === $embed, 'The saved block must retain the author embed.' );
		$expect( $visits === 1 && $widget->updates === $updates + 1, 'Run each save callback once for a post update.' );

		$mode   = 'same';
		$inner  = null;
		$nested = static function ( $incoming ) use ( &$inner, $sourceBlock, $block_api ) {
			if ( $inner === null ) {
				$inner = false;
				$inner = $block_api->sanitize_block_untrusted( $sourceBlock );
			}
			return $incoming;
		};
		add_filter( 'siteorigin_panels_ai_block_layout_pre_save', $nested, 150 );
		try {
			$outer = $block_api->sanitize_block_untrusted( $sourceBlock );
			$expect( $contentOf( $inner ) === '' && $contentOf( $outer ) === '', 'Both untrusted calls must filter the embed during a nested save.' );
		} finally {
			remove_filter( 'siteorigin_panels_ai_block_layout_pre_save', $nested, 150 );
		}
		$expect( $contentOf( $block_api->sanitize_block( $sourceBlock ) ) === $embed, 'Nested calls must restore the author save policy.' );
	} finally {
		remove_filter( 'siteorigin_panels_ai_block_layout_pre_save', $bridge, 100 );
	}
} finally {
	wp_set_current_user( $owner );
	unregister_widget( $widget );
	wp_delete_post( $id, true );
}
WP_CLI::success( "$checks block write checks passed." );
