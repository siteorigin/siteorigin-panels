<?php
namespace SiteOrigin\Panels;

/**
 * Build inert, portable page content directly from author data. In particular,
 * never snapshot a query, a form, a nonce or other viewer-dependent output.
 */
final class Portable {
	public static function recognizes( string $html ): bool {
		return strpos( $html, '<div class="so-content">' ) === 0 && substr( $html, -6 ) === '</div>';
	}

	/** Inspect stored HTML without running the content filters or shortcodes. */
	public static function hasContent( string $html ): bool {
		// Strip markup first so escaped text such as &lt;img&gt; stays visible.
		$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8' );
		if ( preg_match( '/[^\s\p{Z}\p{Cf}]/u', $text ) ) {
			return true;
		}
		// An image in an HTML comment or another tag's attributes is not media.
		$html = preg_replace( '@<(script|style)\b[^>]*>.*?</\1\s*>@is', '', $html );
		return (bool) preg_match( '/<(?:img|video|audio|svg|picture|hr)(?:\s|\/?>)/i', strip_tags( (string) $html, '<img><video><audio><svg><picture><hr>' ) );
	}

	private static function readableItems( string $html ): array {
		// Keep the opening tag with its own section, including any inline style.
		$parts = preg_split( '/(?=<div class="so-content-item")/', $html );
		return array_filter( $parts, array( self::class, 'hasContent' ) );
	}

	/** A refresh can update HTML but cannot represent an intentional widget removal. */
	public static function refreshNotice( string $before, string $after ): string {
		if ( $before === $after || ! self::recognizes( trim( $before ) ) ) {
			return '';
		}
		$item  = '<div class="so-content-item"';
		$delta = substr_count( $after, $item ) - substr_count( $before, $item );
		$lost  = $after === '' || $delta < 0;
		if ( ! $lost ) {
			$old = self::readableItems( $before );
			$new = self::readableItems( $after );
			// Inserting new sections can shift positions. When the structure is
			// unchanged, a newly populated neighbor cannot replace a missing one.
			$lost = $delta ? count( $new ) < count( $old ) : (bool) array_diff_key( $old, $new );
		}
		if ( $lost ) {
			return __( 'A widget no longer has a readable copy. Check its plugin before removing the existing HTML.', 'siteorigin-panels' );
		}
		return '';
	}

	public static function layout( array $data, int $depth = 0 ): string {
		$data = Layout::validate( $data, true );
		if ( $depth > Layout::MAX_DEPTH || ! $data ) {
			return '';
		}
		$rows  = Layout::tree( Audience::publicLayout( $data ) );
		$files = MediaCache::prime( $rows, true );
		if ( count( $files ) > 1 && is_callable( array( \SiteOrigin\Widgets\UploadLookup::class, 'withAttachments' ) ) ) {
			return \SiteOrigin\Widgets\UploadLookup::withAttachments(
				$files,
				static function () use ( $rows, $depth ) {
					return self::columns( $rows, $depth );
				}
			);
		}
		return self::columns( $rows, $depth );
	}

	/** A jump link must keep working even with “Copy Styles” disabled. Only
	 * authors' named targets travel with the HTML, never generated widget IDs. */
	private static function anchor( $style ): string {
		return ! empty( $style['id'] ) && is_string( $style['id'] ) ? Layout::identifier( $style['id'] ) : '';
	}

