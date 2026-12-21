<?php
/** A local extension supplying guidance even while its provider is off. */
namespace SiteOrigin\Panels\Tests\Recovery;

if ( ! defined( 'ABSPATH' ) || wp_get_environment_type() !== 'local' ) {
	return;
}

add_filter(
	'siteorigin_panels_text_widget_class',
	static function () {
		return 'wp_widget_custom_html';
	}
);

// Exercise the admin-only widget form transport in Gutenberg and REST in
// Classic. Generate the regular nonce for this authenticated editor session.
add_action(
	'siteorigin_panel_enqueue_admin_scripts',
	static function () {
		$screen = get_current_screen();
		if ( $screen && $screen->is_block_editor() ) {
			$config = array(
				'url'   => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'siteorigin-widget-input' ),
			);
			wp_add_inline_script( 'so-panels-admin', 'window.SiteOriginPanelsConfig.widgetFormAjax=' . wp_json_encode( $config ) . ';', 'after' );
		}
	}
);
add_filter(
	'siteorigin_panels_missing_widget_form',
	static function ( $html, $name, $values ) {
		if ( strcasecmp( $name, Ferry_Guide::class ) === 0 && isset( $values['port'] ) ) {
			$html .= '<p>Restore Ferry Guide to edit <strong>' . esc_html( $values['port'] ) . '</strong>.</p>';
			$html .= '<p><a href="' . esc_url( admin_url( 'plugins.php' ) ) . '">Review installed plugins</a></p>';
			// Replacement form elements must never submit instead of the unavailable widget.
			$html .= '<input type="hidden" name="port" value="Replacement">';
		}
		return $html;
	},
	10,
	3
);
