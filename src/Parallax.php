<?php
namespace SiteOrigin\Panels;

/** Two stored background modes share the front-end observer and motion preferences. */
final class Parallax {
	public static function legacy(): bool {
		return siteorigin_panels_setting( 'parallax-type' ) === 'legacy';
	}

	private static function number( $key, $default, $min, $max ) {
		$value = siteorigin_panels_setting( $key );
		return is_numeric( $value ) && is_finite( (float) $value ) ? max( $min, min( $max, (float) $value ) ) : $default;
	}

	public static function options(): array {
		$disabled = ! empty( siteorigin_panels_setting( 'parallax-mobile' ) );
		return array(
			'mobile-breakpoint'       => Settings::width( 'mobile' ) . 'px',
			'disable-parallax-mobile' => $disabled,
			'parallax-mobile'         => $disabled,
			'delay'                   => self::number( 'parallax-delay', 0.4, 0, 10 ),
			'scale'                   => self::number( 'parallax-scale', 1.2, 1.1, 10 ),
		);
	}

	/** Register the old dependency handles without shipping three copies of the runtime. */
	public static function register() {
		foreach ( array( 'siteorigin-panels-front-styles', 'siteorigin-parallax', 'simpleParallax' ) as $handle ) {
			if ( ! wp_script_is( $handle, 'registered' ) ) {
				wp_register_script( $handle, false, array( 'siteorigin-panels-front' ), SITEORIGIN_PANELS_VERSION, true );
			}
		}
		add_action( 'wp_print_styles', array( self::class, 'standaloneStyles' ) );
		add_action( 'wp_footer', array( self::class, 'standaloneStyles' ), 18 );
	}

	/** A slider block or a sidebar can request motion without a layout on the page. */
	public static function standaloneStyles() {
		if ( wp_style_is( 'siteorigin-panels-front', 'enqueued' ) || wp_style_is( 'siteorigin-panels-front', 'done' ) ) {
			return;
		}
		foreach ( array( 'siteorigin-parallax', 'simpleParallax' ) as $handle ) {
			if ( wp_script_is( $handle, 'enqueued' ) && in_array( 'siteorigin-panels-front', wp_scripts()->registered[ $handle ]->deps ?? array(), true ) ) {
				wp_enqueue_style( 'siteorigin-panels-front' );
				return;
			}
		}
	}

	/** Classic themes and the first Widgets Bundle use these two public objects. */
	public static function globals() {
		$container = Plugin::container_settings();
		$panels    = array(
			'fullContainer' => is_string( $container['container'] ?? null ) ? $container['container'] : 'body',
			'stretchRows'   => empty( $container['css_override'] ),
		);
		$flags     = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
		wp_add_inline_script(
			'siteorigin-panels-front',
			'window.panelsStyles=' . wp_json_encode( $panels, $flags ) . ';window.parallaxStyles=' . wp_json_encode( self::options(), $flags ) . ';',
			'before'
		);
	}

	private static function enabled( $style ): bool {
		return Styles::is_background_parallax( $style['background_display'] ?? '' ) &&
			( ! empty( $style['background_image_attachment'] ) || ! empty( $style['background_image_attachment_fallback'] ) );
	}

	public static function attributes( $attrs, $style ) {
		if ( ! self::enabled( $style ) ) {
			return $attrs;
		}
		$attrs['class'][]           = 'so-parallax';
		$attrs['data-so-static-at'] = siteorigin_panels_setting( 'parallax-mobile' ) ? Settings::width( 'mobile' ) : 0;
		if ( self::legacy() ) {
			$id    = $style['background_image_attachment'] ?? 0;
			$image = Styles::get_attachment_image_src( $id, $style['background_image_size'] ?? 'full' );
			// Marked external images also include the unmarked URL in slot 1.
			$width = is_numeric( $id ) ? 1 : 2;
			$url   = Styles::backgroundUrl( $image[0] ?? ( $style['background_image_attachment_fallback'] ?? '' ) );
			if ( $url !== '' ) {
				wp_enqueue_script( 'siteorigin-panels-front' );
				$attrs['data-siteorigin-parallax'] = wp_json_encode(
					array(
						'backgroundUrl'    => $url,
						'backgroundSize'   => array( (int) ( $image[ $width ] ?? 0 ), (int) ( $image[ $width + 1 ] ?? 0 ) ),
						'backgroundSizing' => 'scaled',
						'limitMotion'      => self::number( 'parallax-motion', 0, 0, 1 ) ?: 'auto',
					)
				);
			}
		} else {
			$settings               = self::options();
			$attrs['data-so-scale'] = $settings['scale'];
			$attrs['data-so-delay'] = $settings['delay'];
		}
		return $attrs;
	}

	/** Use WordPress's responsive markup and scope image accelerator filters to this one attachment. */
	private static function image( $id, $size, $attributes ): string {
		$filters   = array(
			'photon_validate_image_url' => 'siteorigin_panels_photon_exclude_parallax_srcset',
			'jetpack_photon_skip_image' => 'siteorigin_panels_photon_exclude_parallax',
		);
		$temporary = array();
		foreach ( $filters as $hook => $callback ) {
			if ( is_callable( $callback ) && false === has_filter( $hook, $callback ) ) {
				add_filter( $hook, $callback, 10, 3 );
				$temporary[ $hook ] = $callback;
			}
		}
		try {
			return (string) wp_get_attachment_image( $id, $size, false, $attributes );
		} finally {
			foreach ( $temporary as $hook => $callback ) {
				remove_filter( $hook, $callback );
			}
		}
	}

	public static function layer( $before, $context ) {
		$style = $context['style'] ?? array();
		if ( ! self::enabled( $style ) || self::legacy() ) {
			return $before;
		}
		$attrs   = array(
			'alt'                      => '',
			'loading'                  => 'eager',
			'decoding'                 => 'async',
			'data-siteorigin-parallax' => 'true',
		);
		$opacity = $style['background_image_opacity'] ?? 100;
		if ( is_numeric( $opacity ) && (float) $opacity < 100 ) {
			$attrs['style'] = 'opacity:' . Styles::imageOpacity( $opacity, true );
		}
		$photo = '';
		$id    = $style['background_image_attachment'] ?? 0;
		if ( is_numeric( $id ) && (int) $id > 0 ) {
			$size  = $style['background_image_size'] ?? '';
			$photo = self::image( (int) $id, is_string( $size ) && $size ? $size : 'full', $attrs );
		}
		if ( ! $photo ) {
			$src = Styles::backgroundUrl( $style['background_image_attachment_fallback'] ?? '' );
			if ( $src === '' && CssMode::current() === 'modern' ) {
				// The earlier image layer used only attachments and their
				// fallbacks. Keep that appearance on upgraded Classic sites.
				$external = Styles::externalImage( $id );
				$src      = $external[0] ?? '';
			}
			if ( ! $src ) {
				return $before;
			}
			// Older core releases omit opacity from safe_style_css. Match the
			// attachment API by escaping the same fixed attributes here.
			$photo = '<img src="' . esc_url( $src ) . '"';
			foreach ( $attrs as $name => $value ) {
				$photo .= ' ' . $name . '="' . esc_attr( $value ) . '"';
			}
			$photo .= '>';
		}
		wp_enqueue_script( 'siteorigin-panels-front' );
		$crop = CssMode::current() === 'legacy' ? ' data-so-crop="classic"' : '';
		return $before . '<span class="so-parallax-layer" aria-hidden="true"' . $crop . '>' . $photo . '</span>';
	}
}
