<?php
/** Preserve the public LESS value format without requiring a PHP LESS compiler. */
use SiteOrigin\Panels\ColorValue;

defined( 'ABSPATH' ) || exit;

function origin_widgets_less_lum_change( $args, $type = 'darken' ) {
	if ( ( $args[0] ?? null ) !== 'list' || ! is_array( $args[2] ?? null ) ) {
		return false;
	}
	$source = $args[2][0] ?? array();
	$change = $args[2][1] ?? array();
	if ( ( $source[0] ?? null ) !== 'raw_color' || ( $change[0] ?? null ) !== 'number' || ! is_numeric( $change[1] ?? null ) || ! is_finite( (float) $change[1] ) ) {
		return false;
	}
	try {
		$value       = new ColorValue( $source[1] ?? '' );
		$value->lum += ( $type === 'lighten' ? 0.01 : -0.01 ) * $change[1];
		return array( 'raw_color', (string) $value );
	} catch ( InvalidArgumentException $error ) {
		return false;
	}
}

function origin_widgets_less_lumlighten( $args ) {
	return origin_widgets_less_lum_change( $args, 'lighten' );
}

function origin_widgets_less_lumdarken( $args ) {
	return origin_widgets_less_lum_change( $args );
}

function origin_widgets_less_texture( $texture ) {
	if ( ( $texture[0] ?? null ) !== 'list' || ! is_array( $texture[2] ?? null ) ) {
		return '';
	}
	$parts = array();
	foreach ( $texture[2] as $token ) {
		$text = $token[1] ?? '';
		if ( ! is_string( $text ) ) {
			continue;
		}
		if ( ( $token[0] ?? '' ) === 'keyword' && $text !== 'none' && preg_match( '/^[A-Za-z0-9_-]+\z/', $text ) ) {
			$url = SiteOrigin\Panels\LegacyFiles::image( 'textures/' . $text . '.png' );
			if ( $url ) {
				$parts[] = 'url(' . esc_url( $url ) . ') repeat';
			}
		} elseif ( ( $token[0] ?? '' ) === 'raw_color' && sanitize_hex_color( $text ) ) {
			$parts[] = $text;
		}
	}
	return implode( ' ', $parts );
}

function origin_widgets_less_widgetimage( $url ) {
	$path = '';
	foreach ( (array) ( $url[2] ?? array() ) as $piece ) {
		$value = is_array( $piece ) ? ( $piece[1] ?? '' ) : $piece;
		if ( ! is_string( $value ) ) {
			return '';
		}
		$path .= $value;
	}
	return SiteOrigin\Panels\LegacyFiles::image( $path );
}
