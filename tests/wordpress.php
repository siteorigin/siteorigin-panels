<?php
/** Run with wp eval-file tests/wordpress.php --user=<administrator> on a local test site. */
use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\ClassicMaps;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Layout;
use SiteOrigin\Panels\LayoutImport;
use SiteOrigin\Panels\Rollback;
use SiteOrigin\Panels\Routes;
use SiteOrigin\Panels\Sources;
use SiteOrigin\Panels\Widgets;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Run these integration checks as an administrator on a disposable local install.' );
}

$checks = 0;
$check  = static function ( $value, $reason ) use ( &$checks ) {
	if ( ! $value ) {
		throw new RuntimeException( $reason );
	}
	++$checks;
};

$doc                 = array(
	'grids'      => array(
		array(
			'cells' => 2,
			'style' => array( 'gutter' => '16px' ),
		),
	),
	'grid_cells' => array(
		array(
			'grid'   => 0,
			'weight' => 0.6,
		),
		array(
			'grid'   => 0,
			'weight' => 0.4,
		),
	),
	'widgets'    => array(
		array(
			'text'        => '<p>Rock &amp; tide</p>',
			'title'       => 'A notebook',
			'panels_info' => array(
				'class'     => 'WP_Widget_Text',
				'grid'      => 0,
				'cell'      => 0,
				'widget_id' => 'a',
			),
		),
		array(
			'text'        => 'Second column',
			'panels_info' => array(
				'class'     => 'WP_Widget_Text',
				'grid'      => '0',
				'cell'      => '1',
				'widget_id' => 'b',
			),
		),
	),
	'extension'  => array(
		'flag' => false,
		'key'  => 'preserved',
	),
);
$nested              = $doc;
$nested['widgets'][] = array(
	'panels_data' => $doc,
	'panels_info' => array(
		'class' => 'SiteOrigin_Panels_Widgets_Layout',
		'grid'  => 0,
		'cell'  => 1,
	),
);
$id                  = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'draft',
		'post_title'   => 'Page Builder test',
		'post_content' => 'Original text',
	),
	true
);
$check( ! is_wp_error( $id ), 'Could not create test post' );
$owner    = get_current_user_id();
$registry = WP_Block_Type_Registry::get_instance();
try {
	// Isolate the SiteOrigin decision from unrelated grants and denials that
	// core or another extension can add to the final map_meta_cap result.
	$mapped  = array( 'edit_pages' );
	$denied  = array( 'do_not_allow' );
	$other   = array( $id, 'so_test_caption' );
	$queries = 0;
	$watch   = static function ( $sql ) use ( &$queries ) {
		global $wpdb;
		if ( strpos( $sql, $wpdb->postmeta ) !== false && strpos( $sql, 'so_test_caption' ) !== false ) {
			++$queries;
		}
		return $sql;
	};
	$private = array( 'panels_data', Documents::BACKUP, Rollback::BACKUP, LayoutImport::BACKUP, ClassicMaps::KEY, Sources::ARCHIVED, '_so_layout_revision' );
	$trusted = user_can( $owner, 'unfiltered_html' );
	add_filter( 'query', $watch );
	try {
		foreach ( $private as $key ) {
			$check( is_protected_meta( $key, 'post' ), 'A layout source appeared in the public custom field list.' );
			foreach ( array( 'add_post_meta', 'edit_post_meta', 'delete_post_meta' ) as $action ) {
				$check( Admin::protect( $mapped, $action, 0, array( $id, $key ) ) === $denied, 'Deny direct writes to ' . $key );
				$check( Admin::protect( $mapped, $action, $owner, array( $id, $key ) ) === ( $trusted ? $mapped : $denied ), 'Use the specified account for the layout metadata policy.' );
				$check( Admin::protect( $denied, $action, $owner, array( $id, $key ) ) === $denied, 'Never undo another denial.' );
			}
		}
		$check( Admin::protect( $mapped, 'edit_post_meta', 0, array( $id ) ) === $mapped, 'Missing keys leave the core map alone.' );
		$check( Admin::protect( $mapped, 'edit_user_meta', 0, $other ) === $mapped, 'The layout policy applies only to post metadata.' );
		if ( $trusted ) {
			$check( Admin::protect( $mapped, 'edit_post_meta', $owner, $other ) === $mapped, 'Keep ordinary custom field permissions.' );
		}
		$check( $queries === 0, 'Unrelated actions and trusted callers should not query the layout keys.' );
		foreach ( array( 1, 2 ) as $round ) {
			$check( Admin::protect( $mapped, 'edit_post_meta', 0, $other ) === $mapped, 'A separate field should retain its permissions.' );
			$check( $queries === $round, 'Check the live database once per unfamiliar key, without caching an earlier answer.' );
		}
	} finally {
		remove_filter( 'query', $watch );
	}
	$check( $registry->is_registered( Editor::BLOCK ), 'Layout Block registration' );
	$check( Widgets::registered( 'SiteOrigin_Panels_Widgets_Layout' ) instanceof WP_Widget, 'Builder widget registration' );
	$request = new WP_REST_Request( 'POST', '/' . Routes::API . '/preview' );
	$request->set_body_params(
		array(
			'postId'     => $id,
			'panelsData' => $nested,
		)
	);
	$preview = rest_do_request( $request );
	$check( $preview->get_status() === 200, 'Preview status' );
	$check( substr_count( $preview->get_data()['html'], 'class="panel-layout"' ) === 2, 'Nested preview' );
	$track = siteorigin_panels_css_mode() === 'legacy' ? 'width:60%' : '--so-tracks';
	$check( strpos( $preview->get_data()['css'], $track ) !== false, 'Preview stylesheet uses the selected layout.' );
	// Core integer coercion accepts a wider range than a WordPress record ID.
	set_error_handler(
		static function ( $severity, $message ) {
			throw new RuntimeException( $message );
		},
		E_WARNING
	);
	try {
		$tooBig = (string) PHP_INT_MAX . '0';
		$api    = '/' . Routes::API;
		foreach ( array( $tooBig, $id . 'e0', $id . '.0', -$id, true, array( $id ) ) as $value ) {
			foreach ( array( '/preview', '/autosave', '/library' ) as $path ) {
				$test = new WP_REST_Request( $path === '/preview' ? 'POST' : 'GET', $api . $path );
				$test->set_query_params(
					array(
						'source' => 'prebuilt',
						'postId' => $value,
					)
				);
				$test['panelsData'] = $nested;
				$check( rest_do_request( $test )->get_status() === 400, 'An invalid post ID reached ' . $path );
			}
		}
		$test = new WP_REST_Request( 'GET', '/siteorigin-panels/v1/layouts/' . $tooBig );
		$check( rest_do_request( $test )->get_status() === 400, 'The v1 layout reader accepted an out-of-range ID.' );
		foreach ( array( $tooBig, (string) PHP_INT_MAX, '1e4', '0' ) as $page ) {
			$test = new WP_REST_Request( 'GET', $api . '/library' );
			$test->set_query_params(
				array(
					'source' => 'prebuilt',
					'page'   => $page,
				)
			);
			$check( rest_do_request( $test )->get_status() === 400, 'The page number must allow a valid library offset.' );
		}
		foreach ( array( '0', 0, '00' . $id ) as $value ) {
			$test = new WP_REST_Request( 'POST', $api . '/preview' );
			$test->set_body_params(
				array(
					'postId'     => $value,
					'panelsData' => $nested,
				)
			);
			$check( rest_do_request( $test )->get_status() === 200, 'A new draft or padded legacy ID lost its preview.' );
		}
	} finally {
		restore_error_handler();
	}
	wp_set_current_user( 0 );
	$check( rest_do_request( $request )->get_status() === 401, 'Preview requires editing rights' );
	wp_set_current_user( $owner );
	$form = new WP_REST_Request( 'POST', '/' . Routes::API . '/form' );
	$form->set_body_params(
		array(
			'postId'      => $id,
			'widgetClass' => 'WP_Widget_Archives',
			'instance'    => array(),
		)
	);
	$fields = rest_do_request( $form )->get_data();
	$check( strpos( $fields['html'], $fields['prefix'] . '[title]' ) !== false, 'Native widget field prefix' );
	$classic = Admin::single()->save( $id, $nested );
	$check( get_post_meta( $id, 'panels_data', true ) === $classic, 'Classic save and read' );
	$check( $classic['extension'] === $nested['extension'], 'Extension fields survive a save' );
	$check( strpos( get_post_field( 'post_content', $id, 'raw' ), 'A notebook' ) !== false, 'Classic portable content' );
	$broken               = $classic;
	$broken['grid_cells'] = array();
	try {
		Admin::single()->save( $id, $broken );
		$check( false, 'Cannot accept an orphaned widget' );
	} catch ( InvalidArgumentException $error ) {
		$check( get_post_meta( $id, 'panels_data', true ) === $classic, 'Last complete layout preserved' );
	}
	Admin::single()->save( $id, $classic, 'block' );
	$markup = get_post_field( 'post_content', $id, 'raw' );
	$check( ! get_post_meta( $id, 'panels_data', true ) && has_block( Editor::BLOCK, $markup ), 'Classic to block conversion' );
	$check( get_post_meta( $id, '_so_before_conversion', true )['layout'] === $classic, 'Reversible conversion' );
	$check( strpos( do_blocks( $markup ), 'panel-grid' ) !== false, 'WordPress renders the layout' );
	$block = $registry->unregister( Editor::BLOCK );
	try {
		$html = do_blocks( $markup );
		$check( strpos( $html, 'A notebook' ) !== false && strpos( $html, 'Second column' ) !== false, 'Unregistered block preserves text' );
		$check( strpos( $html, 'panel-grid' ) === false, 'Portable content is independent of the renderer' );
	} finally {
		$registry->register( $block );
	}
	wp_update_post(
		wp_slash(
			array(
				'ID'           => $id,
				'post_content' => $markup,
			)
		)
	);
	$check( get_post_field( 'post_content', $id, 'raw' ) === $markup, 'No-op save maintains serialized markup' );
	$check( strpos( serialize_block( Blocks::block( $doc ) ), 'wp:siteorigin-panels/layout-block' ) !== false, 'WordPress block serialization' );
} finally {
	wp_set_current_user( $owner );
	wp_delete_post( $id, true );
}
WP_CLI::success( $checks . ' WordPress checks passed.' );