	private static function columns( array $rows, int $depth ): string {
		$decorate = siteorigin_panels_setting( 'copy-styles' );
		$content  = '';
		foreach ( $rows as $row ) {
			$cells = '';
			foreach ( $row['cells'] as $cell ) {
				$items = '';
				foreach ( $cell['widgets'] as $widget ) {
					$info     = Layout::info( $widget );
					$fragment = self::widget( $info['class'], Widgets::values( $widget ), $depth );
					if ( $fragment !== '' ) {
						$style  = $info['style'] ?? array();
						$items .= Html::div(
							array(
								'class' => 'so-content-item',
								'id'    => self::anchor( $style ),
								'style' => $decorate ? self::styles( $style ) : '',
							)
						) . $fragment . '</div>';
					}
				}
				if ( $items !== '' ) {
					// A fractional grow factor leaves unused width when a column
					// wraps onto a line of its own. Keep the source ratio for import.
					$grow   = max( 1, min( 1000000, $cell['weight'] * 100 ) );
					$style  = 'flex:' . $grow . ' 1 15rem;min-width:0;';
					$cells .= Html::div(
						array(
							'class'       => 'so-content-column',
							'id'          => self::anchor( $cell['style'] ),
							'data-weight' => $cell['weight'],
							'style'       => $style . ( $decorate ? self::styles( $cell['style'] ) : '' ),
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
						'id'    => self::anchor( $row['style'] ),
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
		$html = WidgetShortcode::withoutSettings( $html );
		$html = preg_replace( '/<!--.*?-->/s', '', Audience::text( Audience::markup( $html ) ) );
		// Decimal entities can become WordPress shortcode placeholders when
		// KSES runs again. Hex survives both the save and a second content pass.
		return strtr(
			PortableTags::complete( wp_kses_post( self::fitMedia( $html ) ) ),
			array(
				'['      => '&#x5B;',
				']'      => '&#x5D;',
				'&#91;'  => '&#x5B;',
				'&#93;'  => '&#x5D;',
				'&#091;' => '&#x5B;',
				'&#093;' => '&#x5D;',
			)
		);
	}

	/** The active theme may have no responsive media rules once Page Builder is disabled. */
	private static function fitMedia( string $html ): string {
		if ( ! preg_match( '/<(?:img|video|audio)\b/i', $html ) ) {
			return $html;
		}
		$parts = wp_html_split( $html );
		foreach ( $parts as $index => $tag ) {
			if ( ! preg_match( '/^<(img|video|audio)(?=\s|>)/i', $tag, $matches ) ) {
				continue;
			}
			// Both core helpers are available on WordPress 5.9. Retain every
			// unrelated attribute and let KSES handle invalid or disallowed ones.
			$attrs = wp_kses_attr_parse( $tag );
			if ( ! $attrs ) {
				continue;
			}
			$position = null;
			$style    = '';
			$type     = strtolower( $matches[1] );
			$source   = $type !== 'img';
			foreach ( $attrs as $key => $attribute ) {
				if ( preg_match( '/^src\s*=/i', $attribute ) ) {
					$source = false;
				}
				if ( preg_match( '/^style\s*=\s*(["\x27]?)(.*?)\1\s*$/is', $attribute, $value ) ) {
					$position = $key;
					$style    = $value[2];
				}
			}
			$defaults = '';
			if ( ! preg_match( '/(?:^|;)\s*max-width\s*:/i', $style ) ) {
				$defaults .= 'max-width:100%;';
			}
			if ( $type !== 'audio' && ! preg_match( '/(?:^|;)\s*height\s*:/i', $style ) ) {
				$defaults .= 'height:auto;';
			}
			$insert = '';
			if ( $source && ! isset( wp_kses_allowed_html( 'post' )['source'] ) ) {
				$url = self::mediaSource( $parts, $index );
				if ( $url !== '' ) {
					$insert = 'src="' . $url . '" ';
				}
			}
			if ( $defaults !== '' ) {
				$attr = 'style="' . esc_attr( $defaults . $style ) . '" ';
				if ( $position === null ) {
					$insert .= $attr;
				} else {
					$attrs[ $position ] = $attr;
				}
			}
			if ( $insert !== '' ) {
				$attrs[0] = rtrim( $attrs[0] ) . ' ' . $insert;
			}
			$parts[ $index ] = implode( '', $attrs );
		}
		return implode( '', $parts );
	}

	/** Keep the first direct source on players when core drops source elements. */
	private static function mediaSource( array $parts, int $index ): string {
		while ( isset( $parts[ ++$index ] ) ) {
			$tag = trim( $parts[ $index ] );
			if ( $tag === '' ) {
				continue;
			}
			if ( ! preg_match( '/^<source\s/i', $tag ) ) {
				break;
			}
			$attrs = wp_kses_attr_parse( $tag );
			if ( $attrs ) {
				$values = array_change_key_case( wp_kses_hair( implode( '', array_slice( $attrs, 1, -1 ) ), wp_allowed_protocols() ) );
				$url    = esc_url( $values['src']['value'] ?? '' );
				if ( $url !== '' ) {
					return $url;
				}
			}
		}
		return '';
	}

	public static function widget( string $class, array $data, int $depth = 0 ): string {
		$stored = $class;
		$class  = Widgets::displayClass( $class );
		$data   = Audience::widget( $class, $data );
		if ( $data === null ) {
			return '';
		}
		if ( $class === 'SiteOrigin_Widget_Image_Widget' && PortableMedia::restricted( $data['image'] ?? $data['attachment_id'] ?? '' ) ) {
			return '';
		}
		if ( isset( Historic::WIDGETS[ $class ] ) ) {
			return self::safe( Historic::render( Historic::WIDGETS[ $class ], $data, true ) );
		}
		if ( Layout::isBuilderWidget( $class ) ) {
			$inner = Layout::decode( $data['panels_data'] ?? null );
			return $inner ? self::layout( NestedPlacement::display( $inner, true ), $depth + 1 ) : '';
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
				case 'WP_Widget_Media_Gallery':
				case 'WP_Widget_Media_Audio':
				case 'WP_Widget_Media_Video':
				case 'WP_Widget_Media_Image':
					$media  = PortableMedia::render( $class, $data );
					$output = $media !== '' ? $title . $media : '';
					break;
				case 'SiteOrigin_Widget_Image_Widget':
					$output = PortableMedia::bundleImage( $data );
					break;
				case 'WP_Widget_Custom_HTML':
					$output = $title . $text( 'content' );
					break;
				case 'WP_Widget_Block':
					$output = PortableBlocks::content( $text( 'content' ), $depth );
					break;
				case 'SiteOrigin_Widget_Editor_Widget':
				case 'AMP_Widget_Text':
				case 'WP_Widget_Text':
					$body   = ! empty( $data['autop'] ) || ! empty( $data['filter'] ) ? wpautop( $text( 'text' ) ) : $text( 'text' );
					$output = $title . PortableMedia::textGalleries( $body );
					break;
				default:
					$output = MissingWidget::body( $class, $data, $depth, $title );
			}
		}
		return self::safe( (string) apply_filters( 'siteorigin_panels_portable_widget', $output, $stored, $data ) );
	}

	/** WordPress resolves get_permalink( 0 ) against the active loop.
	 * An empty selection must not turn into a link to the surrounding page. */
	public static function destination( string $url ): string {
		// Button destinations can depend on a shortcode provider that is
		// currently inactive. Keep the label and skip the unresolved target.
		// Bracketed hosts and nested query keys are normal URL syntax.
		if ( strpos( $url, '[' ) !== false ) {
			$test = preg_replace( '/[?&][^#?=&\[\]]+(?:\[[^#?=&\[\]]*\])+=/', '=', $url );
			if ( preg_match( '/\[[\pL_][\pL\pN._-]*(?:\s+[^\[\]]*)?\/?\]/u', $test ) ) {
				return '';
			}
		}
		if ( ! preg_match( '/^post:\s*(\d+)$/', $url, $match ) ) {
			return $url;
		}
		$id = Layout::positiveInt( $match[1], true );
		return $id ? (string) get_permalink( $id ) : '';
	}

	private static function link( string $url, string $body ): string {
		$url = self::destination( $url );
		return $body !== '' && esc_url( $url ) !== '' ? '<a href="' . esc_url( $url ) . '">' . $body . '</a>' : $body;
	}
}
