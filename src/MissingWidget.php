<?php
namespace SiteOrigin\Panels;

/**
 * Read the public editorial fields from historic bundle instances while the
 * widget provider is inactive. Never expose arbitrary settings or form data.
 */
final class MissingWidget {
	const LISTINGS = array(
		'SiteOrigin_Widget_Blog_Widget'         => 'posts',
		'SiteOrigin_Widget_Recent_Posts_Widget' => 'recent_query',
		'SiteOrigin_Widget_PostCarousel_Widget' => 'posts',
	);

	/** There is no PHP declaration to consult after a provider is switched off.
	 * Match only the widget types with a known public representation. */
	public static function displayClass( string $class ): string {
		return self::known()[ strtolower( $class ) ] ?? $class;
	}

	/** The first Bundle block carried the class in its attributes. Later
	 * versions named each block after its class and could omit that field. */
	public static function bundleClass( string $name, array $attrs ): string {
		$declared = Layout::widgetClass( $attrs['widgetClass'] ?? '' );
		if ( $name === 'sowb/widget-block' ) {
			$key = strtolower( $declared );
		} elseif ( strpos( $name, 'sowb/siteorigin-widget' ) === 0 ) {
			$key = str_replace( '-', '_', substr( $name, 5 ) );
			if ( isset( $attrs['widgetClass'] ) && strtolower( $declared ) !== $key ) {
				return '';
			}
		} else {
			return '';
		}
		return strpos( $key, 'siteorigin_widget' ) === 0 ? self::known()[ $key ] ?? '' : '';
	}

	private static function known(): array {
		static $known = array();
		if ( ! $known ) {
			foreach ( array_merge(
				array_keys( Historic::WIDGETS ),
				array_keys( self::LISTINGS ),
				Widgets::CALENDARS,
				array(
					'AMP_Widget_Text',
					'LSOW_Button_Widget',
					'SiteOrigin_Widget_Accordion_Widget',
					'SiteOrigin_Widget_Anything_Carousel_Widget',
					'SiteOrigin_Widget_Button_Grid_Widget',
					'SiteOrigin_Widget_Button_Widget',
					'SiteOrigin_Widget_Cta_Widget',
					'SiteOrigin_Widget_Editor_Widget',
					'SiteOrigin_Widget_Features_Widget',
					'SiteOrigin_Widget_GoogleMap_Widget',
					'SiteOrigin_Widget_Headline_Widget',
					'SiteOrigin_Widget_Hero_Widget',
					'SiteOrigin_Widget_Image_Widget',
					'SiteOrigin_Widget_LayoutSlider_Widget',
					'SiteOrigin_Widget_PriceTable_Widget',
					'SiteOrigin_Widget_Simple_Masonry_Widget',
					'SiteOrigin_Widget_Slider_Widget',
					'SiteOrigin_Widget_SocialMediaButtons_Widget',
					'SiteOrigin_Widget_Tabs_Widget',
					'SiteOrigin_Widget_Video_Widget',
					'SiteOrigin_Widgets_ContactForm_Widget',
					'SiteOrigin_Widgets_ImageGrid_Widget',
					'SiteOrigin_Widgets_Testimonials_Widget',
				)
			) as $name ) {
				$known[ strtolower( $name ) ] = $name;
			}
		}
		return $known;
	}

	private static function text( $source, string $key ): string {
		return is_array( $source ) && is_scalar( $source[ $key ] ?? null ) ? trim( (string) $source[ $key ] ) : '';
	}

	private static function entries( $data, string $key ): array {
		return array_filter( (array) ( $data[ $key ] ?? array() ), 'is_array' );
	}

	private static function heading( array $values, string $key = 'title' ): string {
		$title = self::text( $values, $key );
		return $title === '' ? '' : '<h3>' . esc_html( $title ) . '</h3>';
	}

	private static function link( array $data, string $label = 'text', string $key = 'url' ): string {
		return self::linked( esc_html( self::text( $data, $label ) ), self::text( $data, $key ), $data );
	}

	private static function linked( string $html, string $url, array $data ): string {
		if ( '' === $html || '' === $url || preg_match( '/<a(?:\s|>)/i', $html ) ) {
			return $html;
		}
		$href       = esc_url( Portable::destination( $url ) );
		$attributes = filter_var( self::text( $data, 'new_window' ), FILTER_VALIDATE_BOOLEAN ) ? ' target="_blank" rel="noopener"' : '';
		return $href === '' ? $html : '<a href="' . $href . '"' . $attributes . '>' . $html . '</a>';
	}

