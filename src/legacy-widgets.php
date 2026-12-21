<?php
/**
 * Optional original widget family. Names and id_base values remain part of
 * the data format. Renderers use the current front-end stylesheet.
 */

use SiteOrigin\Panels\Historic;
use SiteOrigin\Panels\Widgets;
use SiteOrigin\Panels\WidgetSnapshots;
use SiteOrigin\Panels\Html;
use SiteOrigin\Panels\LegacyFiles;
use SiteOrigin\Panels\LegacyPresets;
use SiteOrigin\Panels\LoopQuery;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/legacy-color.php';

abstract class SiteOrigin_Panels_Widget extends WP_Widget {
	protected $origin_id;
	public $form_args;
	public $sub_widgets;
	protected $demo;

	public function __construct( $name = '', $widget_options = array(), $control_options = array(), $form = array(), $demo = array() ) {
		$key               = get_class( $this );
		$slug              = Historic::WIDGETS[ $key ] ?? sanitize_key( str_replace( '_', '-', preg_replace( '/^SiteOrigin_Panels_Widget_/', '', $key ) ) );
		$this->origin_id   = $slug;
		$this->form_args   = $form ?: Historic::fields( $slug );
		$this->sub_widgets = $this->sub_widgets ?? array();
		$this->demo        = $demo;
		if ( isset( $this->form_args['origin_style_button'] ) ) {
			$this->add_sub_widget( 'button', __( 'Button', 'siteorigin-panels' ), 'SiteOrigin_Panels_Widget_Button' );
		}
		if ( isset( $this->form_args['origin_style_list'] ) ) {
			$this->add_sub_widget( 'list', __( 'Feature List', 'siteorigin-panels' ), 'SiteOrigin_Panels_Widget_List' );
		}
		$prefix = strpos( $key, 'SiteOrigin_Panels_Widgets_' ) === 0 ? 'siteorigin-panels-' : 'origin_';
		parent::__construct( $prefix . $slug, $name ?: ( Historic::names()[ $slug ] ?? $slug ), $widget_options, $control_options );
	}

	public function form( $instance ) {
		$fields = $this->form_args;
		if ( $this->origin_id === 'gallery' ) {
			// Themes and widgets can register these after widgets_init.
			foreach ( array_keys( wp_get_additional_image_sizes() ) as $size ) {
				$fields['size']['options'][ $size ] = $size;
			}
			$types                     = apply_filters( 'siteorigin_panels_gallery_types', array() );
			$fields['size']['default'] = apply_filters( 'siteorigin_panels_gallery_default_size', '' );
			$fields['type']['default'] = apply_filters( 'siteorigin_panels_gallery_default_type', '' );
			if ( is_array( $types ) && $types ) {
				$fields['type']['type']    = 'select';
				$fields['type']['options'] = array( '' => __( 'Default', 'siteorigin-panels' ) ) + array_filter( $types, 'is_string' );
			}
		}
		$plain = array_filter(
			$fields,
			static function ( $key ) {
				return strpos( $key, 'origin_style' ) !== 0;
			},
			ARRAY_FILTER_USE_KEY
		);
		$this->controls( $plain, $instance );
		if ( strpos( get_class( $this ), 'SiteOrigin_Panels_Widgets_' ) === 0 ) {
			return;
		}
		$instance['origin_style'] = $instance['origin_style'] ?? $this->widget_options['default_style'] ?? false;
		do_action( 'siteorigin_panels_widget_before_styles', $this, $instance );
		$this->styleField( 'origin_style', __( 'Style', 'siteorigin-panels' ), $this, $instance );
		do_action( 'siteorigin_panels_widget_before_substyles', $this, $instance );
		foreach ( $this->sub_widgets as $slot => $details ) {
			$child = Widgets::resolve( $details[1] );
			if ( $child instanceof self && $child !== $this ) {
				$field              = 'origin_style_' . $slot;
				$instance[ $field ] = $instance[ $field ] ?? $this->widget_options[ 'default_style_' . $slot ] ?? false;
				$this->styleField( $field, $fields[ $field ]['label'] ?? $details[0], $child, $instance );
			}
		}
		do_action( 'siteorigin_panels_widget_after_styles', $this, $instance );
	}

