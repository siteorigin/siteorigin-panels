<?php
/** Legacy Ajax entry points can still be used by extensions on the old editor. */
defined( 'ABSPATH' ) || exit;

function siteorigin_panels_wp_rocket_remove_widget_purge() {
	remove_filter( 'widget_update_callback', 'rocket_widget_update_callback', 10 );
}

function siteorigin_panels_wp_rocket_skip_preview_purge() {
	if ( ! wp_doing_ajax() ) {
		if ( ! empty( $_POST['live_editor_panels_data'] ) && ! empty( $_GET['siteorigin_panels_live_editor'] ) ) {
			add_action( 'template_redirect', 'siteorigin_panels_wp_rocket_remove_widget_purge' );
		}
		return;
	}
	$action = $_REQUEST['action'] ?? null;
	if ( is_string( $action ) && preg_match( '/^so_panels_(?:builder_content(?:_json)?|(?:get|import)_layout|(?:layout_block|live_editor)_preview)\z/', $action ) ) {
		siteorigin_panels_wp_rocket_remove_widget_purge();
	}
}
