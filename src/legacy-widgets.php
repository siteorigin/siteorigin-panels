<?php
/**
 * Optional original widget family. Names and id_base values remain part of
 * the data format. Renderers use the current front-end stylesheet.
 */

use SiteOrigin\Panels\Historic;
use SiteOrigin\Panels\Widgets;
use SiteOrigin\Panels\Html;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/legacy-color.php';

abstract class SiteOrigin_Panels_Widget extends WP_Widget {
	public $origin_id;
	public $origin_form;
	public $sub_widgets = array();
	private $demo;

	public function __construct( $name = '', $widget_options = array(), $control_options = array(), $form = array(), $demo = array() ) {
		$key               = get_class( $this );
		$slug              = Historic::WIDGETS[ $key ] ?? sanitize_title( $key );
		$this->origin_id   = $slug;
		$this->origin_form = $form ?: Historic::fields( $slug );
		$this->demo        = $demo;
		$prefix            = strpos( $key, 'SiteOrigin_Panels_Widgets_' ) === 0 ? 'siteorigin-panels-' : 'origin_';
		parent::__construct( $prefix . $slug, $name ?: ( Historic::names()[ $slug ] ?? $slug ), $widget_options, $control_options );
	}

	public function form( $instance ) {
		foreach ( $this->origin_form as $field => $item ) {
			$id         = $this->get_field_id( $field );
			$name       = $this->get_field_name( $field );
			$value      = $instance[ $field ] ?? $item['default'] ?? '';
			$value      = is_scalar( $value ) ? $value : '';
			$attributes = Html::attributes(
				array(
					'id'    => $id,
					'name'  => $name,
					'class' => 'widefat',
				)
			);
			echo '<p><label for="', esc_attr( $id ), '">', esc_html( $item['label'] ?? $field ), '</label> ';
			switch ( $item['type'] ?? 'text' ) {
				case 'checkbox':
					echo '<input type="hidden" name="', esc_attr( $name ), '" value="0"><input type="checkbox" id="', esc_attr( $id ),
						'" name="', esc_attr( $name ), '" value="1"', checked( ! empty( $value ), true, false ), '>';
					break;
				case 'select':
					echo '<select', $attributes, '>';
					$options = (array) ( $item['options'] ?? array() );
					if ( $value && ! isset( $options[ $value ] ) ) {
						$options[ $value ] = $value;
					}
					foreach ( $options as $key => $label ) {
						echo '<option value="', esc_attr( $key ), '"', selected( $value, $key, false ), '>', esc_html( $label ), '</option>';
					}
					echo '</select>';
					break;
				case 'textarea':
					echo '<textarea', $attributes, ' rows="4">', esc_textarea( $value ), '</textarea>';
					break;
				default:
					echo '<input type="', ( $item['type'] ?? 'text' ) === 'number' ? 'number' : 'text', '"', $attributes,
						' value="', esc_attr( $value ), '">';
			}
			echo '</p>';
		}
	}

	public function update( $new_instance, $old_instance ) {
		return Historic::clean( $this->origin_form, (array) $new_instance ) + (array) $old_instance;
	}

	public function widget( $args, $instance ) {
		if ( ! empty( $instance['title'] ) ) {
			$instance['title'] = apply_filters( 'widget_title', $instance['title'], $instance, $this->id_base );
		}
		$output = Historic::render( $this->origin_id, (array) $instance );
		if ( $output ) {
			wp_enqueue_style( 'siteorigin-panels-front' );
			echo $args['before_widget'] ?? '', $output, $args['after_widget'] ?? '';
		}
	}

	public function add_sub_widget( $id, $name, $class ) {
		$this->sub_widgets[ $id ] = array( $name, $class );
	}

	public function sub_widget( $id, $instance ) {
		$widget = Widgets::resolve( $this->sub_widgets[ $id ][1] ?? '' );
		if ( $widget && $widget !== $this ) {
			$widget->widget( array(), $instance );
		}
	}

	public function get_styles() {
		return array( 'simple' => __( 'Simple', 'siteorigin-panels' ) );
	}

	public function get_style_presets( $style_id ) {
		return $style_id === 'simple' ? array_fill_keys( array_merge( array( 'clean' ), array_keys( Historic::COLORS ) ), array() ) : array();
	}

	public function create_css( $style, $preset ) {
		$color = Historic::COLORS[ $preset ] ?? null;
		if ( $style !== 'simple' || ! $color ) {
			return '';
		}
		return '.origin-widget-' . sanitize_html_class( $this->origin_id ) . '-simple-' . $preset . '{--so-historic-color:' . $color . '}';
	}

	public function clear_css_cache( $style, $preset ) {
		// The stylesheet is shared and the visual values travel with the widget.
		delete_site_transient( 'origin_wcss:' . sanitize_key( $this->origin_id . '-' . $style . '-' . $preset ) );
	}

	public function render_demo( $args = array() ) {
		$this->widget( $args, $this->demo );
	}
}

class SiteOrigin_Panels_Widget_Button extends SiteOrigin_Panels_Widget {}
class SiteOrigin_Panels_Widget_Animated_Image extends SiteOrigin_Panels_Widget {}
class SiteOrigin_Panels_Widget_Call_To_Action extends SiteOrigin_Panels_Widget {}
class SiteOrigin_Panels_Widget_Price_Box extends SiteOrigin_Panels_Widget {}
class SiteOrigin_Panels_Widget_Testimonial extends SiteOrigin_Panels_Widget {}
class SiteOrigin_Panels_Widget_List extends SiteOrigin_Panels_Widget {
	public static function create_list( $text ) {
		return Historic::items( $text );
	}
}
class SiteOrigin_Panels_Widgets_Gallery extends SiteOrigin_Panels_Widget {}
class SiteOrigin_Panels_Widgets_Image extends SiteOrigin_Panels_Widget {}
class SiteOrigin_Panels_Widgets_Video extends SiteOrigin_Panels_Widget {}
class SiteOrigin_Panels_Widgets_EmbeddedVideo extends SiteOrigin_Panels_Widget {}

function origin_widgets_init() {
	foreach ( Historic::WIDGETS as $class => $slug ) {
		register_widget( $class );
	}
}

function origin_widgets_generate_css( $class, $style, $preset, $version = null ) {
	$widget = Widgets::registered( $class );
	return $widget instanceof SiteOrigin_Panels_Widget ? $widget->create_css( $style, $preset ) : '';
}

function origin_widgets_enqueue( $prefix ) {
	if ( $prefix === 'widgets.php' ) {
		wp_enqueue_style( 'siteorigin-panels-front' );
	}
}

function origin_widgets_footer_css() {
	wp_print_styles( array( 'siteorigin-panels-front' ) );
}
