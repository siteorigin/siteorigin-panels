<?php
namespace SiteOrigin\Panels;

/**
 * Build inert, portable page content directly from author data. In particular,
 * never snapshot a query, a form, a nonce or other viewer-dependent output.
 */
final class Portable {
	public static function layout( array $data, int $depth = 0 ): string {
		$data = Layout::validate( $data, true );
		if ( $depth > Layout::MAX_DEPTH || ! $data ) {
			return '';
		}
		$decorate = siteorigin_panels_setting( 'copy-styles' );
		$content  = '';
		foreach ( Layout::tree( Audience::publicLayout( $data ) ) as $row ) {
			$cells = '';
			foreach ( $row['cells'] as $cell ) {
				$items = '';
				foreach ( $cell['widgets'] as $widget ) {
					$class    = Layout::info( $widget )['class'];
					$fragment = self::widget( $class, Widgets::values( $widget ), $depth );
					if ( $fragment !== '' ) {
						$style  = $decorate ? self::styles( Layout::info( $widget )['style'] ?? array() ) : '';
						$items .= Html::div(
							array(
								'class' => 'so-content-item',
								'style' => $style,
							)
						) . $fragment . '</div>';
					}
				}
				if ( $items !== '' ) {
					$style  = 'flex:' . max( 0.01, $cell['weight'] ) . ' 1 15rem;min-width:0;';
					$cells .= Html::div(
						array(
							'class' => 'so-content-column',
							'style' => $style . ( $decorate ? self::styles( $cell['style'] ) : '' ),
						)
					) . $items . '</div>';
				}
			}
			if ( $cells !== '' ) {
				$gap      = $decorate ? Styles::length( $row['style']['gutter'] ?? '', '1.5rem' ) : '1.5rem';
				$style    = "display:flex;flex-wrap:wrap;gap:$gap;" . ( $decorate ? self::styles( $row['style'] ) : '' );
				$content .= Html::div(
					array(
						'class' => 'so-content-row',
						'style' => $style,
					)
				) . $cells . '</div>';
			}
		}
		return $content ? self::safe( '<div class="so-content">' . $content . '</div>' ) : '';
	}

	private static function styles( $values ): string {
		$out = '';
		foreach ( Styles::general_style_css( array(), (array) $values ) as $name => $value ) {
			if ( in_array( $name, array( 'background-color', 'color', 'border-width', 'border-style', 'border-color', 'border-radius', 'padding', 'margin' ), true ) && is_string( $value ) ) {
				$out .= $name . ':' . $value . ';';
			}
		}
		return $out;
	}

	public static function safe( string $html ): string {
		$html = preg_replace( '/<!--.*?-->/s', '', Audience::text( Audience::markup( $html ) ) );
		// WordPress still processes shortcodes after the block callback goes away.
		return str_replace( array( '[', ']' ), array( '&#91;', '&#93;' ), wp_kses_post( $html ) );
	}

	public static function widget( string $class, array $data, int $depth = 0 ): string {
		$data = Audience::widget( $class, $data );
		if ( $data === null ) {
			return '';
		}
		if ( isset( Historic::WIDGETS[ $class ] ) ) {
			return self::safe( Historic::render( Historic::WIDGETS[ $class ], $data, true ) );
		}
		if ( $class === 'SiteOrigin_Panels_Widgets_Layout' ) {
			$inner = Layout::decode( $data['panels_data'] ?? null );
			return $inner ? self::layout( $inner, $depth + 1 ) : '';
		}
		$title  = is_string( $data['title'] ?? null ) && $data['title'] !== '' ? '<h3>' . esc_html( $data['title'] ) . '</h3>' : '';
		$text   = static function ( $key ) use ( $data ) {
			return is_string( $data[ $key ] ?? null ) ? $data[ $key ] : '';
		};
		$output = '';
		if ( function_exists( 'siteorigin_widgets_render_fallback' ) && strpos( $class, 'SiteOrigin_Widget' ) === 0 ) {
			$output = (string) siteorigin_widgets_render_fallback( $class, $data );
		}
		if ( $output === '' ) {
			switch ( $class ) {
				case 'SiteOrigin_Widget_Button_Widget':
					$output = self::link( $text( 'url' ), esc_html( $text( 'text' ) ) );
					break;
				case 'SiteOrigin_Widget_Headline_Widget':
					foreach ( array(
						'headline'     => 'h2',
						'sub_headline' => 'h3',
					) as $group => $tag ) {
						$label = $data[ $group ]['text'] ?? '';
						if ( is_string( $label ) && $label !== '' ) {
							$output .= "<$tag>" . esc_html( $label ) . "</$tag>";
						}
					}
					break;
				case 'SiteOrigin_Widget_Image_Widget':
				case 'WP_Widget_Media_Image':
					$media = $data['image'] ?? $data['attachment_id'] ?? '';
					$image = is_numeric( $media ) ? wp_get_attachment_image( (int) $media, 'large', false, array( 'alt' => $text( 'alt' ) ) ) : '';
					$src   = $text( 'image_fallback' ) ?: $text( 'url' );
					if ( ! $image && $src && ( $class === 'WP_Widget_Media_Image' || $text( 'image_fallback' ) ) ) {
						$image = '<img src="' . esc_url( $src ) . '" alt="' . esc_attr( $text( 'alt' ) ) . '">';
					}
					$output = $title . self::link( $class === 'WP_Widget_Media_Image' ? $text( 'link_url' ) : $text( 'url' ), $image ?: '' );
					break;
				case 'WP_Widget_Custom_HTML':
					$output = $title . $text( 'content' );
					break;
				case 'WP_Widget_Block':
					$output = $text( 'content' );
					break;
				case 'SiteOrigin_Widget_Editor_Widget':
				case 'AMP_Widget_Text':
				case 'WP_Widget_Text':
					$output = $title . ( ! empty( $data['autop'] ) || ! empty( $data['filter'] ) ? wpautop( $text( 'text' ) ) : $text( 'text' ) );
					break;
				default:
					$output = $title . MissingWidget::body( $class, $data, $depth );
			}
		}
		return self::safe( (string) apply_filters( 'siteorigin_panels_portable_widget', $output, $class, $data ) );
	}

	private static function link( string $url, string $body ): string {
		if ( preg_match( '/^post:\s*(\d+)$/', $url, $match ) ) {
			$url = (string) get_permalink( (int) $match[1] );
		}
		return $body !== '' && esc_url( $url ) !== '' ? '<a href="' . esc_url( $url ) . '">' . $body . '</a>' : $body;
	}
}
