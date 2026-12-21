<?php
namespace SiteOrigin\Panels;

/** Original, pre-bundle widget identifiers stored in themes, sidebars and widgets. */
final class Historic {
	const WIDGETS = array(
		'SiteOrigin_Panels_Widget_Animated_Image' => 'animated-image',
		'SiteOrigin_Panels_Widget_Button'         => 'button',
		'SiteOrigin_Panels_Widget_Call_To_Action' => 'call-to-action',
		'SiteOrigin_Panels_Widget_List'           => 'list',
		'SiteOrigin_Panels_Widget_Price_Box'      => 'price-box',
		'SiteOrigin_Panels_Widget_Testimonial'    => 'testimonial',
		'SiteOrigin_Panels_Widgets_Gallery'       => 'gallery',
		'SiteOrigin_Panels_Widgets_Image'         => 'image',
		'SiteOrigin_Panels_Widgets_EmbeddedVideo' => 'embedded-video',
		'SiteOrigin_Panels_Widgets_Video'         => 'video',
	);
	const COLORS  = array(
		'white'     => '#fff',
		'charcoal'  => '#393d44',
		'pink'      => '#b33073',
		'orange'    => '#b54113',
		'green'     => '#297944',
		'blue'      => '#176da7',
		'purple'    => '#693da4',
		'turquoise' => '#067772',
		'slate'     => '#50647d',
		'black'     => '#17191e',
	);

	public static function instance( $key ) {
		static $available = array();
		if ( ! isset( self::WIDGETS[ $key ] ) || ! class_exists( 'SiteOrigin_Panels_Widget', false ) ) {
			return null;
		}
		if ( ! isset( $available[ $key ] ) ) {
			$available[ $key ] = new $key();
		}
		return $available[ $key ];
	}

	public static function names(): array {
		return array(
			'animated-image' => __( 'Animated Image (PB)', 'siteorigin-panels' ),
			'button'         => __( 'Button (PB)', 'siteorigin-panels' ),
			'call-to-action' => __( 'Call To Action (PB)', 'siteorigin-panels' ),
			'list'           => __( 'List (PB)', 'siteorigin-panels' ),
			'price-box'      => __( 'Price Box (PB)', 'siteorigin-panels' ),
			'testimonial'    => __( 'Testimonial (PB)', 'siteorigin-panels' ),
			'gallery'        => __( 'Gallery (PB)', 'siteorigin-panels' ),
			'image'          => __( 'Image (PB)', 'siteorigin-panels' ),
			'embedded-video' => __( 'Embedded Video (PB)', 'siteorigin-panels' ),
			'video'          => __( 'Self Hosted Video (PB)', 'siteorigin-panels' ),
		);
	}

