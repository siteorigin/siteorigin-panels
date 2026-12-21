<?php
namespace SiteOrigin\Panels;

/** Companion controls for themes and add-ons that still request a PHP form. */
trait StyleForms {
	public static function get_image_sizes() {
		global $_wp_additional_image_sizes;
		$items = array(
			'full'  => __( 'Full', 'siteorigin-panels' ),
			'thumb' => __( 'Thumbnail (Theme-defined)', 'siteorigin-panels' ),
		);
		if ( function_exists( 'wp_get_registered_image_subsizes' ) ) {
			$items += wp_get_registered_image_subsizes();
		} elseif ( function_exists( 'get_intermediate_image_sizes' ) ) {
			foreach ( get_intermediate_image_sizes() as $name ) {
				if ( isset( $_wp_additional_image_sizes[ $name ] ) ) {
					$items[ $name ] = $_wp_additional_image_sizes[ $name ];
				} elseif ( in_array( $name, array( 'thumbnail', 'medium', 'medium_large', 'large' ), true ) ) {
					$items[ $name ] = array(
						'width'  => get_option( $name . '_size_w' ),
						'height' => get_option( $name . '_size_h' ),
						'crop'   => (bool) get_option( $name . '_crop' ),
					);
				}
			}
		}
		return (array) apply_filters( 'siteorigin_panels_image_sizes', $items );
	}

	public static function sizeLabels(): array {
		$labels = array();
		foreach ( self::get_image_sizes() as $key => $size ) {
			if ( is_string( $size ) ) {
				$labels[ $key ] = $size;
			} elseif ( is_array( $size ) ) {
				$title          = ucwords( str_replace( array( '_', '-' ), ' ', $key ) );
				$labels[ $key ] = sprintf( '%s (%dx%d)', $title, $size['width'] ?? 0, $size['height'] ?? 0 );
			}
		}
		return $labels;
	}

	public static function sort_fields( $a, $b ) {
		return ( $a['priority'] ?? 10 ) <=> ( $b['priority'] ?? 10 );
	}

	public function action_style_form() {
		check_ajax_referer( 'panels_action', '_panelsnonce' );
		$id = is_scalar( $_REQUEST['postId'] ?? null ) ? absint( $_REQUEST['postId'] ) : 0;
		if ( $id ? ! current_user_can( 'edit_post', $id ) : ! ( current_user_can( 'edit_posts' ) || current_user_can( 'edit_theme_options' ) || current_user_can( 'edit_pages' ) ) ) {
			wp_die( esc_html__( 'You cannot edit this layout.', 'siteorigin-panels' ), '', 403 );
		}
		$scope = $_REQUEST['type'] ?? '';
		if ( ! in_array( $scope, array( 'row', 'cell', 'widget' ), true ) ) {
			wp_die( esc_html__( 'Choose a row, column or widget.', 'siteorigin-panels' ), '', 400 );
		}
		$args   = Layout::decode( wp_unslash( $_POST['args'] ?? array() ) ) ?: array();
		$styles = is_array( $_REQUEST['style'] ?? null ) ? wp_unslash( $_REQUEST['style'] ) : array();
		$this->render_styles_fields( $scope, '', '', self::currentStyles( $styles, $id, $scope, $args ), $id, $args );
		wp_die();
	}

	private static function currentStyles( array $styles, $id, $scope, array $args ): array {
		$styles = apply_filters( 'siteorigin_panels_general_current_styles', $styles, $id, $scope, $args );
		return (array) apply_filters( 'siteorigin_panels_general_current_styles_' . $scope, $styles, $id, $args );
	}

	/** A toggle stores each child as a separate, prefixed value. */
	private static function renderers( array $fields, string $prefix = '' ): \Generator {
		foreach ( $fields as $key => $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$id   = $prefix . $key;
			$type = $field['type'] ?? 'text';
			if ( 'toggle' === $type && is_array( $field['fields'] ?? null ) ) {
				yield from self::renderers( $field['fields'], $id . '_' );
			} elseif ( is_string( $type ) && has_filter( 'siteorigin_panels_style_field_' . $type ) !== false ) {
				yield $id => $field + array( 'type' => $type );
			}
		}
	}

	public static function formTypes( array $definitions ): array {
		$types = array();
		foreach ( $definitions as $fields ) {
			foreach ( self::renderers( $fields ) as $field ) {
				$types[ $field['type'] ] = $field['type'];
			}
		}
		return array_values( $types );
	}

	/**
	 * Premium 1 registers two select fields differently for a slider frame.
	 * Resolve just those definitions on sites with both providers. The
	 * current add-on handles the context in the editor without a PHP pass.
	 */
	public static function sliderFields( array $definitions, int $id, array $context ): array {
		$context['builderType'] = 'layout_slider_builder';
		$changes                = array();
		foreach ( $definitions as $scope => $base ) {
			if ( ! isset( $base['animation_type'], $base['animation_event'] )
				|| isset( $base['animation_event']['options']['slide_display'] )
				|| isset( $base['animation_type_slide_out'] ) ) {
				continue;
			}
			if ( ! Widgets::registered( 'SiteOrigin_Widget_LayoutSlider_Widget' ) ) {
				break;
			}
			$fields = self::fields( $scope, $id, $context );
			foreach ( array( 'animation_event', 'animation_type_slide_out' ) as $key ) {
				if ( 'select' === ( $fields[ $key ]['type'] ?? '' ) && $fields[ $key ] !== ( $base[ $key ] ?? null ) ) {
					$changes[ $scope ][ $key ] = $fields[ $key ];
				}
			}
		}
		return $changes;
	}