	private function styleField( $field, $label, $provider, $instance ) {
		$choices = LegacyPresets::choices( $provider );
		if ( $choices || ! empty( $instance[ $field ] ) ) {
			$spec = array(
				'label'   => $label,
				'type'    => 'select',
				'options' => $choices,
			);
			$this->controls( array( $field => $spec ), $instance );
		}
	}

	private function controls( $fields, $instance ) {
		foreach ( $fields as $field => $item ) {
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

	public function update( $new, $old ) {
		// A block may arrive without an old instance, for example when pasted
		// from the original editor. Keep extension keys on this first save too.
		$fields = (array) $new;
		$extra  = array_diff_key( $fields, $this->form_args, array_flip( WidgetSnapshots::EMULATOR_KEYS ), array( 'panels_info' => true ) );
		$clean  = Historic::clean( $this->form_args, $fields );
		if ( $this->origin_id === 'gallery' && ! empty( $clean['ids'] ) && ctype_digit( (string) $clean['ids'] ) ) {
			$clean['ids'] = (int) $clean['ids'];
		}
		if ( $this->origin_id === 'video' && isset( $clean['autoplay'] ) ) {
			$clean['autoplay'] = (int) $clean['autoplay'];
		}
		return $clean + Widgets::clean( $extra ) + (array) $old;
	}

	public function widget( $args, $instance ) {
		$instance = (array) $instance;
		foreach ( $this->form_args as $key => $definition ) {
			if ( ! isset( $instance[ $key ] ) && isset( $definition['default'] ) ) {
				$instance[ $key ] = $definition['default'];
			}
		}
		if ( ! empty( $instance['title'] ) ) {
			$instance['title'] = apply_filters( 'widget_title', $instance['title'], $instance, $this->id_base );
		}
		if ( is_callable( array( $this, 'enqueue_scripts' ) ) ) {
			$this->enqueue_scripts();
		}
		$output = $this->theme( $args, $instance );
		if ( $output === null ) {
			$output = Historic::render( $this->origin_id, $instance, false, $this, (array) $args );
		}
		if ( $output ) {
			wp_enqueue_style( 'siteorigin-panels-front' );
			echo $args['before_widget'] ?? '', $output, $args['after_widget'] ?? '';
		}
	}

	/** Load only a template selected by the installed theme's style metadata. */
	private function theme( $args, array $instance ) {
		if ( strpos( get_class( $this ), 'SiteOrigin_Panels_Widgets_' ) === 0 ) {
			return null;
		}
		list( $style, $preset ) = LegacyPresets::split( $instance['origin_style'] ?? '' );
		$details                = $style === 'default' ? array() : $this->get_style_data( $style );
		$template               = $details['Template'] ?? 'default';
		if ( ! is_string( $template ) || ! preg_match( '/^[a-z0-9_-]+\z/i', $template ) ) {
			$template = 'default';
		}
		$source = $this->origin_id . '/styles/' . $style . '.css';
		foreach ( static::get_widget_folders() as $directory => $uri ) {
			$file = LegacyFiles::file( $directory, $source );
			if ( $file ) {
				$handle = sanitize_key( 'origin-' . $this->origin_id . '-' . $style );
				wp_enqueue_style( $handle, esc_url_raw( $uri . '/' . $source ), array(), (string) filemtime( $file ) );
				break;
			}
		}
		$file = LegacyFiles::program( $this->get_widget_paths(), $this->origin_id . '/tpl/' . $template . '.php' );
		if ( ! $file ) {
			return null;
		}
		$body = Html::capture(
			function () use ( $file, $args, $instance, $style, $preset ) {
				include $file;
			}
		);
		return Historic::decorate( $this->origin_id, $body, $instance, $this );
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
		$names = array( 'simple' => true );
		foreach ( $this->get_widget_paths() as $root ) {
			$path = $root . '/' . $this->origin_id . '/styles';
			if ( ! is_dir( $path ) || ! is_readable( $path ) ) {
				continue;
			}
			foreach ( (array) scandir( $path ) as $file ) {
				if ( preg_match( '/^([a-z0-9_-]+)\.(?:css|less)\z/i', $file, $match ) ) {
					$names[ $match[1] ] = true;
				}
			}
		}
		$styles = array();
		foreach ( array_keys( $names ) as $name ) {
			$details = $this->get_style_data( $name );
			if ( $details ) {
				$styles[ $name ] = $details;
			}
		}
		return $styles;
	}

	public function get_style_data( $name ) {
		return is_string( $name ) ? LegacyPresets::styleData( $this->get_widget_paths(), $this->origin_id, $name ) : false;
	}

	public static function get_widget_folders() {
		return LegacyFiles::folders( false );
	}

	public static function get_image_folders() {
		return LegacyFiles::folders( true );
	}

	public function get_widget_paths() {
		return array_keys( static::get_widget_folders() );
	}

	/** Theme widgets may add the original six query fields to a custom form. */
	public function add_post_query_fields() {
		$choices = static function ( $label, $items ) {
			return array(
				'type'    => 'select',
				'label'   => $label,
				'options' => $items,
			);
		};
		$types   = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			$types[ $type->name ] = $type->labels->name;
		}
		$this->form_args['query_post_type']      = $choices( __( 'Post type', 'siteorigin-panels' ), $types );
		$this->form_args['query_posts_per_page'] = array(
			'label'   => __( 'Posts per page', 'siteorigin-panels' ),
			'type'    => 'number',
			'default' => 10,
		);
		$this->form_args['query_orderby']        = $choices(
			__( 'Order by', 'siteorigin-panels' ),
			array(
				'none'          => __( 'None', 'siteorigin-panels' ),
				'ID'            => __( 'Post ID', 'siteorigin-panels' ),
				'author'        => __( 'Author', 'siteorigin-panels' ),
				'name'          => __( 'Name', 'siteorigin-panels' ),
				'title'         => __( 'Title', 'siteorigin-panels' ),
				'date'          => __( 'Date', 'siteorigin-panels' ),
				'modified'      => __( 'Modified', 'siteorigin-panels' ),
				'parent'        => __( 'Parent', 'siteorigin-panels' ),
				'rand'          => __( 'Random', 'siteorigin-panels' ),
				'comment_count' => __( 'Comment count', 'siteorigin-panels' ),
				'menu_order'    => __( 'Menu order', 'siteorigin-panels' ),
			)
		);
		$this->form_args['query_order']          = $choices(
			__( 'Order', 'siteorigin-panels' ),
			array(
				'DESC' => __( 'Descending', 'siteorigin-panels' ),
				'ASC'  => __( 'Ascending', 'siteorigin-panels' ),
			)
		);
		$this->form_args['query_sticky']         = $choices(
			__( 'Sticky posts', 'siteorigin-panels' ),
			array(
				''        => __( 'Default', 'siteorigin-panels' ),
				'ignore'  => __( 'Ignore sticky status', 'siteorigin-panels' ),
				'exclude' => __( 'Exclude sticky posts', 'siteorigin-panels' ),
				'only'    => __( 'Only sticky posts', 'siteorigin-panels' ),
			)
		);
		$this->form_args['query_additional']     = array(
			'type'  => 'text',
			'label' => __( 'Additional arguments', 'siteorigin-panels' ),
		);
	}

	public static function get_query_posts( $instance ) {
		$values = array();
		foreach ( (array) $instance as $key => $value ) {
			if ( strpos( $key, 'query_' ) === 0 ) {
				$values[ substr( $key, 6 ) ] = $value;
			}
		}
		$loop             = LoopQuery::run( LoopQuery::args( $values, $pagination, false ) );
		$loop->posts      = array_values( array_filter( (array) $loop->posts, array( 'SiteOrigin_Panels_Widgets_PostLoop', 'viewer_can_read' ) ) );
		$loop->post_count = count( $loop->posts );
		$loop->post       = $loop->posts[0] ?? null;
		$loop->rewind_posts();
		return $loop;
	}

	public function get_style_presets( $style_id ) {
		return is_string( $style_id ) ? LegacyPresets::presets( $this->get_widget_paths(), $this->origin_id, $style_id ) : array();
	}

	public function create_css( $style, $preset ) {
		if ( ! is_string( $style ) || ! is_string( $preset ) || LegacyPresets::split( $style . ':' . $preset ) !== array( $style, $preset ) ) {
			return '';
		}
		$variables = $this->get_style_presets( $style )[ $preset ] ?? null;
		$css       = is_array( $variables ) ? LegacyPresets::properties( $this->origin_id, $variables ) : '';
		return $css === '' ? '' : '.origin-widget-' . sanitize_html_class( $this->origin_id ) . '-' . $style . '-' . $preset . '{' . $css . '}';
	}

	public function clear_css_cache( $style, $preset ) {
		// The stylesheet is shared and the visual values travel with the widget.
		delete_site_transient( 'origin_wcss:' . sanitize_key( $this->origin_id . '-' . $style . '-' . $preset ) );
	}

	public function render_demo( $args = array() ) {
		$this->widget( $args, $this->demo );
	}
}

class SiteOrigin_Panels_Widget_Button extends SiteOrigin_Panels_Widget {
	public function widget_classes( $classes, $instance ) {
		$alignment = $instance['align'] ?? '';
		$classes[] = 'align-' . ( in_array( $alignment, array( 'left', 'right', 'center', 'justify' ), true ) ? $alignment : 'none' );
		return $classes;
	}
}
class SiteOrigin_Panels_Widget_Animated_Image extends SiteOrigin_Panels_Widget {
	public function enqueue_scripts() {
		// Scroll-driven animation and reduced motion are both handled in CSS.
		wp_enqueue_style( 'siteorigin-panels-front' );
	}
}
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
		if ( strpos( $class, 'SiteOrigin_Panels_Widget_' ) === 0 ) {
			register_widget( $class );
		}
	}
}

