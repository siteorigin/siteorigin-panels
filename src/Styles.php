<?php
namespace SiteOrigin\Panels;

/**
 * The stylesheet owns the layout algorithm. A page emits dimensions, colors and
 * a short track list. Existing theme and add-on selectors continue to work.
 */
class Styles {
	use Spacing;

	private $rules = array();

	public function __construct() {
		$this->registerSpacing();
		add_action( 'wp_enqueue_scripts', array( $this, 'register_scripts' ), 5 );
		foreach ( array( 'row', 'cell', 'widget' ) as $scope ) {
			$base = "siteorigin_panels_{$scope}_style_";
			add_filter( $base . 'fields', array( $this, $scope . '_style_fields' ) );
			add_filter( $base . 'attributes', array( $this, 'general_style_attributes' ), 10, 2 );
			foreach ( array( 'css', 'mobile_css', 'tablet_css' ) as $suffix ) {
				$this->registerRule( $base . $suffix, 'general_style_' . $suffix, 2 );
			}
			$hook = "siteorigin_panels_inside_{$scope}_before";
			add_filter( $hook, array( $this, 'add_parallax' ), 10, 2 );
			add_filter( $hook, array( $this, 'add_overlay' ), 10, 2 );
			add_filter( $hook, array( $this, 'maybe_add_background_alt' ), 10, 2 );
		}
		add_filter( 'siteorigin_panels_row_style_attributes', array( $this, 'row_style_attributes' ), 10, 2 );
		$this->registerRule( 'siteorigin_panels_css_object', 'filter_css_object', 4 );
		foreach ( array( 'cell', 'widget' ) as $scope ) {
			$this->registerRule( 'siteorigin_panels_' . $scope . '_style_css', 'heading_color_css', 2 );
		}
	}

	private function registerRule( string $name, string $method, int $arguments ) {
		$callback = array( $this, $method );
		add_filter( $name, $callback, 10, $arguments );
		$this->rules[ $name ][] = array(
			'function'      => $callback,
			'accepted_args' => $arguments,
		);
	}

	private function originalRule( string $name ): bool {
		global $wp_filter;
		$priorities = $wp_filter[ $name ]->callbacks ?? array();
		return count( $priorities ) === 1 && array_values( $priorities[10] ?? array() ) === ( $this->rules[ $name ] ?? null );
	}

	/** A theme can remove, reorder or add callbacks between the two passes. */
	public function builtInRulesOnly(): bool {
		foreach ( array(
			'all',
			'siteorigin_panels_generated_css',
			'siteorigin_panels_css_cell_weight',
			'siteorigin_panels_css_cell_margin_bottom',
			'siteorigin_panels_css_cell_last_margin_bottom',
			'siteorigin_panels_css_row_collapse_point',
			'siteorigin_panels_general_style_css',
			'siteorigin_panels_general_style_mobile_css',
			'siteorigin_panels_general_style_tablet_css',
		) as $name ) {
			if ( has_filter( $name ) ) {
				return false;
			}
		}
		foreach ( array_keys( $this->rules ) as $name ) {
			if ( ! $this->originalRule( $name ) ) {
				return false;
			}
		}
		return true;
	}

	public static function single() {
		static $instance;
		if ( ! isset( $instance ) ) {
			$instance = new self();
		}
		return $instance;
	}

	/** The old unpadded stretch mode only applied top and bottom padding. */
	public static function full_width_stretched_legacy_padding( &$style, $field ) {
		if ( ( $style['row_stretch'] ?? '' ) !== 'full-stretched' || ! is_string( $style[ $field ] ?? null ) ) {
			return;
		}
		$clean = self::length( $style[ $field ] );
		if ( $clean === '' ) {
			return;
		}
		$box  = explode( ' ', $clean );
		$zero = preg_match( '/[a-z%]+$/i', $box[0], $unit ) ? '0' . $unit[0] : '0';
		// Before the two stretched modes merged, one or two lengths became
		// three CSS values ending in zero. Decimal and variable units made an
		// invalid shorthand, so retain their normal vertical spacing instead.
		$bottom          = $box[2] ?? ( preg_match( '/^\d+[a-z%]*$/iD', $box[0] ) ? $zero : $box[0] );
		$style[ $field ] = implode( ' ', array( $box[0], $zero, $bottom, $zero ) );
	}