	/** Keep the inline parts of rich labels inside the selected heading. */
	private static function headline( array $data ): string {
		$levels = array(
			'headline'     => 'h2',
			'sub_headline' => 'h3',
		);
		$names  = array_filter( (array) ( $data['order'] ?? array() ), 'is_string' );
		$inline = array_intersect_key(
			wp_kses_allowed_html( 'post' ),
			array_flip( explode( ' ', 'a abbr b bdi bdo br cite code del em i img ins kbd mark q s samp small span strong sub sup time u var wbr' ) )
		);
		$html   = '';
		foreach ( array_unique( array_merge( $names, array_keys( $levels ) ) ) as $name ) {
			if ( ! isset( $levels[ $name ] ) || ! is_array( $data[ $name ] ?? null ) ) {
				continue;
			}
			$item  = $data[ $name ];
			$label = wp_kses( self::text( $item, 'text' ), $inline );
			if ( $label !== '' ) {
				$tag = self::text( $item, 'tag' );
				if ( ! preg_match( '/^(?:h[1-6]|p|div|span)$/D', $tag ) ) {
					$tag = $levels[ $name ];
				}
				$html .= "<$tag>" . self::linked( $label, self::text( $item, 'destination_url' ), $item ) . "</$tag>";
			}
		}
		return $html;
	}

	private static function testimonial( array $entry ): string {
		$name  = self::text( $entry, 'name' );
		$place = self::text( $entry, 'location' );
		$url   = self::text( $entry, isset( $entry['url'] ) ? 'url' : 'link' );
		$image = PortableMedia::bundleImage(
			array(
				'image'          => self::text( $entry, 'image' ),
				'image_fallback' => self::text( $entry, 'image_fallback' ),
				'size'           => 'thumbnail',
				'alt'            => '' !== $name ? $name : $place,
			)
		);
		if ( ! isset( $entry['link_image'] ) || filter_var( self::text( $entry, 'link_image' ), FILTER_VALIDATE_BOOLEAN ) ) {
			$image = self::linked( $image, $url, $entry );
		}
		// Early testimonials linked the name with the portrait. Later versions
		// stored an independent checkbox for each, and always linked the location.
		$linkName = isset( $entry['link_name'] ) ? filter_var( self::text( $entry, 'link_name' ), FILTER_VALIDATE_BOOLEAN ) : $image !== '' || ! isset( $entry['url'] );
		$credit   = $linkName ? self::linked( esc_html( $name ), $url, $entry ) : esc_html( $name );
		if ( '' !== $place ) {
			$credit .= ( '' === $credit ? '' : ', ' ) . self::linked( esc_html( $place ), $url, $entry );
		}
		$quote = wpautop( self::text( $entry, 'text' ) );
		return $image . '<blockquote>' . $quote . ( $credit !== '' ? '<cite>' . $credit . '</cite>' : '' ) . '</blockquote>';
	}

	private static function buttons( array $values, bool $inline = false ): string {
		$items = array();
		foreach ( self::entries( $values, 'buttons' ) as $button ) {
			$link = self::link( (array) ( $button['widget'] ?? $button['button'] ?? $button ) );
			if ( '' !== $link ) {
				$items[] = $inline ? $link : '<p>' . $link . '</p>';
			}
		}
		return implode( $inline ? ' ' : '', $items );
	}

	/** A Hero button group belongs to a particular line. Its settings can
	 * outlive that line, so expand only markers in ordinary body text. */
	private static function hero( array $frame ): string {
		$body = self::text( $frame, 'content' );
		if ( filter_var( self::text( $frame, 'autop' ), FILTER_VALIDATE_BOOLEAN ) ) {
			$body = wpautop( $body );
		}
		if ( strpos( $body, '[buttons]' ) === false ) {
			return $body;
		}
		$parts  = wp_html_split( $body );
		$inside = array();
		$links  = null;
		foreach ( $parts as $i => $part ) {
			if ( $i % 2 ) {
				if ( preg_match( '~^<(/?)(a|button|code|kbd|pre|samp|script|style|textarea)(?:\s|>)~i', $part, $match ) ) {
					$tag = strtolower( $match[2] );
					if ( $match[1] === '' ) {
						$inside[ $tag ] = 1 + ( $inside[ $tag ] ?? 0 );
					} elseif ( isset( $inside[ $tag ] ) && ! --$inside[ $tag ] ) {
						unset( $inside[ $tag ] );
					}
				}
			} elseif ( ! $inside && strpos( $part, '[buttons]' ) !== false ) {
				$links       = $links ?? self::buttons( $frame, true );
				$parts[ $i ] = str_replace( '[buttons]', $links, $part );
			}
		}
		return implode( '', $parts );
	}

