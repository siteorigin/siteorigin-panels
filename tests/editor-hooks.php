<?php
/** Classic extension points, nested layout permissions and Gutenberg shortcuts. */
use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\EditorDefaults;
use SiteOrigin\Panels\Html;
use SiteOrigin\Panels\Layout;
use SiteOrigin\Panels\Library;
use SiteOrigin\Panels\Routes;
use SiteOrigin\Panels\Settings;
use SiteOrigin\Panels\Widgets;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Run with a local WordPress administrator.' );
}
$checks = 0;
$expect = static function ( $ok, $message ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
$draft  = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_title'  => 'Builder filters',
		'post_status' => 'draft',
	),
	true
);
$expect( is_int( $draft ) && $draft > 0, 'Draft insertion failed.' );
$permissions = array(
	'addRow'     => false,
	'editWidget' => true,
	'prebuilt'   => false,
);
$seen        = array();
$restrict    = static function ( $features, $json ) use ( $permissions, &$seen ) {
	$seen[] = $json;
	return ! empty( json_decode( $json, true )['restricted'] ) ? $permissions : $features;
};
$start       = static function () {
	echo '<span data-before-builder></span>';
};
$end         = static function () {
	echo '<span data-after-builder></span>';
};
$executed    = 0;
$counter     = static function ( $text ) use ( &$executed ) {
	++$executed;
	return $text;
};
$prior       = $GLOBALS['post'] ?? null;
$screen      = $GLOBALS['current_screen'] ?? null;
add_filter( 'siteorigin_panels_layout_builder_supports', $restrict, 10, 2 );
add_action( 'siteorigin_panels_before_interface', $start );
add_action( 'siteorigin_panels_metabox_end', $end );
$countInput = static function ( $html ) {
	return str_replace( array( 'min="1"', 'max="12"' ), array( 'min="2"', "max='8' step=2" ), $html );
};
$menuFilter = static function ( $tabs ) {
	return array(
		'clone_page'                                   => 'Page copies',
		'directory-' . urlencode( 'Seaside & Désert' ) => 'Community layouts',
		'prebuilt'                                     => 'Saved by this theme',
		'clone_nonexistent'                            => 'Unregistered source',
	);
};
$provider   = static function ( $directories ) {
	$directories['Seaside & Désert'] = array(
		'title' => 'Community',
		'url'   => 'https://example.invalid/',
	);
	return $directories;
};
try {
	add_filter( 'siteorigin_panels_row_column_count_input', $countInput );
	$count = EditorDefaults::columnCount()['columnCount'];
	$expect( $count['min'] === 2 && $count['max'] === 8 && $count['step'] === 2 && ! $count['disabled'], 'Numeric field constraints did not reach the row editor.' );
	remove_filter( 'siteorigin_panels_row_column_count_input', $countInput );
	add_filter( 'siteorigin_panels_row_column_count_input', '__return_empty_string' );
	$expect( EditorDefaults::columnCount()['columnCount']['disabled'] === true, 'Removed count control remained active.' );
	remove_filter( 'siteorigin_panels_row_column_count_input', '__return_empty_string' );
	add_filter( 'siteorigin_panels_external_layout_directories', $provider );
	add_filter( 'siteorigin_panels_layout_tabs', $menuFilter );
	$layouts = array( 'id' => array( 'name' => 'Sea' ) );
	$menu    = Library::single()->menu( $layouts );
	$items   = (array) $menu['layoutSources'];
	$expect( array_keys( $items ) === array( 'clone_page', 'directory-Seaside & Désert' ) && $items['clone_page']['title'] === 'Page copies' && $items['directory-Seaside & Désert']['external'], 'Tab selection, titles or ordering changed.' );
	$expect( (array) $menu['layoutTabs'] === array( 'prebuilt' => 'Saved by this theme' ) && (array) $menu['layouts'] === $layouts, 'Import visibility or prebuilt text changed.' );
	remove_filter( 'siteorigin_panels_layout_tabs', $menuFilter );
	add_filter( 'siteorigin_panels_layout_tabs', '__return_empty_array' );
	$hidden = Library::single()->menu( $layouts );
	$expect( ! (array) $hidden['layouts'] && ! (array) $hidden['layoutTabs'] && ! (array) $hidden['layoutSources'], 'The filter could not remove saved layouts.' );
	remove_filter( 'siteorigin_panels_layout_tabs', '__return_empty_array' );
	remove_filter( 'siteorigin_panels_external_layout_directories', $provider );
	$class = 'SiteOrigin_Panels_Widgets_Layout';
	$child = Layout::emptyLayout() + array( 'restricted' => true );
	$full  = Widgets::form( $class, array( 'panels_data' => $child ) );
	$expect( isset( $full['builderSupports'] ) && (array) $full['builderSupports'] === $permissions, 'Layout permissions missing from initial form.' );
	$expect( $seen === array( wp_json_encode( $child ) ), 'Each child must reach the callback once, as a JSON string.' );
	$expect( preg_match( '/\bdata-builder-supports="([^"]+)"/', $full['html'], $match ) && json_decode( html_entity_decode( $match[1], ENT_QUOTES, 'UTF-8' ), true ) === $permissions, 'The widget markup lost its permissions.' );
	$request                   = new WP_REST_Request( 'POST', '/' . Routes::API . '/form' );
	$request['postId']         = $draft;
	$request['widgetClass']    = $class;
	$request['extensionsOnly'] = true;
	$request['instance']       = array( 'panels_data' => wp_json_encode( $child ) );
	$response                  = rest_do_request( $request );
	$expect( $response->get_status() === 200, 'The layout widget form request was refused.' );
	$values = $response->get_data();
	$expect( (array) $values['builderSupports'] === $permissions && strpos( $values['html'], 'data-so-nested' ) === false, 'The native editor needs the restrictions without a second editor.' );
	$next = Widgets::form( $class, array( 'panels_data' => Layout::emptyLayout() ), true );
	$expect( is_object( $next['builderSupports'] ) && ! (array) $next['builderSupports'], 'A sibling layout inherited restrictions.' );
	$other = Widgets::form( 'WP_Widget_Text', array(), true );
	$expect( ! isset( $other['builderSupports'] ) && count( $seen ) === 3, 'A non-layout widget received layout settings.' );

	$GLOBALS['post']           = get_post( $draft );
	$GLOBALS['current_screen'] = null;
	$original                  = siteorigin_panels_setting( 'layout-block-quick-add' );
	$default                   = in_array( 'page', Settings::single()->types(), true ) && $original;
	$expect( Editor::settings( get_post( $draft ) )['layout-block-quick-add'] === $default, 'Enabled types should respect the site setting.' );
	$expect( ! Editor::settings( (object) array( 'post_type' => 'outside-layouts' ) )['layout-block-quick-add'], 'Shortcut escaped the configured post types.' );
	add_filter( 'siteorigin_layout_block_show_add_button', '__return_true' );
	$expect( Editor::settings( null )['layout-block-quick-add'], 'The shortcut filter could not opt in.' );
	remove_filter( 'siteorigin_layout_block_show_add_button', '__return_true' );
	add_filter( 'siteorigin_layout_block_show_add_button', '__return_false' );
	$expect( ! Editor::settings( get_post( $draft ) )['layout-block-quick-add'] && siteorigin_panels_setting( 'layout-block-quick-add' ) === $original, 'Hiding the shortcut must leave user settings alone.' );
	remove_filter( 'siteorigin_layout_block_show_add_button', '__return_false' );

	$doc = array(
		'grids'      => array( array( 'cells' => 1 ) ),
		'grid_cells' => array(
			array(
				'grid'   => 0,
				'weight' => 1,
			),
		),
		'widgets'    => array(
			array(
				'text'        => 'Tide chart &amp; forecast',
				'panels_info' => array(
					'grid'  => 0,
					'cell'  => 0,
					'class' => 'WP_Widget_Text',
				),
			),
		),
	);
	update_post_meta( $draft, 'panels_data', $doc );
	add_filter( 'widget_text', $counter );
	$box  = static function () use ( $draft ) {
		Admin::single()->render_meta_boxes( get_post( $draft ) );
	};
	$html = Html::capture( $box );
	$expect( strpos( $html, 'data-before-builder' ) !== false && strpos( $html, 'data-before-builder' ) < strpos( $html, 'data-so-post' ) && strpos( $html, 'data-so-post' ) < strpos( $html, 'data-after-builder' ), 'Classic editor hooks are out of order.' );
	$expect( preg_match( '/class="siteorigin-panels-preview-content"[^>]*>(.*?)<\/textarea>/s', $html, $body ) && strpos( $body[1], 'Tide chart' ) !== false, 'No text in the initial analysis snapshot.' );
	$expect( $executed === 0, 'The editor ran a live widget to build its initial snapshot.' );
	add_filter( 'siteorigin_panels_add_preview_content', '__return_false' );
	$expect( strpos( Html::capture( $box ), 'siteorigin-panels-preview-content' ) === false, 'The extension could not disable the preview.' );
	$expect( get_post_meta( $draft, 'panels_data', true ) === $doc, 'Reading the editor settings changed stored data.' );
} finally {
	remove_filter( 'siteorigin_panels_layout_tabs', '__return_empty_array' );
	remove_filter( 'siteorigin_panels_external_layout_directories', $provider );
	remove_filter( 'siteorigin_panels_layout_tabs', $menuFilter );
	remove_filter( 'siteorigin_panels_row_column_count_input', $countInput );
	remove_filter( 'siteorigin_panels_row_column_count_input', '__return_empty_string' );
	remove_filter( 'siteorigin_panels_layout_builder_supports', $restrict );
	remove_filter( 'siteorigin_panels_add_preview_content', '__return_false' );
	remove_filter( 'siteorigin_layout_block_show_add_button', '__return_true' );
	remove_filter( 'siteorigin_layout_block_show_add_button', '__return_false' );
	remove_filter( 'widget_text', $counter );
	remove_action( 'siteorigin_panels_before_interface', $start );
	remove_action( 'siteorigin_panels_metabox_end', $end );
	$GLOBALS['post']           = $prior;
	$GLOBALS['current_screen'] = $screen;
	wp_delete_post( $draft, true );
}
WP_CLI::success( "$checks classic and nested editor checks passed." );
