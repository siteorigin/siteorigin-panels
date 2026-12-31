<?php
/** Gutenberg sends a revision as an ordinary content edit, without a revision ID. */
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\RevisionOrder;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a disposable WordPress installation with revisions enabled.' );
}

class SiteOrigin_History_Widget extends WP_Widget {
	public $previous = array();

	public function __construct() {
		parent::__construct( 'so-history-fixture', 'Restore a widget' );
	}

	public function update( $new_instance, $old_instance ) {
		$this->previous[] = $old_instance;
		return array( 'title' => trim( $new_instance['title'] ) );
	}

	public function widget( $args, $instance ) {
		echo esc_html( $instance['title'] );
	}
}

$checks = 0;
$expect = static function ( $result, $message ) use ( &$checks ) {
	if ( ! $result ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
$widget = new SiteOrigin_History_Widget();
register_widget( $widget );
$pages            = array();
$native           = '<!-- wp:paragraph --><p>At half tide</p><!-- /wp:paragraph -->';
$start            = static function () use ( &$pages, $native, $expect ) {
	$page = wp_insert_post(
		wp_slash(
			array(
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_title'   => 'Restore ' . wp_generate_uuid4(),
				'post_content' => $native,
			)
		),
		true
	);
	$expect( is_int( $page ) && $page > 0, 'Create a new destination.' );
	$pages[] = $page;
	return $page;
};
$revision         = static function ( $page, $body, $auto = false ) use ( $expect ) {
	$copy                 = get_post( $page, ARRAY_A );
	$copy['post_content'] = $body;
	$id                   = _wp_put_post_revision( $copy, $auto );
	$expect( is_int( $id ) && $id > 0 && get_post_field( 'post_content', $id, 'raw' ) === $body, 'Store a complete original revision.' );
	return $id;
};
$write            = static function ( $page, $body ) {
	$request = new WP_REST_Request( 'POST', '/wp/v2/pages/' . $page );
	$request->set_body_params(
		array(
			'id'      => $page,
			'content' => $body,
		)
	);
	return rest_do_request( $request );
};
$waypoint         = static function ( $title ) {
	return array(
		'title'       => ' ' . $title . ' ',
		'discard'     => 'Legacy field',
		'panels_info' => array(
			'class'     => SiteOrigin_History_Widget::class,
			'grid'      => 'bay',
			'cell'      => 0,
			'widget_id' => sanitize_title( $title ),
		),
	);
};
$inner            = array(
	'grids'      => array( 'bay' => array( 'cells' => 1 ) ),
	'grid_cells' => array(
		12 => array(
			'grid'   => 'bay',
			'weight' => 1,
		),
	),
	'widgets'    => array(
		'dune' => $waypoint( 'Walking' ),
		0      => $waypoint( 'Lookout' ),
		14     => $waypoint( 'Rock pool' ),
	),
);
$outer            = $inner;
$outer['widgets'] = array(
	'beach' => $waypoint( 'Path' ),
	0       => array(
		'builder_id'  => 'hill',
		'panels_data' => $inner,
		'panels_info' => array(
			'class'     => 'SiteOrigin_Panels_Widgets_Layout',
			'grid'      => 'bay',
			'cell'      => 0,
			'widget_id' => 'hill',
		),
	),
	42      => $waypoint( 'Road' ),
);
$block            = static function ( $doc, $attrs = array() ) {
	return get_comment_delimited_block_content( Editor::BLOCK, array( 'panelsData' => $doc ) + $attrs, '' );
};
$source           = $block( $outer ) . $native . '<!-- wp:group -->' . $block( $inner, array( 'metadata' => array( 'blockVisibility' => false ) ) ) . '<!-- /wp:group -->';
$lookups          = 0;
$count            = static function ( $sql ) use ( &$lookups ) {
	if ( false !== strpos( $sql, 'HEX(post_content)' ) && false !== strpos( $sql, "post_type = 'revision'" ) ) {
		++$lookups;
	}
	return $sql;
};
add_filter( 'query', $count );
try {
	$page  = $start();
	$other = $start();
	$id    = $revision( $page, $source );
	$revision( $other, $source, true );
	$guard = new RevisionOrder( $page, $source );
	$expect(
		! $guard->supplies(
			array(
				'grids'      => array(),
				'grid_cells' => array(),
			),
			null
		),
		'Ordinary lists do not need a lookup.'
	);
	$expect( ! $guard->supplies( $outer, $outer ), 'The same stored order needs no history lookup.' );
	$expect( ! $lookups, 'No revision reads during ordinary typing.' );
	foreach ( array(
		array( $other, $source ),
		array( $page, $source . ' ' ),
		array( $page, str_replace( 'half tide', 'Half tide', $source ) ),
		array( $page, $block( $outer ) ),
		array( $page, str_replace( 'Rock pool', 'Summit', $source ) ),
	) as $case ) {
		list( $target, $body ) = $case;
		$result                = $write( $target, $body );
		$expect( 400 === $result->get_status() && 'invalid_panels_layout' === $result->get_data()['code'], 'Only this page’s complete saved revision can restore sparse keys.' );
		$expect( $native === get_post_field( 'post_content', $target, 'raw' ), 'A declined restore preserves the current content.' );
	}
	$expect( ! $widget->previous, 'A rejected order never reaches a widget update.' );
	$get = new WP_REST_Request( 'GET', '/wp/v2/pages/' . $page . '/revisions/' . $id );
	$get->set_query_params(
		array(
			'context' => 'edit',
			// Earlier revision controllers require the entire content field.
			'_fields' => 'id,content',
		)
	);
	$read = rest_do_request( $get );
	$raw  = $read->get_data()['content']['raw'] ?? '';
	$expect( 200 === $read->get_status() && $raw === $source, 'Read the unmodified content from the revision endpoint.' );
	$lookups = 0;
	$result  = $write( $page, $raw );
	$expect( 200 === $result->get_status(), 'Restore across a paragraph-only version.' );
	$expect( 1 === $lookups, 'Multiple layouts share exactly one lookup in this write.' );
	$body   = get_post_field( 'post_content', $page, 'raw' );
	$blocks = parse_blocks( $body );
	$doc    = $blocks[0]['attrs']['panelsData'];
	$expect( array_keys( $outer['widgets'] ) === array_keys( $doc['widgets'] ), 'Retain the non-numeric first widget.' );
	$expect( array_keys( $inner['widgets'] ) === array_keys( $doc['widgets'][0]['panels_data']['widgets'] ), 'Retain the nested order too.' );
	$expect( array( 'bay' ) === array_keys( $doc['grids'] ) && array( 12 ) === array_keys( $doc['grid_cells'] ), 'Keep row and column references intact.' );
	$expect( 8 === count( $widget->previous ) && ! array_filter( $widget->previous ), 'All eight widgets were normalized with no inherited field values.' );
	$expect( 'Path' === $doc['widgets']['beach']['title'] && ! isset( $doc['widgets']['beach']['discard'] ), 'Keep the widget author’s current update rules.' );
	$expect( false !== strpos( $body, $native ) && '' === $blocks[2]['innerBlocks'][0]['innerHTML'], 'Keep native content and the hidden Group child’s empty fallback.' );
	$lookups = 0;
	$result  = $write( $page, str_replace( 'half tide', 'high tide', $body ) );
	$expect( 200 === $result->get_status() && ! $lookups && count( $widget->previous ) === 8, 'A neighbor edit does not reread history or resave widgets.' );
	$reversed            = $outer;
	$reversed['widgets'] = array_reverse( $outer['widgets'], true );
	$reversed['widgets'][0]['panels_data']['widgets'] = array_reverse( $inner['widgets'], true );
	$changed = $block( $reversed );
	$revision( $page, $changed );
	$result = $write( $page, $changed );
	$expect( 200 === $result->get_status(), 'Restore the same keys in a different original order.' );
	$stored = parse_blocks( get_post_field( 'post_content', $page, 'raw' ) )[0]['attrs']['panelsData'];
	$expect( array_keys( $stored['widgets'] ) === array_keys( $reversed['widgets'] ) && array_keys( $stored['widgets'][0]['panels_data']['widgets'] ) === array_keys( $reversed['widgets'][0]['panels_data']['widgets'] ), 'The selected revision decides the order.' );
	$expect( get_post_field( 'post_content', $id, 'raw' ) === $source, 'The original revision remains intact.' );
} finally {
	remove_filter( 'query', $count );
	unregister_widget( $widget );
	foreach ( $pages as $page ) {
		wp_delete_post( $page, true );
	}
}
WP_CLI::success( "$checks revision order checks passed." );