	public static function length( $value, $fallback = '' ): string {
		if ( $value === '' || ! is_scalar( $value ) || is_bool( $value ) ) {
			return $fallback;
		}
		if ( is_int( $value ) ) {
			return $value === 0 ? '0' : $value . 'px';
		}
		// Rows and widgets often repeat the same spacing at each breakpoint.
		// Remember only validated lengths, never a caller's fallback or filtered CSS.
		static $lengths = array();
		$input          = trim( (string) $value );
		if ( isset( $lengths[ $input ] ) ) {
			return $lengths[ $input ];
		}
		$unit  = '[-+]?(?:\d+\.?\d*|\.\d+)(?:px|rem|em|%|v[wh]|vmin|vmax|[sld]v[wh]|cqw|ch|lh|ex|pt|cm|in|mm|pc)?';
		$parts = preg_split( '/\s+/', $input );
		if ( count( $parts ) > 4 ) {
			return $fallback;
		}
		foreach ( $parts as &$part ) {
			if ( $part === 'auto' || preg_match( '/^var\(--[a-z0-9_-]+\)\z/i', $part ) ) {
				continue;
			}
			if ( ! preg_match( '/^' . $unit . '\z/i', $part ) ) {
				return $fallback;
			}
			if ( is_numeric( $part ) && (float) $part !== 0.0 ) {
				$part .= 'px';
			}
		}
		$result = implode( ' ', $parts );
		if ( count( $lengths ) < 128 && strlen( $input ) <= 128 ) {
			$lengths[ $input ] = $result;
		}
		return $result;
	}

	public static function color( $value ): string {
		if ( ! is_string( $value ) || $value === '' ) {
			return '';
		}
		$value = trim( $value );
		return preg_match( '/^(?:#[a-f0-9]{3,4}|#[a-f0-9]{6}|#[a-f0-9]{8}|[a-z]+|var\(--[a-z0-9_-]+\)|(?:rgba?|hsla?|oklch|oklab|hwb)\([\d.%+, \/-]+\))\z/i', $value ) ? $value : '';
	}

	private static function custom( $text ): array {
		$rules = array();
		if ( ! is_string( $text ) || $text === '' ) {
			return $rules;
		}
		// Keep the site's CSS filter in control. Older core lists omit outline
		// properties used by themes for keyboard focus and decorative borders.
		if ( stripos( $text, 'outline' ) !== false ) {
			$outline = static function ( $properties ) {
				return array_merge( $properties, array( 'outline', 'outline-color', 'outline-offset', 'outline-style', 'outline-width' ) );
			};
			add_filter( 'safe_style_css', $outline, PHP_INT_MIN );
		}
		try {
			$allowed = safecss_filter_attr( str_replace( array( "\r", "\n" ), ';', $text ) );
		} finally {
			if ( isset( $outline ) ) {
				remove_filter( 'safe_style_css', $outline, PHP_INT_MIN );
			}
		}
		foreach ( explode( ';', $allowed ) as $pair ) {
			if ( strpos( $pair, ':' ) !== false ) {
				list($key, $value)     = explode( ':', $pair, 2 );
				$rules[ trim( $key ) ] = trim( $value );
			}
		}
		return $rules;
	}

	public static function get_attachment_image_src( $image, $size = 'full' ) {
		if ( is_numeric( $image ) ) {
			return (int) $image > 0 ? wp_get_attachment_image_src( (int) $image, is_string( $size ) ? $size : 'full' ) : false;
		}
		return self::externalImage( $image );
	}