function siteorigin_panels_widgets_init() {
	foreach ( Historic::WIDGETS as $class => $slug ) {
		if ( strpos( $class, 'SiteOrigin_Panels_Widgets_' ) === 0 ) {
			register_widget( $class );
		}
	}
}

function siteorigin_panels_video_shortcode( $atts ) {
	$values = (array) $atts;
	if ( ! empty( $values['src'] ) ) {
		$values['url'] = $values['src'];
	}
	if ( ! is_string( $values['url'] ?? null ) || ! $values['url'] ) {
		return '';
	}
	return Historic::render( 'video', $values );
}

/** Explicit conversion for clients of the early migration tool. Reading a page never migrates it. */
function siteorigin_panels_legacy_widget_migration( $panels_data ) {
	if ( ! is_array( $panels_data['widgets'] ?? null ) ) {
		return $panels_data;
	}
	foreach ( $panels_data['widgets'] as $number => $widget ) {
		$class = $widget['panels_info']['class'] ?? '';
		if ( $class === 'SiteOrigin_Panels_Widgets_Gallery' ) {
			$gallery    = Historic::clean( Historic::fields( 'gallery' ), $widget );
			$attributes = '';
			foreach ( $gallery as $name => $value ) {
				if ( $value !== '' && preg_match( '/^[a-z0-9_,.-]+\z/i', (string) $value ) ) {
					$attributes .= ' ' . $name . '="' . $value . '"';
				}
			}
			$content = '[gallery' . $attributes . ']';
		} elseif ( $class === 'SiteOrigin_Panels_Widgets_Image' ) {
			$content = Historic::render( 'image', $widget, true );
			if ( $content === '' ) {
				continue;
			}
		} else {
			continue;
		}
		$widget['panels_info']['class']    = 'SiteOrigin_Widget_Editor_Widget';
		$panels_data['widgets'][ $number ] = array(
			'title'  => '',
			'type'   => 'visual',
			'filter' => '1',
			'text'   => $content,
		) + $widget;
	}
	return $panels_data;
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
