<?php
namespace SiteOrigin\Panels;

/** Load form integrations on Page Builder screens only. */
final class WidgetControls {
	public static function register() {
		add_filter( 'siteorigin_panels_editor_config', array( self::class, 'adminForms' ) );
		add_action( 'siteorigin_panel_enqueue_admin_scripts', array( self::class, 'enqueue' ) );
	}

	/** Recover the same inputs a provider would get from its form. This
	 * matters when a normalized preview is saved or an older page is copied.
	 * No provider validation or widget_update_callback is skipped.
	 */
	public static function formInput( \WP_Widget $widget, array $values, bool $stored ): array {
		if ( $widget instanceof \EM_Widget_Calendar ) {
			$values += array(
				'category'        => '',
				'scope'           => '',
				'calendar_size'   => '',
				'event_archetype' => '',
			);
			if ( empty( $values['long_events'] ) ) {
				unset( $values['long_events'] );
			} elseif ( defined( 'EM_VERSION' ) && EM_VERSION === '7.10.2' ) {
				// This release uses empty() on a submitted checkbox, and its
				// default when absent. A checked box needs a present empty value.
				$values['long_events'] = '';
			}
		} elseif ( $stored && $widget instanceof \Jetpack_Twitter_Timeline_Widget && isset( $values['chrome'] ) && is_array( $values['chrome'] ) ) {
			// Four controls represent visible sections. The saved list records
			// hidden sections, plus the positive transparent flag.
			$display          = array( 'noheader', 'nofooter', 'noborders', 'noscrollbar' );
			$flags            = array_filter( $values['chrome'], 'is_string' );
			$values['chrome'] = array_values( array_diff( $display, $flags ) );
			if ( in_array( 'transparent', $flags, true ) ) {
				$values['chrome'][] = 'transparent';
			}
		} elseif ( $stored && $widget instanceof \WPCOM_Widget_Facebook_LikeBox ) {
			// The form tests presence, including for the title link which
			// the widget always stores as a boolean.
			foreach ( array( 'link_title', 'show_faces', 'stream', 'cover', 'small_header' ) as $key ) {
				if ( empty( $values[ $key ] ) ) {
					unset( $values[ $key ] );
				}
			}
		} elseif ( $stored && $widget instanceof \Jetpack_Google_Translate_Widget && ( $values['title'] ?? null ) === false && isset( $widget->default_title ) ) {
			// The provider reserves false for its translated default. A user
			// who explicitly deleted the title has an empty string instead.
			$values['title'] = $widget->default_title;
		}
		return $values;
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
