<?php
/** A third-party widget that attaches its control script only during sidebar setup. */
namespace SiteOrigin\Panels\Tests\SidebarSetup;

if ( ! defined( 'ABSPATH' ) || wp_get_environment_type() !== 'local' || ! is_admin() ) {
	return;
}

add_action(
	'sidebar_admin_setup',
	static function () {
		wp_register_script( 'so-fixture-sidebar-form', false, array(), '1', true );
		wp_enqueue_script( 'so-fixture-sidebar-form' );
		$ready = did_action( 'siteorigin_panel_enqueue_admin_scripts' ) && ! doing_action( 'siteorigin_panel_enqueue_admin_scripts' );
		wp_add_inline_script( 'so-fixture-sidebar-form', 'window.soFormControl = (window.soFormControl || []).concat(' . wp_json_encode( (bool) $ready ) . ');' );
	}
);

add_action(
	'admin_footer',
	static function () {
		echo '<div hidden id="so-test-widget-setup" data-count="', (int) did_action( 'sidebar_admin_setup' ), '" data-editor="', esc_attr( get_current_screen()->is_block_editor() ? 'block' : 'classic' ), '"></div>';
	}
);