	public static function fields( string $slug ): array {
		$target = array(
			'url'        => array( __( 'Link', 'siteorigin-panels' ), 'url' ),
			'new_window' => array( __( 'Open in a new window', 'siteorigin-panels' ), 'checkbox' ),
		);
		$button = array(
			'button_text'       => array( __( 'Button text', 'siteorigin-panels' ) ),
			'button_url'        => array( __( 'Button URL', 'siteorigin-panels' ), 'url' ),
			'button_new_window' => array( __( 'Open in a new window', 'siteorigin-panels' ), 'checkbox' ),
		);
		$title  = array( 'title' => array( __( 'Title', 'siteorigin-panels' ) ) );
		$image  = array( 'image' => array( __( 'Image URL', 'siteorigin-panels' ), 'url' ) );
		$all    = array(
			'animated-image' => $image + array( 'animation' => array( __( 'Entrance', 'siteorigin-panels' ), array( 'fade', 'slide-up', 'slide-down', 'slide-left', 'slide-right' ) ) ),
			'button'         => array( 'text' => array( __( 'Button text', 'siteorigin-panels' ) ) ) + $target +
				array( 'align' => array( __( 'Alignment', 'siteorigin-panels' ), array( 'left', 'right', 'center', 'justify' ) ) ),
			'call-to-action' => $title + array( 'subtitle' => array( __( 'Subtitle', 'siteorigin-panels' ) ) ) + $button,
			'list'           => $title + array( 'text' => array( __( 'List items, one per line', 'siteorigin-panels' ), 'textarea' ) ),
			'price-box'      => $title + array(
				'price'       => array( __( 'Price', 'siteorigin-panels' ) ),
				'per'         => array( __( 'Per', 'siteorigin-panels' ) ),
				'information' => array( __( 'Information', 'siteorigin-panels' ), 'textarea' ),
				'features'    => array( __( 'Features, one per line', 'siteorigin-panels' ), 'textarea' ),
			) + $button,
			'testimonial'    => array(
				'name'     => array( __( 'Name', 'siteorigin-panels' ) ),
				'location' => array( __( 'Location', 'siteorigin-panels' ) ),
				'text'     => array( __( 'Quote', 'siteorigin-panels' ), 'textarea' ),
			) + $image + $target,
			'gallery'        => array(
				'ids'     => array( __( 'Media IDs', 'siteorigin-panels' ) ),
				'type'    => array( __( 'Gallery type', 'siteorigin-panels' ) ),
				'columns' => array( __( 'Columns', 'siteorigin-panels' ), 'number' ),
				'size'    => array( __( 'Size', 'siteorigin-panels' ), array( '', 'large', 'medium', 'thumbnail', 'full' ) ),
				'link'    => array( __( 'Link to', 'siteorigin-panels' ), array( '', 'file', 'none' ) ),
			),
			'image'          => array(
				'src'  => array( __( 'Image URL', 'siteorigin-panels' ), 'url' ),
				'href' => array( __( 'Link', 'siteorigin-panels' ), 'url' ),
			),
			'embedded-video' => array( 'video' => array( __( 'Video URL', 'siteorigin-panels' ), 'url' ) ),
			'video'          => array(
				'url'      => array( __( 'Video URL', 'siteorigin-panels' ), 'url' ),
				'poster'   => array( __( 'Poster', 'siteorigin-panels' ), 'url' ),
				'autoplay' => array( __( 'Autoplay', 'siteorigin-panels' ), 'checkbox' ),
			),
		);
		$schema = array();
		foreach ( $all[ $slug ] ?? array() as $key => $row ) {
			$type           = $row[1] ?? 'text';
			$schema[ $key ] = array(
				'label' => $row[0],
				'type'  => is_array( $type ) ? 'select' : $type,
			);
			if ( is_array( $type ) ) {
				$schema[ $key ]['options'] = array_combine( $type, array_map( 'ucfirst', $type ) );
			}
		}
		if ( in_array( $slug, array( 'button', 'list', 'price-box', 'call-to-action', 'testimonial' ), true ) ) {
			$schema['origin_style'] = array(
				'type'  => 'select',
				'label' => __( 'Style', 'siteorigin-panels' ),
			);
		}
		if ( isset( $schema['button_text'] ) ) {
			$schema['origin_style_button'] = array(
				'type'  => 'select',
				'label' => __( 'Button style', 'siteorigin-panels' ),
			);
		}
		if ( $slug === 'price-box' ) {
			$schema['origin_style_list'] = array(
				'type'  => 'select',
				'label' => __( 'Feature list style', 'siteorigin-panels' ),
			);
		}
		if ( $slug === 'animated-image' ) {
			$schema['animation']['options'] = array(
				'fade'        => __( 'Fade In', 'siteorigin-panels' ),
				'slide-up'    => __( 'Slide Up', 'siteorigin-panels' ),
				'slide-down'  => __( 'Slide Down', 'siteorigin-panels' ),
				'slide-left'  => __( 'Slide Left', 'siteorigin-panels' ),
				'slide-right' => __( 'Slide Right', 'siteorigin-panels' ),
			);
		}
		if ( $slug === 'gallery' ) {
			$schema['size']['options'][''] = __( 'Default', 'siteorigin-panels' );
			$schema['link']['options'][''] = __( 'Attachment Page', 'siteorigin-panels' );
			$schema['columns']['default']  = 3;
		}
		return $schema;
	}

