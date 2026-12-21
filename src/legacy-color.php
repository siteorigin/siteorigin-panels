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
