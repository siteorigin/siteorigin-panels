<?php
namespace SiteOrigin\Panels;

/** Read previously published [siteorigin_widget] content without writing shortcodes on new saves. */
class WidgetShortcode {
	public static $text_widgets = array(
		'SiteOrigin_Widget_Editor_Widget',
		'SiteOrigin_Panels_Widgets_Layout',
		'WP_Widget_Black_Studio_TinyMCE',
		'WP_Widget_Text',
	);
	private static $depth       = 0;

	public static function init() {
		add_shortcode( 'siteorigin_widget', array( self::class, 'shortcode' ) );
		// After blocks, before wptexturize can change the quotes on an
		// unregistered shortcode. Leave registered tags for do_shortcode.
		add_filter( 'the_content', array( self::class, 'pending' ), 9 );
		// Let core run the active providers before checking for unhandled tags.
		add_filter( 'the_content', array( self::class, 'readable' ), 12 );
		add_filter( 'get_the_excerpt', array( self::class, 'readable' ), 12 );
	}

	/** Leave non-string filter values and editor source unchanged. */
	public static function readable( $html ) {
		return is_string( $html ) ? self::withoutSettings( $html ) : $html;
	}

	public static function withoutSettings( string $text ): string {
		if ( stripos( $text, 'siteorigin_widget' ) === false ) {
			return $text;
		}
		return ShortcodeCopies::withoutInputs( ShortcodeCopies::withoutBakery( $text ) );
	}

	/** Preserve active handlers for the outer content filter and original mirror APIs. */
	public static function rendered( string $html ): string {
		if ( stripos( $html, 'siteorigin_widget' ) === false || ! empty( $GLOBALS['SITEORIGIN_PANELS_POST_CONTENT_RENDER'] ) ) {
			return $html;
		}
		if ( Seo::indexing() || ! doing_filter( 'the_content' ) ) {
			return self::withoutSettings( $html );
		}
		return self::pending( $html );
	}

	public static function pending( $html ) {
		if ( ! is_string( $html ) || stripos( $html, 'siteorigin_widget' ) === false ) {
			return $html;
		}
		if ( ! shortcode_exists( 'siteorigin_widget_vc' ) ) {
			$html = ShortcodeCopies::withoutBakery( $html );
		}
		return shortcode_exists( 'siteorigin_widget' ) ? $html : ShortcodeCopies::withoutInputs( $html );
	}

	public static function embedded( array $widget ): bool {
		foreach ( array( 'title', 'text', 'content' ) as $key ) {
			$value = $widget[ $key ] ?? null;
			if ( is_string( $value ) && self::withoutSettings( $value ) !== $value ) {
				return true;
			}
		}
		return false;
	}

	public static function add_filters() {
		add_filter( 'siteorigin_panels_the_widget_html', array( self::class, 'widget_html' ), 10, 4 );
	}

	public static function remove_filters() {
		remove_filter( 'siteorigin_panels_the_widget_html', array( self::class, 'widget_html' ), 10 );
	}