	public static function clean( array $schema, array $input ): array {
		$result = array();
		foreach ( $schema as $key => $definition ) {
			if ( ! is_scalar( $input[ $key ] ?? null ) ) {
				continue;
			}
			$raw = $input[ $key ];
			if ( $key === 'query_additional' ) {
				// A query string can legitimately contain percent-encoded delimiters.
				$result[ $key ] = wp_strip_all_tags( wp_kses_no_null( wp_check_invalid_utf8( (string) $raw ) ), true );
				continue;
			}
			switch ( $definition['type'] ?? 'text' ) {
				case 'checkbox':
					$value = rest_sanitize_boolean( $raw );
					break;
				case 'url':
					$value = esc_url_raw( $raw );
					break;
				case 'textarea':
					$value = Widgets::clean( (string) $raw );
					break;
				case 'select':
					$known = isset( $definition['options'][ $raw ] ) || strpos( $key, 'origin_style' ) === 0;
					// A custom image size can outlive the theme that registered it.
					$size  = $key === 'size' && preg_match( '/^[a-z0-9_-]+\z/i', (string) $raw );
					$value = $known || $size ? sanitize_text_field( $raw ) : '';
					break;
				case 'number':
					$value = $key === 'query_posts_per_page' && (string) $raw === '-1' ? -1 : absint( $raw );
					break;
				default:
					$value = sanitize_text_field( $raw );
			}
			$result[ $key ] = $value;
		}
		if ( isset( $result['ids'] ) ) {
			$result['ids'] = implode( ',', array_filter( wp_parse_id_list( $result['ids'] ) ) );
		}
		return $result;
	}

	public static function items( $text ): string {
		$items = '';
		foreach ( preg_split( '/\R/u', trim( (string) $text ) ) ?: array() as $line ) {
			$label = trim( $line );
			if ( $label !== '' ) {
				$items .= '<li>' . wp_kses_post( $label ) . '</li>';
			}
		}
		return $items === '' ? '' : '<ul class="origin-widget-list">' . $items . '</ul>';
	}

	private static function anchor( string $label, $url, $new, bool $button = false ): string {
		if ( ! $label || ! $url ) {
			return $label;
		}
		return '<a href="' . esc_url( $url ) . '"' . ( $new ? ' rel="noopener noreferrer" target="_blank"' : '' ) .
			( $button ? ' class="origin-widget-button-link"' : '' ) . '>' . $label . '</a>';
	}