	/** Only site-registered fields may select a PHP callback. */
	public static function controls( string $scope, int $id, array $args, array $styles ): array {
		$current = self::currentStyles( $styles, $id, $scope, $args );
		$fields  = self::fields( $scope, $id, $args );
		$forms   = array();
		foreach ( self::renderers( $fields ) as $key => $field ) {
			$value = $current[ $key ] ?? $field['default'] ?? '';
			$level = ob_get_level();
			ob_start();
			try {
				$control = self::custom( $field, $key, $value, $current );
				$html    = ob_get_contents() . ( is_string( $control ) ? $control : '' );
				if ( trim( $html ) !== '' ) {
					$forms[ $key ] = $html;
				}
			} finally {
				while ( ob_get_level() > $level ) {
					if ( ! ob_end_clean() ) {
						break;
					}
				}
			}
		}
		return $forms;
	}

	private static function custom( $field, $id, $value, $styles ) {
		$type = $field['type'] ?? 'text';
		return apply_filters( 'siteorigin_panels_style_field_' . $type, $field, 'style[' . $id . ']', $value, $id, $styles );
	}

	public function render_styles_fields( $section, $before = '', $after = '', $current = array(), $post_id = 0, $args = array() ) {
		$fields = self::fields( $section, $post_id, (array) $args );
		if ( ! $fields ) {
			return false;
		}
		$groups = self::groups( $section, $post_id, (array) $args );
		uasort( $fields, array( self::class, 'sort_fields' ) );
		uasort( $groups, array( self::class, 'sort_fields' ) );
		$sections = array();
		foreach ( $fields as $id => $field ) {
			$key                     = $field['group'] ?? 'theme';
			$sections[ $key ][ $id ] = $field;
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array( 'name' => $key );
			}
		}
		echo wp_kses_post( $before );
		foreach ( $groups as $key => $group ) {
			if ( empty( $sections[ $key ] ) ) {
				continue;
			}
			echo '<fieldset class="style-section" data-group="', esc_attr( $key ), '"><legend>', esc_html( $group['name'] ?? $key ), '</legend>';
			foreach ( $sections[ $key ] as $id => $field ) {
				echo '<div class="style-field" data-field="', esc_attr( $id ), '"><label>', esc_html( $field['label'] );
				$this->render_style_field( $field, $current[ $id ] ?? $field['default'] ?? '', $id, $current );
				echo '</label>';
				if ( ! empty( $field['description'] ) ) {
					echo '<p class="description">', wp_kses_post( $field['description'] ), '</p>';
				}
				echo '</div>';
			}
			echo '</fieldset>';
		}
		echo wp_kses_post( $after );
		return true;
	}

	public function render_style_field( $field, $current, $field_id, $current_styles ) {
		$name  = 'style[' . $field_id . ']';
		$type  = $field['type'] ?? 'text';
		$value = is_scalar( $current ) ? (string) $current : '';
		echo '<span class="style-input-wrapper">';
		if ( in_array( $type, array( 'image_size', 'radio', 'select', 'multi-select' ), true ) ) {
			$multiple = $type === 'multi-select';
			$allowed  = $type === 'image_size' ? self::sizeLabels() : ( $field['options'] ?? array() );
			echo '<select name="', esc_attr( $name ), $multiple ? '[]" multiple' : '"', '>';
			foreach ( $allowed as $key => $label ) {
				if ( ! is_scalar( $label ) ) {
					continue;
				}
				echo '<option value="', esc_attr( $key ), '"';
				selected( $multiple ? in_array( $key, (array) $current, true ) : $value, $multiple ? true : $key );
				echo '>', esc_html( $label ), '</option>';
			}
			echo '</select>';
		} elseif ( $type === 'checkbox' || $type === 'toggle' ) {
			echo '<input type="checkbox" name="', esc_attr( $name ), '" value="1" ';
			checked( ! empty( $current ) );
			echo '>';
			if ( $type === 'toggle' ) {
				foreach ( (array) ( $field['fields'] ?? array() ) as $child => $item ) {
					$id = $field_id . '_' . $child;
					echo '<span>', esc_html( $item['label'] ?? $item['name'] ?? $child ), '</span>';
					$this->render_style_field( $item, $current_styles[ $id ] ?? $item['default'] ?? '', $id, $current_styles );
				}
			}
		} elseif ( $type === 'code' || $type === 'textarea' ) {
			echo '<textarea name="', esc_attr( $name ), '">', esc_textarea( $value ), '</textarea>';
		} else {
			$custom = self::custom( $field, $field_id, $current, $current_styles );
			if ( is_string( $custom ) ) {
				// Trusted field renderers supply complete controls, like WP_Widget::form().
				echo $custom;
			} else {
				$input = array(
					'number' => 'number',
					'url'    => 'url',
					'slider' => 'range',
				);
				echo '<input type="', esc_attr( $input[ $type ] ?? 'text' ), '" name="', esc_attr( $name ), '" value="', esc_attr( $value ), '"';
				foreach ( array( 'min', 'max', 'step', 'placeholder' ) as $attr ) {
					if ( isset( $field[ $attr ] ) ) {
						echo ' ', esc_attr( $attr ), '="', esc_attr( $field[ $attr ] ), '"';
					}
				}
				echo '>';
				if ( $type === 'image' ) {
					echo '<input type="hidden" name="style[', esc_attr( $field_id ), '_fallback]" value="', esc_attr( $current_styles[ $field_id . '_fallback' ] ?? '' ), '">';
				}
			}
		}
		echo '</span>';
	}
}