	private static function background( array $frame ): string {
		$group  = array_key_exists( 'background', $frame );
		$source = $group ? $frame['background'] : $frame;
		$key    = $group ? 'image' : 'background_image';
		return PortableMedia::bundleImage(
			array(
				'image'          => self::text( $source, $key ),
				'image_fallback' => self::text( $source, $key . '_fallback' ),
				'size'           => self::text( $source, 'size' ) ?: 'full',
				'alt'            => self::text( $source, 'alt' ),
				'url'            => self::text( $source, 'url' ),
				'new_window'     => self::text( $source, 'new_window' ),
			)
		);
	}

	private static function inner( $data, int $depth ): string {
		$layout = Layout::decode( $data );
		return $layout && $depth < Layout::MAX_DEPTH ? Portable::layout( $layout, $depth + 1 ) : '';
	}

	/** Recover only an ordinary posts index. Never try to replay an absent
	 * provider's query, template, or filters against the current visitor. */
	private static function indexLink( string $class, array $data ): string {
		$filtered = $class === 'SiteOrigin_Widget_Blog_Widget' && ( has_filter( 'siteorigin_widgets_blog_query' ) || ( $data['template'] ?? '' ) === 'portfolio' );
		if ( $filtered || has_filter( 'siteorigin_widgets_posts_selector_query' ) ) {
			return '';
		}
		$query = $data[ self::LISTINGS[ $class ] ] ?? array();
		if ( is_string( $query ) ) {
			$query = wp_parse_args( ltrim( $query, " \t\r\n?" ) );
		}
		if ( ! is_array( $query ) ) {
			return '';
		}
		if ( ( $query['date_type'] ?? '' ) === 'specific' ) {
			$dates = $query['date_query'] ?? array();
			$dates = is_string( $dates ) ? json_decode( $dates, true, 8 ) : $dates;
			if ( is_array( $dates ) && count( $dates ) === 2 && ( $dates['after'] ?? null ) === '' && ( $dates['before'] ?? null ) === '' ) {
				unset( $query['date_type'], $query['date_query'], $query['date_query_relative'] );
			}
		}
		foreach ( $query as $key => $value ) {
			if ( $key === 'post_type' && ( $value === 'post' || $value === array( 'post' ) ) ) {
				continue;
			}
			if ( ! is_scalar( $value ) || ! in_array( $key, array( 'posts_per_page', 'orderby', 'order' ), true ) ) {
				return '';
			}
		}
		return PortableBlocks::posts();
	}