	/**
	 * Older style imports store URL#widthxheight in the attachment field.
	 * Keep the original four public fields and never fetch a remote size.
	 *
	 * @return array|false Marked URL, base URL, width and height.
	 */
	public static function externalImage( $image ) {
		if ( ! is_string( $image ) || strpos( $image, '#' ) === false ) {
			return false;
		}
		list( $url, $size ) = explode( '#', $image, 2 );
		$dimensions         = explode( 'x', $size, 3 );
		if ( count( $dimensions ) !== 2 || ! Layout::positiveInt( $dimensions[0], true ) || ! Layout::positiveInt( $dimensions[1], true ) ) {
			return false;
		}
		// Require an explicit web URL or a root-relative path. Never let
		// URL sanitization turn an ID, a missing file or plain text into a host.
		if ( ! preg_match( '~^(?:(?:https?:)?//[^/]|/[^/])~i', $url ) || self::backgroundUrl( $url ) !== $url ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		if ( ! $parts || isset( $parts['user'] ) || isset( $parts['pass'] ) || ( ( isset( $parts['scheme'] ) || substr( $url, 0, 2 ) === '//' ) && empty( $parts['host'] ) ) ) {
			return false;
		}
		return array( $image, $url, $dimensions[0], $dimensions[1] );
	}

	public static function is_background_parallax( $type ) {
		return in_array( $type, array( 'parallax', 'parallax-original' ), true );
	}

	public static function register_scripts() {
		if ( ! wp_script_is( 'siteorigin-panels-front', 'registered' ) ) {
			wp_register_script( 'siteorigin-panels-front', siteorigin_panels_url( 'assets/front.js' ), array(), Editor::version( 'front.js' ), true );
			Parallax::globals();
		}
		Parallax::register();
	}

	public function add_parallax( $output, $context ) {
		return Parallax::layer( $output, $context );
	}

	public static function has_overlay( $context ) {
		return self::imageOverlay( $context['style'] ?? array() ) || apply_filters( 'siteorigin_panels_overlay', false, $context );
	}

	private static function imageOverlay( $style ): bool {
		return isset( $style['background_image_opacity'] ) && is_numeric( $style['background_image_opacity'] ) &&
			(float) $style['background_image_opacity'] < 100 &&
			( ! empty( $style['background_image_attachment'] ) || ! empty( $style['background_image_attachment_fallback'] ) );
	}

	/** Keep the historical slider rendering on upgrades without rewriting its stored value. */
	public static function imageOpacity( $percent, bool $photo = false ): float {
		$value = is_numeric( $percent ) ? min( 100, max( 0, (float) $percent ) ) : 100;
		if ( $value < 10 && CssMode::current() === 'legacy' ) {
			// The CSS overlay skipped an empty value, whereas the parallax
			// image set zero explicitly. A single digit represented tenths.
			if ( ! $photo && empty( $percent ) ) {
				return 1.0;
			}
			return (int) $value / 10;
		}
		return $value / 100;
	}

	public function add_overlay( $html, $context ) {
		$custom = (bool) apply_filters( 'siteorigin_panels_overlay', false, $context );
		if ( ! $custom && ! self::imageOverlay( $context['style'] ?? array() ) ) {
			return $html;
		}
		// The original Premium video module prints its media directly in the callback.
		$content = Html::capture(
			static function () use ( $context, $custom ) {
				$extra = apply_filters( 'siteorigin_panels_overlay_content', '', $context, $custom );
				if ( is_string( $extra ) ) {
					echo $extra;
				}
			}
		);
		// The image layer uses the wrapper pseudo-element. Only extensions need real markup.
		if ( $custom || $content !== '' ) {
			$html .= '<div class="panel-background-overlay" aria-hidden="true">' . $content . '</div>';
		}
		return $html;
	}

	public function maybe_add_background_alt( $before, $context ) {
		$style = $context['style'] ?? array();
		$text  = $style['background_image_alt'] ?? '';
		if ( is_string( $text ) && trim( $text ) !== '' && ( ! empty( $style['background_image_attachment'] ) || ! empty( $style['background_image_attachment_fallback'] ) ) ) {
			$hook    = current_filter();
			$kind    = strpos( $hook, 'inside_row' ) !== false ? 'row' : ( strpos( $hook, 'inside_cell' ) !== false ? 'cell' : 'widget' );
			$before .= '<span class="so-panels-background-alt so-sr-only ' . $kind . '">' . esc_html( $text ) . '</span>';
		}
		return $before;
	}

	public static function backgroundUrl( $source ): string {
		if ( $source === 'false' || $source === '0' ) {
			return '';
		}
		$url = is_string( $source ) ? esc_url_raw( $source, array( 'http', 'https' ) ) : '';
		return $url && ! preg_match( '/[(){}<>"\'\\\\;]/', $url ) ? $url : '';
	}

	public static function generate_background_style( $style, &$css = array(), $general_css = false ) {
		$color = self::color( $style['background'] ?? '' );
		if ( $color !== '' ) {
			$css['background-color'] = $color;
		}
		// A separate responsive image handles modern parallax, including
		// opacity. Avoid a second download of the full-size CSS background.
		if ( self::is_background_parallax( $style['background_display'] ?? '' ) && ! Parallax::legacy() ) {
			return $css;
		}
		$asset  = self::get_attachment_image_src( $style['background_image_attachment'] ?? 0, $style['background_image_size'] ?? 'full' );
		$source = $asset[0] ?? ( $style['background_image_attachment_fallback'] ?? '' );
		if ( is_string( $source ) && $source !== '' ) {
			$url = self::backgroundUrl( $source );
			if ( ! $url ) {
				return $css;
			}
			$mode    = $style['background_display'] ?? 'tile';
			$image   = 'url("' . $url . '")';
			$classic = CssMode::current() === 'legacy';
			$overlay = self::imageOverlay( $style );
			if ( $overlay ) {
				$css['--so-image']   = $image;
				$css['--so-opacity'] = self::imageOpacity( $style['background_image_opacity'] );
			} else {
				$css['background-image'] = $image;
			}
			if ( $mode === 'tile' ) {
				$css['background-repeat'] = 'repeat';
				if ( $classic && $overlay ) {
					$css['background-position'] = '0% 0%';
				}
			} elseif ( $classic && $mode === 'contain' ) {
				// A bare row inherits the theme's placement. The old overlay
				// was a separate background with the browser defaults.
				$css['background-size'] = 'contain';
				if ( $overlay ) {
					$css['background-position'] = '0% 0%';
					$css['background-repeat']   = 'repeat';
				}
			} else {
				$css['background-repeat']   = 'no-repeat';
				$css['background-position'] = 'center';
				if ( $mode !== 'center' ) {
					$css['background-size'] = $mode === 'contain' ? 'contain' : 'cover';
				}
			}
			if ( $mode === 'fixed' ) {
				$css['background-attachment'] = 'fixed';
			}
			if ( self::is_background_parallax( $mode ) ) {
				$css['background-size']     = 'var(--so-parallax-size, cover)';
				$css['background-position'] = 'center var(--so-parallax-y, 50%)';
			}
		}
		return $css;
	}

	public static function generate_box_shadow_css( $prefix, $style ) {
		$parts = ! empty( $style[ $prefix . '_inset' ] ) ? array( 'inset' ) : array();
		foreach ( array(
			'offset_horizontal' => '0',
			'offset_vertical'   => '5px',
			'blur'              => '15px',
			'spread'            => '0',
		) as $field => $default ) {
			$parts[] = self::length( $style[ $prefix . '_' . $field ] ?? '', $default );
		}
		$color = self::color( $style[ $prefix . '_color' ] ?? '' );
		$alpha = $style[ $prefix . '_opacity' ] ?? null;
		if ( is_numeric( $alpha ) && preg_match( '/^#(?:[0-9a-f]{3}|[0-9a-f]{6})\z/i', $color ) ) {
			$rgb   = Color::hex2rgb( $color );
			$color = 'rgba(' . implode( ',', $rgb ) . ',' . ( max( 0, min( 100, $alpha ) ) / 100 ) . ')';
		}
		$parts[] = $color ?: ( $prefix === 'box_shadow' ? 'rgba(0,0,0,.15)' : 'rgba(0,0,0,.3)' );
		return array( 'box-shadow' => implode( ' ', $parts ) );
	}

	public static function general_style_attributes( $attributes, $style ) {
		$classes = (array) ( $attributes['class'] ?? array() );
		if ( ! empty( $style['id'] ) && is_string( $style['id'] ) ) {
			$attributes['id'] = Layout::identifier( $style['id'] );
		}
		if ( ! empty( $style['class'] ) ) {
			$names   = is_string( $style['class'] ) ? preg_split( '/\s+/', $style['class'], -1, PREG_SPLIT_NO_EMPTY ) : (array) $style['class'];
			$classes = array_merge( $classes, $names );
		}
		if ( ! empty( $style['border_radius'] ) ) {
			$classes[] = 'so-rounded';
		}
		if ( self::has_overlay( array( 'style' => $style ) ) ) {
			$classes[] = 'so-layered';
		}
		$attributes['class'] = $classes;
		return Parallax::attributes( $attributes, $style );
	}

	public static function row_style_attributes( $attributes, $style ) {
		$mode = $style['row_stretch'] ?? '';
		if ( in_array( $mode, array( 'full-stretched', 'full-stretched-padded' ), true ) ) {
			$mode = 'full-width-stretch';
		}
		$custom = ! empty( $mode ) && is_string( $mode ) && Layout::identifier( $mode ) === $mode && CssMode::current() === 'legacy';
		if ( $custom || in_array( $mode, array( 'full', 'full-width-stretch' ), true ) ) {
			wp_enqueue_script( 'siteorigin-panels-front' );
			$attributes['class'][]           = 'siteorigin-panels-stretch';
			$attributes['data-stretch-type'] = $mode;
			$attributes['data-so-container'] = apply_filters( 'siteorigin_panels_full_width_container', siteorigin_panels_setting( 'full-width-container' ) );
			if ( self::stretchColor( $style ) !== '' ) {
				$attributes['class'][] = 'so-stretch-color';
			}
			if ( self::stretchImage( $style ) ) {
				$attributes['class'][] = 'so-stretch-image';
			}
		}
		if ( ! empty( $style['full_height'] ) ) {
			$attributes['class'][] = 'so-full-height';
		}
		return $attributes;
	}

	private static function stretchImage( $style ): bool {
		return ( ! empty( $style['background_image_attachment'] ) || ! empty( $style['background_image_attachment_fallback'] ) )
			&& empty( $style['row_css'] ) && CssMode::current() === 'legacy';
	}

	/** A plain fill can extend past the content without enlarging the document. */
	private static function stretchColor( $style ): string {
		foreach ( array( 'border_color', 'border_radius', 'background_image_attachment', 'background_image_attachment_fallback', 'row_css' ) as $field ) {
			if ( ! empty( $style[ $field ] ) ) {
				return '';
			}
		}
		return self::color( $style['background'] ?? null );
	}

	public static function wrapper( string $section, array $style, string $key ): string {
		$classic = CssMode::current() === 'legacy';
		$attrs   = array(
			'class' => array(),
			'style' => '',
		);
		if ( $section !== 'row' && isset( $style['heading_color'] ) && self::color( $style['heading_color'] ) !== '' ) {
			$attrs['class'][] = 'so-heading-color';
		}
		if ( $style && siteorigin_panels_setting( 'inline-styles' ) ) {
			self::full_width_stretched_legacy_padding( $style, 'padding' );
			$inline = array(
				'padding' => $classic && empty( $style['padding'] ) ? '' : self::length( $style['padding'] ?? null ),
				'margin'  => $section === 'widget' || ( $classic && empty( $style['margin'] ) ) ? '' : self::length( $style['margin'] ?? null ),
			);
			$border = self::color( $style['border_color'] ?? '' );
			if ( $border !== '' ) {
				$inline['border-width'] = self::length( $style['border_thickness'] ?? '', '1px' );
				$inline['border-style'] = 'solid';
				$inline['border-color'] = $border;
			}
			$inline         = Css::declarations( $inline );
			$attrs['style'] = $inline === '' ? '' : $inline . ';';
		}
		$attrs = (array) apply_filters( "siteorigin_panels_{$section}_style_attributes", $attrs, $style );
		$attrs = (array) apply_filters( 'siteorigin_panels_general_style_attributes', $attrs, $style );
		// A stored option can belong to a disabled control or an inactive add-on.
		// Classic themes rely on direct-child selectors when it produces no CSS.
		if ( $classic && empty( $attrs['style'] ) ) {
			unset( $attrs['style'] );
		}
		if ( ! array_filter( $attrs ) && ( $classic || ! self::decorated( $style ) ) && ! self::filteredWrapper( $section, $style ) ) {
			return '';
		}
		$classes = array_merge( (array) ( $attrs['class'] ?? array() ), array( "panel-$section-style", "panel-$section-style-for-$key" ) );
		if ( $classic ) {
			$classes = explode( ' ', Html::tokens( $classes ) );
		}
		$attrs['class'] = $classes;
		$attrs['class'] = apply_filters( "siteorigin_panels_{$section}_style_classes", $classes, $attrs, $style );
		return Html::div( $attrs );
	}

	private static function decorated( array $style ): bool {
		$layout = array( 'cell_class', 'cell_alignment', 'collapse_order', 'collapse_behaviour', 'bottom_margin', 'gutter', 'mobile_bottom_margin', 'mobile_cell_margin', 'tablet_bottom_margin', 'vertical_alignment' );
		foreach ( $style as $name => $value ) {
			if ( ! in_array( $name, $layout, true ) && ! in_array( $value, array( '', false, null, array() ), true ) ) {
				return true;
			}
		}
		return false;
	}

	public static function general_style_css( $css, $style ) {
		if ( ! $style ) {
			return $css;
		}
		self::generate_background_style( $style, $css );
		$border = self::color( $style['border_color'] ?? '' );
		if ( $border && ! siteorigin_panels_setting( 'inline-styles' ) ) {
			$css['border-color'] = $border;
			$css['border-width'] = self::length( $style['border_thickness'] ?? '', '1px' );
			$css['border-style'] = 'solid';
		}
		$text = self::color( $style['font_color'] ?? '' );
		if ( $text ) {
			$css['color'] = $text;
		}
		$classic = CssMode::current() === 'legacy';
		if ( isset( $style['padding'] ) && ( ! $classic || ! empty( $style['padding'] ) ) && ! siteorigin_panels_setting( 'inline-styles' ) ) {
			self::full_width_stretched_legacy_padding( $style, 'padding' );
			$css['padding'] = self::length( $style['padding'] );
		}
		if ( $classic ) {
			// A theme can share one field definition across all three levels.
			foreach ( array( 'row', 'cell', 'widget' ) as $level ) {
				$source = $style[ $level . '_css' ] ?? '';
				if ( is_string( $source ) && $source !== '' ) {
					$css = self::custom( $source ) + $css;
					break;
				}
			}
		}
		if ( ! empty( $style['box_shadow'] ) && ( ! $classic || ! empty( $style['box_shadow_color'] ) ) ) {
			$css['box-shadow'] = self::generate_box_shadow_css( 'box_shadow', $style )['box-shadow'];
		}
		if ( $classic && ! empty( $style['box_shadow_hover'] ) && empty( $css['transition'] ) ) {
			$css['transition'] = '300ms ease-in-out box-shadow';
		}
		if ( isset( $style['border_radius'] ) ) {
			$css['border-radius'] = self::length( $style['border_radius'] );
		}
		if ( ! empty( $style['full_height'] ) && ( $classic || has_filter( 'siteorigin_panels_row_style_full_height' ) ) ) {
			$css['min-height'] = apply_filters( 'siteorigin_panels_row_style_full_height', '100vh' );
		}
		return $css;
	}

	public static function heading_color_css( $css, $style ) {
		$color = self::color( $style['heading_color'] ?? '' );
		if ( $color !== '' ) {
			$css['--so-heading-color'] = $color;
		}
		return $css;
	}

	private static function spacing( array $css, array $style, string $prefix ): array {
		$key = $prefix . 'padding';
		if ( isset( $style[ $key ] ) && ( ! empty( $style[ $key ] ) || CssMode::current() !== 'legacy' ) ) {
			self::full_width_stretched_legacy_padding( $style, $key );
			$css['padding'] = self::responsiveLength( $style[ $key ] );
		}
		if ( ( $style['background_display'] ?? '' ) === 'fixed' &&
			( ! empty( $style['background_image_attachment'] ) || ! empty( $style['background_image_attachment_fallback'] ) ) ) {
			$css['background-attachment'] = 'scroll';
		}
		return $css;
	}

	public static function general_style_mobile_css( $css, $style ) {
		if ( ! $style ) {
			return $css;
		}
		$css = self::spacing( $css, $style, 'mobile_' );
		if ( ! empty( $style['mobile_css'] ) && CssMode::current() === 'legacy' ) {
			return self::custom( $style['mobile_css'] ) + $css;
		}
		return $css;
	}

	public static function general_style_tablet_css( $css, $style ) {
		return $style ? self::spacing( $css, $style, 'tablet_' ) : $css;
	}

	private static function devices(): array {
		// Rows, cells and widgets use the same numeric breakpoints. Keep only
		// the last calculation, never declarations returned by extension filters.
		static $previous, $devices;
		$settings = siteorigin_panels_setting();
		$classic  = CssMode::current() === 'legacy';
		$mobile   = $settings['mobile-width'] ?? null;
		$tablet   = $settings['tablet-width'] ?? null;
		$current  = array(
			$classic,
			! empty( $settings['responsive'] ),
			! empty( $settings['tablet-layout'] ),
			is_numeric( $mobile ) ? $mobile : null,
			is_numeric( $tablet ) ? $tablet : null,
		);
		if ( $previous === $current ) {
			return $devices;
		}
		$devices = array( '' => 1920 );
		// Turning off column stacking used to leave responsive padding active.
		if ( $classic || ! empty( $settings['responsive'] ) ) {
			$mobile = Settings::width( 'mobile' );
			$tablet = Settings::width( 'tablet' );
			if ( ! empty( $settings['tablet-layout'] ) && $tablet > $mobile ) {
				$devices['tablet_'] = $tablet . ':' . ( $classic ? $mobile : $mobile + 1 );
			}
			$devices['mobile_'] = Css::maximum( $mobile );
		}
		$previous = $current;
		return $devices;
	}

	private static function properties( string $scope, string $prefix, array $style ): array {
		$props = (array) apply_filters( "siteorigin_panels_{$scope}_style_{$prefix}css", array(), $style );
		if ( $style ) {
			$field = $prefix ? $prefix . 'css' : $scope . '_css';
			if ( ! empty( $style[ $field ] ) && CssMode::current() !== 'legacy' ) {
				$props = self::custom( $style[ $field ] ) + $props;
			}
		}
		return (array) apply_filters( "siteorigin_panels_general_style_{$prefix}css", $props, $style );
	}

	/**
	 * Empty controls and saved subfield defaults produce no declarations by
	 * themselves. Check the current hooks on every element, since a widget
	 * can install a theme rule partway through a layout.
	 */
	private static function dormant( string $scope, array $style ): bool {
		global $wp_filter;
		static $defaults = array(
			'background_image_size' => true,
			'background_display'    => true,
			'border_thickness'      => true,
			'box_shadow'            => true,
			'box_shadow_opacity'    => true,
		);
		if ( $style && ( count( $style ) > count( $defaults ) || ! empty( $style['box_shadow'] ) ||
			( $style['background_display'] ?? 'tile' ) !== 'tile' || array_diff_key( $style, $defaults ) ) ) {
			return false;
		}
		if ( isset( $wp_filter['all'] ) || isset( $wp_filter['siteorigin_panels_general_style_css'] ) ||
			isset( $wp_filter['siteorigin_panels_general_style_mobile_css'] ) || isset( $wp_filter['siteorigin_panels_general_style_tablet_css'] ) ) {
			return false;
		}
		$styles = self::single();
		foreach ( array( 'css', 'mobile_css', 'tablet_css' ) as $suffix ) {
			if ( ! $styles->originalRule( "siteorigin_panels_{$scope}_style_{$suffix}" ) ) {
				return false;
			}
		}
		return true;
	}

	/** Even an empty layout can acquire a theme rule through a CSS-only filter. */
	private static function filteredWrapper( string $scope, array $style ): bool {
		if ( self::dormant( $scope, $style ) ) {
			return false;
		}
		foreach ( self::devices() as $prefix => $width ) {
			$properties = self::properties( $scope, $prefix, $style );
			if ( $properties && Css::declarations( $properties ) !== '' ) {
				return true;
			}
		}
		return false;
	}

	public static function add( Css $sheet, string $selector, string $scope, array $style ) {
		if ( get_class( $sheet ) === Css::class && self::dormant( $scope, $style ) ) {
			return;
		}
		$target  = $selector . ( $sheet->compact() ? '>' : '> ' ) . '.panel-' . $scope . '-style';
		$heading = false;
		foreach ( self::devices() as $prefix => $width ) {
			$props = self::properties( $scope, $prefix, $style );
			if ( $prefix === '' ) {
				$heading = ! empty( $props['--so-heading-color'] );
				if ( $scope === 'row' && ! empty( $style['row_stretch'] ) && self::stretchColor( $style ) !== '' ) {
					$props['--so-stretch-color'] = self::color( $props['background-color'] ?? null );
				}
			}
			$sheet->add_css( $target, $props, $width );
		}
		if ( $heading && ! $sheet->compact() ) {
			// External renderers do not necessarily load Page Builder's global stylesheet.
			$name   = $scope === 'cell' ? '.panel-grid-cell' : '.so-panel';
			$inside = ':where(' . $selector . ') > .panel-' . $scope . '-style :is(h1,h2,h3,h4,h5,h6)';
			$sheet->add_css( $name . $inside, array( 'color' => 'var(--so-heading-color)' ) );
			$sheet->add_css( $inside . ' a', array( 'color' => 'inherit' ) );
		}
		// Themes can add CSS to an unstyled element. Only skip the local
		// link and shadow rules after all responsive filters have run.
		if ( ! $style ) {
			return;
		}
		$classic = CssMode::current() === 'legacy';
		foreach ( array(
			'link_color'       => ' a',
			'link_color_hover' => ' a:hover',
		) as $field => $suffix ) {
			$color = self::color( $style[ $field ] ?? '' );
			if ( $color !== '' && ( ! $classic || $scope !== 'row' ) ) {
				$sheet->add_css( ( $classic ? $selector : $target ) . $suffix, array( 'color' => $color ) );
			}
		}
		if ( ! empty( $style['box_shadow_hover'] ) && ( ! $classic || ! empty( $style['box_shadow_hover_color'] ) ) ) {
			$sheet->add_css( $target . ':hover', self::generate_box_shadow_css( 'box_shadow_hover', $style ) );
		}
	}

	/** Compile styles for integrations that supply an already resolved layout. */
	public static function filter_css_object( $css, $panels_data, $post_id, $layout ) {
		if ( ! $css instanceof Css ) {
			return $css;
		}
		$id = Css::id( $post_id );
		foreach ( (array) $layout as $row => $group ) {
			self::add( $css, '#pg-' . $id . '-' . Css::id( $row ), 'row', (array) ( $group['style'] ?? array() ) );
			foreach ( $group['cells'] ?? array() as $cell => $column ) {
				self::add( $css, $css->element_selector( $id, $row, $cell ), 'cell', (array) ( $column['style'] ?? array() ) );
				foreach ( $column['widgets'] ?? array() as $i => $widget ) {
					self::add( $css, $css->element_selector( $id, $row, $cell, $i ), 'widget', (array) ( Layout::info( (array) $widget )['style'] ?? array() ) );
				}
			}
		}
		return $css;
	}

	/** Public subset used by themes defining their own section of the style dialog. */
	public static function get_general_style_fields( $id, $label ) {
		$id                = sanitize_key( $id );
		$all               = StyleFields::definitions( $id );
		$all['id']['name'] = sprintf(
			/* translators: %s is the name of a layout element such as a row. */
			__( '%s ID', 'siteorigin-panels' ),
			$label
		);
		$all['id']['label']   = $all['id']['name'];
		$all['class']['name'] = sprintf(
			/* translators: %s is the name of a layout element such as a row. */
			__( '%s Class', 'siteorigin-panels' ),
			$label
		);
		$all['class']['label'] = $all['class']['name'];
		$priority              = array(
			'id'         => 4,
			'class'      => 5,
			$id . '_css' => 10,
			'mobile_css' => 11,
			'padding'    => 7,
		);
		if ( siteorigin_panels_setting( 'tablet-layout' ) ) {
			$priority['tablet_padding'] = 8;
			if ( $id === 'widget' ) {
				$priority['tablet_margin'] = 7;
			}
		}
		if ( $id === 'widget' ) {
			$priority['mobile_margin'] = 8;
		}
		$priority += array(
			'mobile_padding'              => 9,
			'background'                  => 5,
			'background_image_attachment' => 6,
			'background_image_alt'        => 7,
			'background_display'          => 7,
			'background_image_size'       => 8,
			'background_image_opacity'    => 9,
			'border_color'                => 10,
			'border_thickness'            => 11,
			'border_radius'               => 12,
			'box_shadow'                  => 20,
			'box_shadow_hover'            => 25,
		);
		if ( $id === 'row' ) {
			$priority['full_height']       = 30;
			$all['full_height']['group']   = 'design';
			$all['full_height']['default'] = false;
		}
		$fields = array();
		foreach ( $priority as $field => $order ) {
			$fields[ $field ] = array( 'priority' => $order ) + $all[ $field ];
		}
		return $fields;
	}

	public static function row_style_fields( $fields ) {
		return $fields + StyleFields::definitions( 'row' );
	}

	public static function cell_style_fields( $fields ) {
		return $fields + StyleFields::definitions( 'cell' );
	}

	public static function widget_style_fields( $fields ) {
		return $fields + StyleFields::definitions( 'widget' );
	}
}