	public static function encode_data( $data ) {
		$json = wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP );
		return $json === false ? '' : '<input type="hidden" value="' . esc_textarea( $json ) . '" />';
	}

	public static function decode_data( $string ) {
		$class = func_get_args()[1] ?? '';
		if ( ! is_string( $string ) ) {
			return array();
		}
		$value = null;
		if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
			$tags = new \WP_HTML_Tag_Processor( $string );
			if ( $tags->next_tag( 'INPUT' ) ) {
				$value = $tags->get_attribute( 'value' );
			}
		} elseif ( preg_match( '/<input\b[^>]*\bvalue\s*=\s*(["\'])(.*?)\1/is', $string, $match ) ) {
			$value = html_entity_decode( $match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		return is_string( $value ) ? self::payload( $value, $class ) : array();
	}

	/**
	 * WordPress once unslashed a second time when updating post_content.
	 * The wrapper arguments then contain unescaped HTML quotes. Only the
	 * widget instance is needed. Never interpret the old wrapper markup.
	 */
	public static function payload( string $raw, string $class = '' ): array {
		$decoded = Layout::decode( $raw );
		if ( $decoded ) {
			return $decoded;
		}
		$boundary = strrpos( $raw, ',"args":{"before_widget":' );
		if ( ! $boundary ) {
			return array();
		}
		$fragment = substr( $raw, 0, $boundary ) . '}';
		$decoded  = Layout::decode( $fragment );
		if ( $decoded ) {
			return $decoded;
		}
		// Custom HTML has a known two-field shape. A quoted link inside
		// the last string can be recovered without guessing JSON boundaries.
		if ( Widgets::displayClass( $class ) === 'WP_Widget_Custom_HTML' && preg_match( '/^\{"instance":\{"title":"([^"]*)","content":"(.*)"\}\}\z/s', $fragment, $parts ) ) {
			return array(
				'instance' => array(
					'title'   => $parts[1],
					'content' => $parts[2],
				),
			);
		}
		return array();
	}

	public static function escape_widget_data( $data ) {
		if ( ! is_array( $data ) ) {
			return array();
		}
		return map_deep(
			$data,
			static function ( $value ) {
				return is_scalar( $value ) ? esc_html( (string) $value ) : '';
			}
		);
	}

	public static function shortcode( $attr, $content ) {
		if ( self::$depth >= 8 ) {
			return '';
		}
		$props = shortcode_atts(
			array(
				'class' => '',
				'id'    => '',
			),
			(array) $attr,
			'siteorigin_widget'
		);
		if ( ! is_string( $props['class'] ) ) {
			return '';
		}
		$name   = Layout::widgetClass( html_entity_decode( $props['class'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$spec   = self::decode_data( $content, $name );
		$values = $spec['instance'] ?? null;
		if ( ! $name || ! is_array( $values ) ) {
			return '';
		}
		$widget = Widgets::resolve( $name );
		if ( ! $widget ) {
			return Portable::widget( $name, $values );
		}
		++self::$depth;
		try {
			$instance = self::escape_widget_data( $values );
			$args     = array(
				'before_widget' => '',
				'after_widget'  => '',
				'before_title'  => '<h3 class="widget-title">',
				'after_title'   => '</h3>',
				'widget_id'     => Layout::identifier( $props['id'] ) ?: wp_unique_id( 'so-shortcode-' ),
			);
			$output   = Html::capture(
				static function () use ( $widget, $args, $instance ) {
					$widget->widget( $args, $instance );
				}
			);
			return wp_kses_post( $output );
		} finally {
			--self::$depth;
		}
	}

	public static function get_shortcode( $widget, $args, $instance ) {
		if ( ! $widget instanceof \WP_Widget || ! is_array( $instance ) ) {
			return '';
		}
		$tag = apply_filters( 'siteorigin_panels_cache_shortcode', 'siteorigin_widget', $widget, $instance, $args );
		if ( ! is_string( $tag ) || ! preg_match( '/^[a-zA-Z0-9_-]+\z/', $tag ) ) {
			return '';
		}
		$payload = self::encode_data(
			array(
				'instance' => Widgets::values( $instance ),
				'args'     => (array) $args,
			)
		);
		$class   = str_replace( '\\', '&#92;', esc_attr( get_class( $widget ) ) );
		return '[' . $tag . ' class="' . $class . '"]' . $payload . '[/' . $tag . ']';
	}

	public static function widget_html( $html, $widget, $args, $instance ) {
		if ( $html || empty( $GLOBALS['SITEORIGIN_PANELS_POST_CONTENT_RENDER'] ) || ! $widget instanceof \WP_Widget ||
			in_array( get_class( $widget ), self::$text_widgets, true ) ) {
			return $html;
		}
		return self::get_shortcode( $widget, $args, $instance );
	}
}
