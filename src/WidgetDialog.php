<?php
namespace SiteOrigin\Panels;

/** Public groups stay filterable and reflect the widgets registered on the current site. */
final class WidgetDialog {
	public static function single(): self {
		static $instance;
		if ( ! $instance ) {
			$instance = new self();
		}
		return $instance;
	}

	public function __construct() {
		add_filter( 'siteorigin_panels_widgets', array( $this, 'add_recommended_widgets' ), 5 );
		add_filter( 'siteorigin_panels_widget_dialog_tabs', array( $this, 'add_widgets_dialog_tabs' ), 1 );
	}

	public function add_recommended_widgets( $widgets ) {
		if ( ! is_array( $widgets ) ) {
			return array();
		}
		foreach ( $widgets as $class => $entry ) {
			if ( ! is_array( $entry ) || ! is_string( $class ) ) {
				continue;
			}
			$groups = array_filter( (array) ( $entry['groups'] ?? array() ), 'is_string' );
			if ( strpos( $class, 'SiteOrigin_Panels_' ) === 0 ) {
				$groups[] = 'panels';
			}
			if ( ! empty( $entry['isBundle'] ) ) {
				$groups[] = 'so-widgets-bundle';
			}
			if ( $class === 'WP_Widget_Black_Studio_TinyMCE' && siteorigin_panels_setting( 'recommended-widgets' ) ) {
				$groups[] = 'recommended';
			}
			if ( strpos( $class, 'WC_' ) === 0 || stripos( $class, 'WooCommerce' ) !== false ) {
				$groups[] = 'woocommerce';
			}
			if ( strpos( $class, 'BBP_' ) === 0 || stripos( $class, 'bbpress' ) !== false ) {
				$groups[] = 'bbpress';
			}
			if ( stripos( $class, 'jetpack' ) !== false || ( is_string( $entry['title'] ?? null ) && stripos( $entry['title'], 'jetpack' ) !== false ) ) {
				$groups[] = 'jetpack';
			}
			$widgets[ $class ]['groups'] = array_values( array_unique( $groups ) );
		}
		return $widgets;
	}

	public function add_widgets_dialog_tabs( $tabs ) {
		$tabs   = (array) $tabs;
		$tabs[] = array(
			'title'  => __( 'All widgets', 'siteorigin-panels' ),
			'filter' => array(
				'installed' => true,
				'groups'    => '',
			),
		);
		$sets   = array(
			'so-widgets-bundle' => __( 'Widgets Bundle', 'siteorigin-panels' ),
			'panels'            => __( 'Page Builder', 'siteorigin-panels' ),
			'wordpress'         => 'WordPress',
		);
		if ( class_exists( 'WooCommerce' ) ) {
			$sets['woocommerce'] = 'WooCommerce';
		}
		if ( class_exists( 'Jetpack' ) ) {
			$sets['jetpack'] = 'Jetpack';
		}
		if ( function_exists( 'bbpress' ) ) {
			$sets['bbpress'] = 'bbPress';
		}
		foreach ( $sets as $group => $label ) {
			$tab = array(
				'title'  => $label,
				'filter' => array( 'groups' => array( $group ) ),
			);
			if ( $group === 'so-widgets-bundle' && siteorigin_panels_setting( 'recommended-widgets' ) && current_user_can( 'manage_options' ) ) {
				if ( class_exists( 'SiteOrigin_Widgets_Bundle' ) ) {
					$tab['message'] = __( 'Enable more widgets under Plugins → SiteOrigin Widgets.', 'siteorigin-panels' );
				} elseif ( current_user_can( 'install_plugins' ) ) {
					$tab['message'] = __( 'Find SiteOrigin Widgets Bundle under Plugins → Add Plugin.', 'siteorigin-panels' );
				}
			}
			$tabs[] = $tab;
		}
		return $tabs;
	}
}
