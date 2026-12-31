<?php
/** Keyed layouts in reusable content need hints for their own document. */
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\BlockSpans;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Layout;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Run on a local test installation with an administrator.' );
}
$checks   = 0;
$expect   = static function ( $ok, $note ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $note );
	}
	++$checks;
};
$block    = static function ( $key, $id ) {
	$doc = array(
		'grids'      => array( array( 'cells' => 1 ) ),
		'grid_cells' => array(
			array(
				'grid'   => 0,
				'weight' => 1,
			),
		),
		'widgets'    => array(),
	);
	foreach ( array( $key, 2 ) as $slot ) {
		$doc['widgets'][ $slot ] = array(
			'panels_info' => array(
				'grid'  => 0,
				'cell'  => 0,
				'class' => 'WP_Widget_Text',
			),
			'text'        => 'Notes for the editor ' . $slot,
		);
	}
	return serialize_block( Blocks::block( $doc, array( 'builder_id' => $id ) ) );
};
$plain    = serialize_block( Blocks::block( Layout::emptyLayout() ) );
$expected = static function ( $key, $id ) {
	return array(
		'order'     => array( 'widgets' => array( (string) $key, '2' ) ),
		'builderId' => $id,
	);
};
$group    = static function ( $body ) {
	return '<!-- wp:group --><div class="wp-block-group">' . $body . '</div><!-- /wp:group -->';
};
$expect( Editor::layoutOrders( $plain ) === array(), 'Plain blocks should not need metadata.' );
$expect( Editor::layoutOrders( $group( $plain . $block( 9, 'walk' ) ) ) === array( null, $expected( 9, 'walk' ) ), 'A null slot was lost before a keyed layout.' );
$read = static function ( $url, $context, $fields = '' ) {
	$get            = new WP_REST_Request( 'GET', $url );
	$get['context'] = $context;
	if ( $fields ) {
		$get['_fields'] = $fields;
	}
	$response = rest_do_request( $get );
	if ( $response->get_status() !== 200 ) {
		throw new RuntimeException( 'Could not open ' . $url . ' ' . wp_json_encode( $response->get_data() ) );
	}
	return $response->get_data();
};
$ids  = array();
$seed = static function ( $type, $body ) use ( &$ids, $expect ) {
	$id = wp_insert_post(
		array(
			'post_type'   => $type,
			'post_status' => 'draft',
			'post_title'  => 'A walk in the bay',
		),
		true
	);
	$expect( ! is_wp_error( $id ) && $id, 'Cannot create test source.' );
	$ids[] = $id;
	$expect( Blocks::storePrepared( $id, $body ) === $id, 'Cannot seed the raw layout.' );
	return $id;
};
try {
	$source  = $block( 11, 'coast' );
	$pattern = $seed( 'wp_block', $source );
	$ref     = '<!-- wp:block {"ref":' . $pattern . '} /-->';
	$body    = $ref . $plain . $group( $block( 7, 'coast' ) ) . $ref;
	$page    = $seed( 'page', $body );
	foreach ( array(
		'blocks/' . $pattern => array( $expected( 11, 'coast' ) ),
		'pages/' . $page     => array( null, $expected( 7, 'coast' ) ),
	) as $route => $orders ) {
		$route = '/wp/v2/' . $route;
		$edit  = $read( $route, 'edit' );
		$draft = $route === '/wp/v2/blocks/' . $pattern;
		$expect( ( $edit['siteoriginCanDetachLayout'] ?? null ) === ( $draft ? false : null ), 'A draft pattern must not detach. Pages have no pattern decision.' );
		$expect( ( $edit['siteoriginLayoutOrders'] ?? null ) === $orders, 'Order belongs to a different entity at ' . $route );
		$view = $read( $route, 'view' );
		$hint = $route === '/wp/v2/blocks/' . $pattern && isset( $view['content']['raw'] ) ? $orders : null;
		$expect( ( $view['siteoriginCanDetachLayout'] ?? null ) === ( $hint ? false : null ), 'Pattern status is available only with editable raw pattern content.' );
		$expect( ! isset( $read( $route, 'edit', 'id,title' )['siteoriginCanDetachLayout'] ), 'No decision on summary responses.' );
		$expect( ( $view['siteoriginLayoutOrders'] ?? null ) === $hint, 'Wrong order hints in a view response at ' . $route );
		$expect( ! isset( $read( $route, 'view', 'id,title' )['siteoriginLayoutOrders'] ), 'A summary view received editor hints.' );
		$expect( ! isset( $read( $route, 'edit', 'id,title' )['siteoriginLayoutOrders'] ), 'No raw content was requested.' );
	}
	$fixture = array( 'content' => array( 'raw' => $source ) );
	$raw     = static function ( $id, $context ) use ( $fixture ) {
		return BlockSpans::editResponse( new WP_REST_Response( $fixture ), get_post( $id ), array( 'context' => $context ) )->get_data();
	};
	$expect(
		$raw( $pattern, 'view' ) === $fixture + array(
			'siteoriginCanDetachLayout' => false,
			'siteoriginLayoutOrders'    => array( $expected( 11, 'coast' ) ),
		),
		'The editor lost keyed order in a pattern view.'
	);
	$expect( $raw( $page, 'view' ) === $fixture && $raw( $pattern, 'embed' ) === $fixture, 'Order hints escaped a pattern view.' );
	$user = get_current_user_id();
	try {
		wp_set_current_user( 0 );
		$expect( $raw( $pattern, 'view' ) === $fixture && $raw( $pattern, 'edit' ) === $fixture, 'A reader received pattern order hints.' );
	} finally {
		wp_set_current_user( $user );
	}
	$expect( get_post_field( 'post_content', $pattern, 'raw' ) === $source && get_post_field( 'post_content', $page, 'raw' ) === $body, 'A read modified the pattern or its host.' );

	$visible = $seed( 'wp_block', $plain );
	$expect(
		wp_update_post(
			array(
				'ID'          => $visible,
				'post_status' => 'publish',
			)
		) === $visible,
		'Publish temporary pattern.'
	);
	$route = '/wp/v2/blocks/' . $visible;
	$expect( ( $read( $route, 'edit' )['siteoriginCanDetachLayout'] ?? null ) === true, 'Unrestricted patterns can be detached.' );
	$expect( ( $raw( $visible, 'view' )['siteoriginCanDetachLayout'] ?? null ) === true, 'A pattern editor can read the unrestricted decision.' );
	$expect( ! isset( $raw( $visible, 'embed' )['siteoriginCanDetachLayout'] ), 'The pattern decision escaped an embed.' );
	$rules = array(
		'toggle_visibility' => array(
			'target' => 'content',
			'action' => 'hide',
		),
	);
	update_post_meta( $visible, 'siteorigin_premium_meta', $rules );
	$expect( ( $read( $route, 'edit' )['siteoriginCanDetachLayout'] ?? null ) === false, 'A saved visibility rule must keep the source reference.' );
	$expect( ( $raw( $visible, 'view' )['siteoriginCanDetachLayout'] ?? null ) === false, 'Editable raw pattern views respect visibility.' );
	delete_post_meta( $visible, 'siteorigin_premium_meta' );
	wp_update_post(
		array(
			'ID'            => $visible,
			'post_password' => 'Protected test pattern',
		)
	);
	$expect( ( $raw( $visible, 'edit' )['siteoriginCanDetachLayout'] ?? null ) === false, 'Password-protected patterns cannot detach.' );
	$ordinary = new WP_REST_Response( array( 'content' => array( 'raw' => '<p>Outline</p>' ) ) );
	$expect( ! isset( BlockSpans::editResponse( $ordinary, get_post( $visible ), array( 'context' => 'edit' ) )->data['siteoriginCanDetachLayout'] ), 'An unrelated pattern received a decision.' );
	foreach ( array( 'wp_template', 'wp_template_part' ) as $type ) {
		$controller            = get_post_type_object( $type )->get_rest_controller();
		$template              = new WP_Block_Template();
		$template->type        = $type;
		$template->id          = get_stylesheet() . '//so-entity-order';
		$template->theme       = get_stylesheet();
		$template->source      = 'theme';
		$template->slug        = 'so-entity-order';
		$template->title       = 'Template for a test';
		$template->description = '';
		$template->status      = 'publish';
		$template->content     = $body;
		$edit                  = new WP_REST_Request( 'GET', '/wp/v2/' . get_post_type_object( $type )->rest_base . '/' . $template->id );
		$edit['context']       = 'edit';
		$edit['_fields']       = 'content,siteoriginLayoutOrders';
		$rendered              = $controller->prepare_item_for_response( clone $template, $edit );
		$expect( ! is_wp_error( $rendered ) && ( $rendered->get_data()['siteoriginLayoutOrders'] ?? null ) === array( null, $expected( 7, 'coast' ) ), 'Missing template order hints in ' . $type );
		$edit['context'] = 'view';
		$rendered        = $controller->prepare_item_for_response( clone $template, $edit );
		$expect( ! isset( $rendered->get_data()['siteoriginLayoutOrders'] ), 'Template view received editor hints.' );
	}
} finally {
	foreach ( array_reverse( $ids ) as $id ) {
		wp_delete_post( $id, true );
	}
}
WP_CLI::success( $checks . ' checks for keyed widgets in pages, patterns, templates and template parts.' );