	public static function body( string $class, array $data, int $depth, string $heading = '' ): string {
		if ( isset( self::LISTINGS[ $class ] ) ) {
			// A running provider may deliberately withhold its entire copy.
			return function_exists( 'siteorigin_widgets_render_fallback' ) ? '' : $heading . self::indexLink( $class, $data );
		}
		$body = '';
		switch ( $class ) {
			case 'SiteOrigin_Widget_Headline_Widget':
				return self::headline( $data );
			case 'LSOW_Button_Widget':
				return $heading . self::link( $data, 'text', 'href' );
			case 'SiteOrigin_Widget_Button_Grid_Widget':
				return $heading . self::buttons( $data );
			case 'SiteOrigin_Widget_Cta_Widget':
				return $heading . wpautop( self::text( $data, 'sub_title' ) ) . self::link( (array) ( $data['button'] ?? array() ) );
			case 'SiteOrigin_Widget_Accordion_Widget':
			case 'SiteOrigin_Widget_Anything_Carousel_Widget':
			case 'SiteOrigin_Widget_Tabs_Widget':
				$list = array(
					'SiteOrigin_Widget_Accordion_Widget' => 'panels',
					'SiteOrigin_Widget_Tabs_Widget'      => 'tabs',
				);
				foreach ( self::entries( $data, $list[ $class ] ?? 'items' ) as $entry ) {
					// A missing, hidden or empty layout is still the selected mode.
					// Older panels without a mode used the text editor.
					$type  = $entry['content_type'] ?? 'text';
					$body .= self::heading( $entry );
					if ( $type === 'layout' ) {
						$body .= self::inner( $entry['content_layout'] ?? $entry['layout'] ?? null, $depth );
					} elseif ( $type === 'text' || $type === '' ) {
						$body .= wpautop( self::text( $entry, 'content_text' ) );
					}
				}
				break;
			case 'SiteOrigin_Widget_Features_Widget':
				foreach ( self::entries( $data, 'features' ) as $entry ) {
					$body .= self::heading( $entry ) . wpautop( self::text( $entry, 'text' ) ) . self::link( $entry, 'more_text', 'more_url' );
				}
				break;
			case 'SiteOrigin_Widgets_Testimonials_Widget':
				foreach ( self::entries( $data, 'testimonials' ) as $entry ) {
					$body .= self::testimonial( $entry );
				}
				break;
			case 'SiteOrigin_Widget_PriceTable_Widget':
				foreach ( self::entries( $data, 'columns' ) as $entry ) {
					$body .= self::heading( $entry ) . wpautop( esc_html( trim( self::text( $entry, 'price' ) . ' ' . self::text( $entry, 'per' ) ) ) );
					foreach ( self::entries( $entry, 'features' ) as $feature ) {
						$body .= wpautop( self::text( $feature, 'text' ) );
					}
					$body .= self::link( $entry, 'button' );
				}
				break;
			case 'SiteOrigin_Widgets_ImageGrid_Widget':
			case 'SiteOrigin_Widget_Simple_Masonry_Widget':
				foreach ( self::entries( $data, isset( $data['images'] ) ? 'images' : 'items' ) as $image ) {
					$body .= Portable::widget( 'SiteOrigin_Widget_Image_Widget', $image, $depth );
				}
				break;
			case 'SiteOrigin_Widget_SocialMediaButtons_Widget':
				foreach ( self::entries( $data, 'networks' ) as $network ) {
					$body .= '<p>' . self::link( $network, 'name' ) . '</p>';
				}
				break;
			case 'SiteOrigin_Widget_Hero_Widget':
			case 'SiteOrigin_Widget_LayoutSlider_Widget':
			case 'SiteOrigin_Widget_Slider_Widget':
				foreach ( self::entries( $data, 'frames' ) as $frame ) {
					if ( $class === 'SiteOrigin_Widget_LayoutSlider_Widget' ) {
						$body .= self::background( $frame ) . self::inner( $frame['content'] ?? null, $depth );
					} elseif ( $class === 'SiteOrigin_Widget_Hero_Widget' ) {
						$body .= self::background( $frame ) . self::hero( $frame );
					} else {
						foreach ( array( 'foreground_image', 'background_image' ) as $key ) {
							$image = Portable::widget(
								'SiteOrigin_Widget_Image_Widget',
								array(
									'image'          => $frame[ $key ] ?? 0,
									'url'            => self::text( $frame, 'url' ),
									'image_fallback' => self::text( $frame, $key . '_fallback' ),
									'alt'            => self::text( $frame, 'alt' ),
								),
								$depth
							);
							if ( $image ) {
								$body .= $image;
								break;
							}
						}
					}
				}
				break;
			case 'SiteOrigin_Widget_GoogleMap_Widget':
				$body     = wpautop( esc_html( self::text( $data, 'map_center' ) ) );
				$settings = $data['settings'] ?? array();
				$body    .= Portable::widget(
					'SiteOrigin_Widget_Image_Widget',
					array(
						'image'          => $settings['fallback_image'] ?? 0,
						'image_fallback' => self::text( $settings, 'fallback_image_fallback' ),
					),
					$depth
				);
				break;
			case 'SiteOrigin_Widget_Video_Widget':
				$body = PortableMedia::bundleVideo( $data );
				return $body !== '' ? $heading . $body : '';
			case 'SiteOrigin_Widgets_ContactForm_Widget':
				// The stored title can be a label for the editor only. The form
				// provider owns delivery, so do not reconstruct any inputs here.
				$show = filter_var( self::text( $data, 'display_title' ), FILTER_VALIDATE_BOOLEAN );
				return ( $show ? $heading : '' ) . '<p>' . esc_html__( 'The contact form is currently unavailable.', 'siteorigin-panels' ) . '</p>';
			default:
				// Keep the portable paragraph for registered text widgets. Do not infer
				// public content from settings left behind by an absent extension.
				if ( ! Widgets::registered( $class ) || isset( $data['panels_info'] ) ) {
					return '';
				}
				$body = wpautop( self::text( $data, 'text' ) ?: self::text( $data, 'content_text' ) );
				if ( $body === '' ) {
					return '';
				}
		}
		return $heading . $body;
	}
}