	public static function render( string $key, array $values, bool $portable = false, $owner = null, array $args = array() ): string {
		$data          = self::clean( self::fields( $key ), $values );
		$heading_class = $key === 'call-to-action' ? 'widget-title title' : 'widget-title';
		$title         = ! empty( $data['title'] ) ? '<h3 class="' . $heading_class . '">' . esc_html( $data['title'] ) . '</h3>' : '';
		$image         = $data['image'] ?? $data['src'] ?? '';
		$picture       = $image ? '<img loading="lazy" src="' . esc_url( $image ) . '" alt="">' : '';
		$button        = self::anchor( esc_html( $data['button_text'] ?? '' ), $data['button_url'] ?? '', ! empty( $data['button_new_window'] ), true );
		if ( ! $portable && $button !== '' ) {
			$button = self::child(
				'button',
				$button,
				array(
					'text'         => $data['button_text'],
					'url'          => $data['button_url'] ?? '',
					'new_window'   => ! empty( $data['button_new_window'] ),
					'align'        => $key === 'price-box' ? 'center' : '',
					'origin_style' => $data['origin_style_button'] ?? '',
				)
			);
		}
		$heading = esc_html( $data['name'] ?? '' );
		$url     = $data['url'] ?? '';
		$body    = '';
		switch ( $key ) {
			case 'image':
			case 'animated-image':
				$body = self::anchor( $picture, $data['href'] ?? '', false );
				break;
			case 'button':
				$body = self::anchor( esc_html( $data['text'] ?? '' ), $url, ! empty( $data['new_window'] ), true );
				break;
			case 'call-to-action':
				$body = $title . '<p class="subtitle">' . esc_html( $data['subtitle'] ?? '' ) . '</p>' . $button;
				break;
			case 'price-box':
				$features = self::items( $data['features'] ?? '' );
				if ( ! $portable && $features !== '' ) {
					$features = self::child(
						'list',
						$features,
						array(
							'title'        => '',
							'text'         => $data['features'],
							'origin_style' => $data['origin_style_list'] ?? '',
						)
					);
				}
				$per     = trim( $data['per'] ?? '' );
				$unit    = $per === '' ? '' : '<span> /' . esc_html( ltrim( $per, '/ ' ) ) . '</span>';
				$details = ! empty( $data['information'] ) ? '<div class="information">' . wpautop( $data['information'] ) . '</div>' : '';
				$body    = $title . '<p class="price">' . esc_html( $data['price'] ?? '' ) . $unit . '</p>' . $details . $features . $button;
				break;
			case 'list':
				if ( $title !== '' && isset( $args['before_title'], $args['after_title'] ) ) {
					$title = $args['before_title'] . esc_html( $data['title'] ) . $args['after_title'];
				}
				$body = $title . self::items( $data['text'] ?? '' );
				break;
			case 'testimonial':
				$avatar = $picture ? '<div class="testimonial-image-wrapper">' . $picture . '</div>' : '';
				$body   = $avatar . '<blockquote class="text">' . wpautop( $data['text'] ?? '' ) . '<cite class="testimonial-name">' .
					self::anchor( $heading, $url, ! empty( $data['new_window'] ) ) . '</cite></blockquote><small class="testimonial-location">' .
					esc_html( $data['location'] ?? '' ) . '</small>';
				break;
			case 'gallery':
				if ( $portable ) {
					foreach ( wp_parse_id_list( $data['ids'] ?? '' ) as $id ) {
						if ( $id && ! PortableMedia::restricted( $id ) ) {
							$body .= wp_get_attachment_image( $id, $data['size'] ?? 'medium' );
						}
					}
				} else {
					$body = gallery_shortcode( array_filter( $data ) );
				}
				break;
			case 'video':
				if ( ! $portable && $url ) {
					$body = wp_video_shortcode(
						array(
							'src'      => $url,
							'poster'   => $data['poster'] ?? '',
							'autoplay' => ! empty( $data['autoplay'] ),
						)
					);
				} else {
					$body = self::anchor( esc_html__( 'Watch video', 'siteorigin-panels' ), $url, false );
				}
				break;
			case 'embedded-video':
				$link = $data['video'] ?? '';
				$body = $link && ! $portable ? wp_oembed_get( $link, array( 'discover' => false ) ) : '';
				$body = $body ?: self::anchor( esc_html( $link ), $link, false );
				break;
		}
		if ( $portable || ! $body ) {
			return (string) $body;
		}
		return self::decorate( $key, $body, $data + $values, $owner );
	}

	private static function child( $slug, $html, $instance ) {
		$widget = Widgets::registered( array_search( $slug, self::WIDGETS, true ) );
		if ( ! $widget instanceof \SiteOrigin_Panels_Widget ) {
			return $html;
		}
		return Html::capture(
			static function () use ( $widget, $instance ) {
				$widget->widget( array(), $instance );
			}
		);
	}

	public static function decorate( string $slug, string $body, array $data, $owner ): string {
		list( $style, $preset ) = LegacyPresets::split( $data['origin_style'] ?? '' );
		$classes                = array( 'origin-widget', 'origin-widget-' . $slug, "origin-widget-$slug-$style-$preset" );
		if ( $slug === 'animated-image' && ! empty( $data['animation'] ) && is_string( $data['animation'] ) ) {
			$classes[] = 'so-enter-' . sanitize_html_class( $data['animation'] );
		}
		$css = '';
		if ( $owner instanceof \SiteOrigin_Panels_Widget ) {
			if ( $style !== 'default' ) {
				$options = $owner->get_style_presets( $style )[ $preset ] ?? array();
				$css     = LegacyPresets::properties( $slug, (array) $options );
			}
			if ( is_callable( array( $owner, 'widget_classes' ) ) ) {
				$classes = $owner->widget_classes( $classes, $data );
			}
			$classes = apply_filters( 'siteorigin_widgets_classes', $classes, $data );
		}
		if ( in_array( $data['align'] ?? '', array( 'left', 'right', 'center', 'justify' ), true ) ) {
			$css .= ';text-align:' . $data['align'];
		}
		return LegacyPresets::wrapper( Html::tokens( $classes ), $css ) . $body . '</div>';
	}
}
