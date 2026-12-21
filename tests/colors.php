<?php
/** Regression checks for saved presets and theme integrations. */
use SiteOrigin\Panels\Styles;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
$checks = 0;
$verify = static function ( $result, $message ) use ( &$checks ) {
	if ( ! $result ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};

$sample = new SiteOrigin_Color_Object( '#871' );
$verify( $sample instanceof SiteOrigin_Color && (string) $sample === '#887711', 'Short hexadecimal form.' );
$verify( $sample->red === 136.0 && $sample->blue === 17.0 && $sample->green === 119.0, 'RGB components.' );
$verify( abs( $sample->lum - 0.5005932340455691 ) < 1.0e-10 && abs( $sample->hue - 1 / 7 ) < 1.0e-10, 'Saved CIE lightness and hue.' );
$verify( abs( SiteOrigin_Color_Object::distance( $sample, new SiteOrigin_Color_Object( '#1B233C' ) ) - 0.7854420383394277 ) < 1.0e-10, 'Perceptual distance.' );
$verify( (string) new SiteOrigin_Color_Object( 0.5, SiteOrigin_Color_Object::COLOR_GREY ) === '#808080', 'Fractional gray.' );
$verify( SiteOrigin_Color::float2hex( 1.5 ) === '#FFFFFF' && SiteOrigin_Color::float2hex( -0.1 ) === '#000000', 'Gray range.' );
$verify( SiteOrigin_Color::rgb( 5 ) === array( 5, 5, 5 ) && SiteOrigin_Color::rgb( 0.2 ) === array( 51.0, 51.0, 51.0 ), 'Integer and fractional gray inputs.' );
$verify( $sample->get_changed() === array(), 'A read was counted as an edit.' );
$sample->red = 87;
$sample->hue = 0.722;
$sample->lum = 0.6;
$verify( (string) $sample === '#A879EB' && $sample->get_changed() === array( 'red', 'hue', 'lum' ), 'Editing channels preserves the most recent color space.' );
$sample->hex = '#123456';
$verify( $sample->hex === '#123456', 'Setting the entire color.' );
foreach ( array( '#000000', '#FFFFFF', '#808080', '#040416', '#FF0010', '#00FF01', '#FF00FF', '#A47FF0', '#109458', '#189FFF', '#0B0B0B' ) as $hex ) {
	$color = new SiteOrigin_Color_Object( $hex );
	$verify( SiteOrigin_Color::rgb2hex( SiteOrigin_Color::lab2rgb( $color->lab ) ) === $hex, 'Lab round trip for ' . $hex );
	$verify( SiteOrigin_Color::rgb2hex( SiteOrigin_Color::hsv2rgb( $color->hsv ) ) === $hex, 'HSV round trip for ' . $hex );
	$color->hsv = SiteOrigin_Color::lab2hsv( $color->lab );
	$color->lab = SiteOrigin_Color::hsv2lab( $color->hsv );
	$verify( (string) $color === $hex, 'Cross-format round trip for ' . $hex );
}

$adjust = array( 'list', ',', array( array( 'raw_color', '#887711' ), array( 'number', 13, '%' ) ) );
$verify( origin_widgets_less_lumlighten( $adjust ) === array( 'raw_color', '#AD9836' ), 'Theme light preset.' );
$verify( origin_widgets_less_lumdarken( $adjust ) === array( 'raw_color', '#655700' ), 'Theme dark preset.' );
$adjust[2][0][1] = '#12';
$verify( origin_widgets_less_lum_change( $adjust ) === false && origin_widgets_less_lum_change( array() ) === false, 'Incomplete theme color data.' );
$shadow = Styles::generate_box_shadow_css(
	'box_shadow',
	array(
		'box_shadow_color'   => '#abc',
		'box_shadow_opacity' => '25',
	)
);
$verify( array_keys( $shadow ) === array( 'box-shadow' ) && strpos( $shadow['box-shadow'], 'rgba(170,187,204,0.25)' ) !== false, 'The public declaration map retains three-digit color opacity.' );
foreach ( array( 'blue', 'tirquoise', 'turquoise', 'charcoal', 'orange', 'slate', 'green', 'pink', 'purple', 'black', 'light' ) as $ink ) {
	$path   = 'checks/' . $ink . '.png';
	$result = origin_widgets_less_widgetimage( array( 'string', '"', array( 'checks/', array( 'keyword', $ink ), '.png' ) ) );
	$verify( $result === siteorigin_panels_url( 'widgets/img/' . $path ), 'Missing list marker ' . $ink );
}
$pattern = array( 'list', ' ', array( array( 'keyword', 'none' ), array( 'keyword', 'light-dashed' ), array( 'raw_color', '#bbb' ) ) );
$verify( origin_widgets_less_texture( $pattern ) === 'url(' . siteorigin_panels_url( 'widgets/img/textures/light-dashed.png' ) . ') repeat #bbb', 'Textured surfaces resolve through the historical URL.' );
$alt = static function ( $paths ) {
	return array( dirname( SITEORIGIN_PANELS_BASE_FILE ) . '/widgets/img' => 'https://appeal.invalid/theme' ) + $paths;
};
add_filter( 'siteorigin_widget_image_folders', $alt );
try {
	$verify( strpos( origin_widgets_less_texture( $pattern ), 'https://appeal.invalid/theme/' ) !== false, 'Theme override folder was ignored.' );
	$verify( origin_widgets_less_widgetimage( array( 'string', '', array( 'checks/lost.png' ) ) ) === '', 'Absent image had a URL.' );
} finally {
	remove_filter( 'siteorigin_widget_image_folders', $alt );
}
WP_CLI::success( "$checks preset and color checks passed." );
