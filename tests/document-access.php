<?php
/** Check the source document before giving a layout or post to a third party. */
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\DocumentAccess;
use SiteOrigin\Panels\Plugin;
use SiteOrigin\Panels\Seo;
use SiteOrigin\Panels\Shop;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use an administrator on a disposable local site.' );
}

$checks    = 0;
$expect    = static function ( $ok, $why ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $why );
	}
	++$checks;
};
$actor     = get_current_user_id();
$prior     = $GLOBALS['post'] ?? null;
$created   = array();
$files     = array();
$calls     = 0;
$observe   = static function ( $enabled ) use ( &$calls ) {
	++$calls;
	return $enabled;
};
$layout    = array(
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
				'class' => 'WP_Widget_Text',
				'grid'  => 0,
				'cell'  => 0,
			),
			'text'        => 'Coastal access notes',
		),
	),
);
$make      = static function ( $status, $password = '' ) use ( &$created, $expect, $layout ) {
	$id = wp_insert_post(
		array(
			'post_type'     => 'post',
			'post_status'   => $status,
			'post_title'    => 'Coastal access map',
			'post_excerpt'  => 'Coastal access instructions',
			'post_content'  => 'Coastal access text',
			'post_password' => $password,
		),
		true
	);
	$expect( is_int( $id ) && $id > 0, 'Create an isolated document.' );
	$created[] = $id;
	update_post_meta( $id, 'panels_data', $layout );
	$expect( get_post( $id )->post_password === $password, 'Keep the supplied password.' );
	return $id;
};
$entry     = new SiteOrigin_Panels_Widgets_PostContent();
$can       = static function ( $row ) {
	return SiteOrigin_Panels_Widgets_PostLoop::viewer_can_read( $row );
};
$check     = static function ( $id, $allowed, $label, $public = false ) use ( $expect, $can, $layout, $entry, &$calls ) {
	$previous = $GLOBALS['post'] ?? null;
	$source   = get_post( $id );
	$block    = (object) array( 'context' => array( 'postId' => $id ) );
	$calls    = 0;
	try {
		// A theme may render a block from another post inside its main loop.
		$output = Blocks::render( array( 'panelsData' => $layout ), 'Coastal access copy', $block );
		$expect( ( strpos( $output, 'Coastal access' ) !== false ) === $allowed, "Use the referenced block document at $label." );
		$expect( $previous === ( $GLOBALS['post'] ?? null ), "Leave the host loop alone at $label." );
		$GLOBALS['post'] = $source;
		foreach ( array( $source, $id, (object) array( 'ID' => $id ) ) as $row ) {
			$expect( $can( $row ) === $allowed, "Check theme loop results at $label." );
		}
		$expect( (bool) Shop::readablePage( $id ) === $allowed, "Check archive access at $label." );
		$results = array(
			'API'     => siteorigin_panels_render( $id, false ),
			'popup'   => siteorigin_popup_maker( '', $id ),
			'title'   => $entry->default_content( 'title' ),
			'content' => Plugin::single()->generate_post_content( '' ),
		);
		foreach ( $results as $kind => $value ) {
			$expect( ( strpos( $value, 'Coastal access' ) !== false ) === $allowed, "Unexpected $kind result at $label." );
		}
		$expect( ( $calls > 0 ) === $allowed, "A widget ran without authorization at $label." );
		$expect( ( strpos( Seo::media( '', $id ), 'Coastal access' ) !== false ) === $public, "Keep shared media indexes independent of the visitor at $label." );
		$expect( DocumentAccess::visible( $source, true ) === $public, "Keep shared output independent of the visitor at $label." );
	} finally {
		$GLOBALS['post'] = $previous;
	}
};
$blockOnly = static function ( $show ) {
	return $show;
};
$provider  = has_filter( 'siteorigin_premium_document_visible' ) || ( ! function_exists( 'siteorigin_premium_document_restricted' ) && class_exists( 'SiteOrigin_Premium_Plugin_Toggle_Visibility_Metabox', false ) );
try {
	$open   = $make( 'publish' );
	$secret = $make( 'publish' );
	$media  = wp_insert_attachment(
		array(
			'post_title'     => 'Coastal access card',
			'post_mime_type' => 'text/plain',
			'post_status'    => 'inherit',
		),
		false,
		$secret,
		true
	);
	$expect( is_int( $media ) && $media > 0, 'Create an attachment on a published parent.' );
	$files[]         = $media;
	$locked          = $make( 'publish', 'sea-lion' );
	$zero            = $make( 'publish', '0' );
	$private         = $make( 'private' );
	$draft           = $make( 'draft' );
	$GLOBALS['post'] = get_post( $open );
	add_filter( 'siteorigin_panels_output_widget', $observe );
	add_filter( 'siteorigin_premium_block_visible', $blockOnly, 33 );
	wp_set_current_user( 0 );
	$check( $open, true, 'public post', true );
	$check( $locked, false, 'password' );
	$check( $zero, false, 'one-character password' );
	$check( $private, false, 'private post' );
	$check( $draft, false, 'draft' );
	$expect( $can( $media ), 'Allow an attachment on a public parent.' );
	foreach ( array( 'content', 'page' ) as $scope ) {
		wp_set_current_user( $actor );
		$rule = array(
			'target'   => $scope,
			'action'   => 'disable_logged_out',
			'advanced' => array(),
		);
		update_post_meta( $secret, 'siteorigin_premium_meta', array( 'toggle_visibility' => $rule ) );
		wp_set_current_user( 0 );
		$check( $secret, false, "guest $scope" );
		$expect( ! $can( $media ), "An attachment inherited a protected $scope." );
		wp_set_current_user( $actor );
		$check( $secret, (bool) $provider, "signed-in $scope" );
		$expect( $can( $media ) === (bool) $provider, "Authorize the attachment through the same $scope provider." );
		wp_set_current_user( 0 );
		$check( $secret, false, "guest again $scope" );
	}
	if ( ! $provider ) {
		$allowed = static function ( $visible, $post ) use ( $secret ) {
			return $post->ID === $secret;
		};
		add_filter( 'siteorigin_premium_document_visible', $allowed, 1000, 2 );
		try {
			$check( $secret, true, 'independent document provider' );
			$check( $zero, false, 'a provider cannot open password-protected content' );
		} finally {
			remove_filter( 'siteorigin_premium_document_visible', $allowed, 1000 );
		}
	}
	$expect( ! $can( $secret ), 'Removing the provider takes effect immediately.' );
	$stale = get_post( $open );
	wp_set_current_user( $actor );
	wp_update_post(
		array(
			'ID'          => $open,
			'post_status' => 'private',
		)
	);
	wp_set_current_user( 0 );
	$expect( ! $can( $stale ), 'An earlier query result cannot authorize a post made private since the query.' );
} finally {
	remove_filter( 'siteorigin_panels_output_widget', $observe );
	remove_filter( 'siteorigin_premium_block_visible', $blockOnly, 33 );
	wp_set_current_user( $actor );
	$GLOBALS['post'] = $prior;
	foreach ( $files as $file ) {
		wp_delete_attachment( $file, true );
	}
	foreach ( $created as $id ) {
		wp_delete_post( $id, true );
	}
}
$reading = require __DIR__ . '/access/reading.php';
$reading( $layout, $expect );
$legacy = require __DIR__ . '/access/legacy.php';
$legacy( $layout, $expect );
$blocks = require __DIR__ . '/access/blocks.php';
$blocks( $layout, $expect );
$queried = require __DIR__ . '/access/queried.php';
$queried( $layout, $expect );
$shortcodes = require __DIR__ . '/access/shortcodes.php';
$shortcodes( $layout, $expect );
$pagination = require __DIR__ . '/access/pagination.php';
$pagination( $layout, $expect );
$labels = require __DIR__ . '/access/labels.php';
$labels( $layout, $expect );
$manual = require __DIR__ . '/access/manual.php';
$manual( $layout, $expect );
WP_CLI::success( "$checks document access checks passed." );
