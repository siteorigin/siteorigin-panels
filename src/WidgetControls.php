<?php
namespace SiteOrigin\Panels;

/** Load form integrations on Page Builder screens only. */
final class WidgetControls {
	public static function register() {
		add_filter( 'siteorigin_panels_editor_config', array( self::class, 'adminForms' ) );
		add_action( 'siteorigin_panel_enqueue_admin_scripts', array( self::class, 'enqueue' ) );
	}

	/** Black Studio's original Page Builder adapter reads panels_info from
	 * the submitted widget fields. The layout now stores that separately.
	 * Keep other extensions and standalone widget saves unchanged.
	 */
	public static function blackStudioUpdate( \WP_Widget $widget, array $input, array $previous ) {
		$hook    = 'black_studio_tinymce_widget_additional_fields';
		$exclude = static function ( $fields ) {
			return is_array( $fields ) ? array_filter(
				$fields,
				static function ( $name ) {
					return $name !== 'panels_info';
				}
			) : $fields;
		};
		add_filter( $hook, $exclude, PHP_INT_MAX );
		try {
			return $widget->update( $input, $previous );
		} finally {
			remove_filter( $hook, $exclude, PHP_INT_MAX );
		}
	}

	/** Some widgets install part of their form only during admin_init.
	 * Use the same checked admin endpoint as Widget Options for these forms.
	 */
	public static function adminForms( $config ) {
		if ( ! is_array( $config ) || isset( $config['widgetFormAjax'] ) ) {
			return $config;
		}
		$names = apply_filters( 'siteorigin_panels_admin_widget_forms', array( 'WP_Widget_Black_Studio_TinyMCE' ) );
		$only  = array();
		foreach ( (array) $names as $name ) {
			if ( is_string( $name ) && isset( $config['widgets'][ $name ] ) && Widgets::registered( $name ) ) {
				$only[] = $name;
			}
		}
		if ( $only ) {
			$config['widgetFormAjax'] = array(
				'url'   => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'siteorigin-widget-input' ),
				'only'  => array_values( array_unique( $only ) ),
			);
		}
		return $config;
	}

	/** Jetpack adds its Social Icons controls only to the Widgets screen
	 * and Customizer. Reuse the provider's registered widget and template.
	 */
	public static function enqueue() {
		if ( ! class_exists( 'Jetpack_Widget_Social_Icons', false ) ) {
			return;
		}
		$widget = Widgets::registered( 'Jetpack_Widget_Social_Icons' );
		if ( ! $widget instanceof \Jetpack_Widget_Social_Icons ) {
			return;
		}
		$assets   = array( $widget, 'enqueue_admin_scripts' );
		$template = array( $widget, 'render_admin_js' );
		if ( is_callable( $assets ) && false === has_action( 'admin_enqueue_scripts', $assets ) ) {
			$widget->enqueue_admin_scripts();
		}
		if ( is_callable( $template ) && false === has_action( 'admin_print_footer_scripts', $template ) ) {
			add_action( 'admin_print_footer_scripts', $template );
		}
	}
}
