<?php
/** Render actual row, cell and widget layers without creating content in the database. */
use SiteOrigin\Panels\Settings;
use SiteOrigin\Panels\Styles;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || wp_get_environment_type() !== 'local' || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use an isolated local fixture.' );
}
$mode = $args[0] ?? 'modern';
add_filter(
	'siteorigin_css_mode',
	static function () use ( $mode ) {
		return strpos( $mode, 'classic' ) === 0 ? 'legacy' : 'modern';
	},
	100
);
$settings = array(
	'parallax-mobile' => strpos( $mode, 'static' ) !== false,
	'parallax-type'   => strpos( $mode, 'legacy' ) !== false ? 'legacy' : 'modern',
	'parallax-delay'  => 0.075,
	'parallax-scale'  => 1.35,
	'parallax-motion' => 0.4,
	'mobile-width'    => 640,
);
add_filter(
	'siteorigin_panels_settings',
	static function ( $saved ) use ( $settings ) {
		return $settings + $saved;
	},
	100
);
Settings::single()->clear_cache();
$image = get_posts(
	array(
		'post_type'      => 'attachment',
		'post_mime_type' => 'image',
		'post_status'    => 'inherit',
		'posts_per_page' => 1,
	)
)[0] ?? null;
if ( ! $image ) {
	throw new RuntimeException( 'The media library must contain an image.' );
}
$base   = array(
	'background_image_attachment'          => $image->ID,
	'background_image_size'                => 'large',
	'background_image_attachment_fallback' => wp_get_attachment_url( $image->ID ),
	'background_display'                   => 'parallax',
	'background_image_alt'                 => 'Sea cliffs',
	'background_image_opacity'             => 5,
	'padding'                              => '15px',
);
$cell   = array( 'background_image_attachment' => 0 ) + $base;
$widget = array( 'background_display' => 'parallax-original' ) + $base;
$data   = array(
	'grids'      => array(
		array(
			'cells' => 1,
			'style' => $base,
		),
	),
	'grid_cells' => array(
		array(
			'grid'   => 0,
			'weight' => 1,
			'style'  => $cell,
		),
	),
	'widgets'    => array(
		array(
			'panels_info' => array(
				'class' => 'WP_Widget_Text',
				'grid'  => 0,
				'cell'  => 0,
				'style' => $widget,
			),
			'text'        => 'Above the beach',
		),
	),
);
$html   = SiteOrigin_Panels::renderer()->render( 53, false, $data );
$css    = SiteOrigin_Panels::renderer()->generate_css( 53, $data );
echo '<!doctype html><html><head><meta charset="utf-8">',
	'<link rel="stylesheet" href="', esc_url( SiteOrigin_Panels::front_css_url() ), '">',
	'<style>body{margin:0;padding:420px 20px 1400px}.panel-widget-style{min-height:180px}',
	$css, '</style></head><body>', $html,
	'<div class="sow-slider-image-parallax" data-soprem-motion="1"><div class="sow-slider-background-image"></div></div>',
	'<script src="', esc_url( siteorigin_panels_url( 'assets/front.js' ) ), '"></script></body></html>';
