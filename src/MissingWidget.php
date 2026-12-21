<?php
namespace SiteOrigin\Panels;

/**
 * Read the public editorial fields from historic bundle instances while the
 * widget provider is inactive. Never expose arbitrary settings or form data.
 */
final class MissingWidget {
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
		$body = esc_html( self::text( $data, $label ) );
		$href = self::text( $data, $key );
		if ( preg_match( '/^post:\s*(\d+)$/', $href, $match ) ) {
			$href = get_permalink( (int) $match[1] ) ?: '';
		}
		return $body !== '' && esc_url( $href ) ? '<a href="' . esc_url( $href ) . '">' . $body . '</a>' : $body;
	}

	private static function buttons( array $values ): string {
		$items = '';
		foreach ( self::entries( $values, 'buttons' ) as $button ) {
			$items .= '<p>' . self::link( (array) ( $button['widget'] ?? $button['button'] ?? $button ) ) . '</p>';
		}
		return $items;
	}

	private static function inner( $data, int $depth ): string {
		$layout = Layout::decode( $data );
		return $layout && $depth < Layout::MAX_DEPTH ? Portable::layout( $layout, $depth + 1 ) : '';
	}

	public static function body( string $class, array $data, int $depth, string $heading = '' ): string {
		$body = '';
		switch ( $class ) {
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
					$content = self::inner( $entry['content_layout'] ?? $entry['layout'] ?? null, $depth );
					$body   .= self::heading( $entry ) . ( $content ?: wpautop( self::text( $entry, 'content_text' ) ) );
				}
				break;
			case 'SiteOrigin_Widget_Features_Widget':
				foreach ( self::entries( $data, 'features' ) as $entry ) {
					$body .= self::heading( $entry ) . wpautop( self::text( $entry, 'text' ) ) . self::link( $entry, 'more_text', 'more_url' );
				}
				break;
			case 'SiteOrigin_Widgets_Testimonials_Widget':
				foreach ( self::entries( $data, 'testimonials' ) as $entry ) {
					$body .= '<blockquote>' . wpautop( self::text( $entry, 'text' ) ) .
						'<cite>' . self::link( $entry, 'name', 'link' ) . '</cite></blockquote>';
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
						$body .= self::inner( $frame['content'] ?? null, $depth );
					} elseif ( $class === 'SiteOrigin_Widget_Hero_Widget' ) {
						$body .= self::text( $frame, 'content' ) . self::buttons( $frame );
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
				$video = $data['video'] ?? array();
				$url   = self::text( $video, 'video_url' ) ?: self::text( $video, 'oembed' );
				foreach ( self::entries( $video, 'self_sources' ) as $source ) {
					$file = $source['self_video'] ?? null;
					$url  = $url ?: ( is_numeric( $file ) ? wp_get_attachment_url( (int) $file ) : self::text( $source, 'self_video_fallback' ) );
				}
				if ( $url ) {
					$body .= self::link(
						array(
							'text' => __( 'Watch video', 'siteorigin-panels' ),
							'url'  => $url,
						)
					);
				}
				break;
			case 'SiteOrigin_Widgets_ContactForm_Widget':
				break;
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
