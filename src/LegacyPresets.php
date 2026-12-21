<?php
namespace SiteOrigin\Panels;

/**
 * The optional pre-Bundle widgets store style:preset keys. Themes consume
 * their old variable names even when the new renderer uses CSS properties.
 */
final class LegacyPresets {
	const PALETTE = array(
		'white'     => '#F5F5F5',
		'charcoal'  => '#999999',
		'pink'      => '#f6778c',
		'orange'    => '#fece62',
		'green'     => '#b7d870',
		'blue'      => '#91dbf6',
		'purple'    => '#e5b2dd',
		'turquoise' => '#a2ebf1',
		'slate'     => '#a5b7c3',
		'black'     => '#333333',
	);

	public static function standard( string $id ): array {
		$frame = array(
			'background_color' => '#FCFCFC',
			'borders'          => '1px solid #D0D0D0',
		);
		$items = array();
		switch ( $id ) {
			case 'price-box':
				return array( 'clean' => $frame );
			case 'testimonial':
				return array( 'clean' => array() );
			case 'call-to-action':
				$light = array(
					'title_text_color'    => '#333333',
					'subtitle_text_color' => '#555555',
				);
				$dark  = array(
					'title_text_color'    => '#FFFFFF',
					'subtitle_text_color' => '#CCCCCC',
				);
				return array(
					'light_dashed' => array( 'texture' => 'light-dashed' ) + $light,
					'dark_dashed'  => array( 'texture' => 'dark-dashed' ) + $dark,
					'clean'        => $frame + $light + array(
						'texture'  => 'none',
						'rounding' => '0px',
					),
				);
			case 'list':
				foreach ( array_keys( self::PALETTE ) as $color ) {
					if ( $color !== 'white' ) {
						$items[ $color ] = array( 'image' => $color );
					}
				}
				break;
			case 'button':
				foreach ( self::PALETTE as $name => $hex ) {
					$items[ $name ] = array( 'background_color' => $hex );
				}
				foreach ( array( 'orange', 'green', 'blue' ) as $bright ) {
					$items[ $bright ]['text_darken'] = '37.5%';
				}
				foreach ( array(
					'white' => array( 45, 30 ),
					'slate' => array( 45, 15, 10 ),
					'black' => array( -75, -30, 17 ),
				) as $name => $values ) {
					foreach ( array( 'text_darken', 'text_shadow', 'inset_highlight' ) as $index => $variable ) {
						if ( isset( $values[ $index ] ) ) {
							$items[ $name ][ $variable ] = $values[ $index ] . '%';
						}
					}
				}
				break;
		}
		return $items;
	}

	public static function split( $selection ): array {
		if ( ! is_string( $selection ) || ! preg_match( '/^([a-z0-9_-]+):([a-z0-9_-]+)\z/i', $selection, $parts ) ) {
			return array( 'default', 'default' );
		}
		return array( $parts[1], $parts[2] );
	}

	public static function choices( $widget ): array {
		$options = array();
		foreach ( $widget->get_styles() as $group => $definition ) {
			foreach ( $widget->get_style_presets( $group ) as $key => $preset ) {
				if ( ! preg_match( '/^[A-Za-z0-9_-]+\z/', $key ) ) {
					continue;
				}
				$prefix                         = ( $definition['Name'] ?? $group ) . ' - ';
				$options[ $group . ':' . $key ] = $prefix . ucwords( str_replace( array( '_', '-' ), ' ', $key ) );
			}
		}
		return $options;
	}

	public static function styleData( array $paths, string $slug, string $name ) {
		if ( ! preg_match( '/^[a-z0-9_-]+\z/i', $name ) ) {
			return false;
		}
		$keys = array( 'Name', 'Template', 'Author', 'Author URI' );
		foreach ( $paths as $root ) {
			foreach ( array( 'css', 'less' ) as $suffix ) {
				$file = LegacyFiles::file( $root, "$slug/styles/$name.$suffix" );
				if ( $file ) {
					return get_file_data( $file, array_combine( $keys, $keys ), 'origin_widget' );
				}
			}
		}
		if ( $name === 'simple' && self::standard( $slug ) ) {
			return array_combine( $keys, array( 'Simple', 'simple', 'Greg Priday', 'http://siteorigin.com/' ) );
		}
		return false;
	}

	public static function presets( array $paths, string $slug, string $name ): array {
		if ( ! preg_match( '/^[a-z0-9_-]+\z/i', $name ) ) {
			return array();
		}
		$values = $name === 'simple' ? self::standard( $slug ) : array();
		$file   = LegacyFiles::program( $paths, "$slug/presets/$name.php" );
		if ( $file ) {
			$custom = include $file;
			if ( is_array( $custom ) ) {
				$values = $custom + $values;
			}
		}
		return (array) apply_filters( "origin_widget_presets_{$slug}_{$name}", $values );
	}

	/** Earlier WordPress versions require an explicit list of custom properties. */
	public static function wrapper( string $classes, string $css ): string {
		$attributes = array(
			'class' => $classes,
			'style' => $css,
		);
		if ( strpos( $css, '--so-historic-' ) === false ) {
			return Html::div( $attributes );
		}
		$allow = static function ( $properties ) {
			return array_merge( $properties, array( '--so-historic-color', '--so-historic-text', '--so-historic-title', '--so-historic-caption' ) );
		};
		add_filter( 'safe_style_css', $allow );
		try {
			return Html::div( $attributes );
		} finally {
			remove_filter( 'safe_style_css', $allow );
		}
	}

	public static function properties( string $slug, array $values ): string {
		$css = array();
		$hex = is_string( $values['background_color'] ?? null ) ? sanitize_hex_color( $values['background_color'] ) : '';
		if ( $slug === 'button' && $hex ) {
			$color       = new ColorValue( $hex );
			$amount      = is_scalar( $values['text_darken'] ?? null ) ? (float) $values['text_darken'] : 35;
			$color->lum -= Color::maxmin( $amount, -100, 100 ) / 100;
			$css[]       = '--so-historic-color:' . $hex;
			$css[]       = '--so-historic-text:' . $color;
		} elseif ( $hex ) {
			$css[] = 'background-color:' . $hex;
		}
		if ( $slug === 'list' && is_string( $values['image'] ?? null ) ) {
			$color = Historic::COLORS[ $values['image'] ] ?? '';
			if ( $color ) {
				$css[] = '--so-historic-color:' . $color;
			}
		}
		foreach ( array(
			'title_text_color'    => '--so-historic-title',
			'subtitle_text_color' => '--so-historic-caption',
		) as $property => $key ) {
			if ( is_string( $values[ $property ] ?? null ) && sanitize_hex_color( $values[ $property ] ) ) {
				$css[] = $key . ':' . $values[ $property ];
			}
		}
		if ( is_string( $values['texture'] ?? null ) && in_array( $values['texture'], array( 'light-dashed', 'dark-dashed' ), true ) ) {
			$tile = LegacyFiles::image( 'textures/' . $values['texture'] . '.png' );
			if ( $tile && ! preg_match( '/[(){};\'"<>\\\\]/', $tile ) ) {
				$css[] = 'background-image:url(' . $tile . ')';
			}
		}
		if ( is_string( $values['borders'] ?? null ) && preg_match( '/^\d+(?:px|em) (?:solid|dotted|dashed) #[a-f0-9]{3,6}\z/i', $values['borders'] ) ) {
			$css[] = 'border:' . $values['borders'];
		}
		return implode( ';', $css );
	}
}
